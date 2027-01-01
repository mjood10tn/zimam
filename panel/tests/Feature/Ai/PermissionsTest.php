<?php

namespace Tests\Feature\Ai;

use App\Mcp\Access;
use App\Mcp\AiAccess;
use App\Mcp\Permissions;
use App\Mcp\Row;
use App\Mcp\ToolCatalog;
use App\Mcp\ToolKind;
use App\Models\AiConnection;
use App\Models\AiRequest;

/** What a connected tool may do: the boxes, and the one list of tools behind them (D1, D4, D10). */
final class PermissionsTest extends AiTestCase
{
    public function testDefaults(): void
    {
        $p = Permissions::defaults();
        foreach (Row::cases() as $row) {
            $this->assertSame(! in_array($row, [Row::Env, Row::GithubRepositories], true), $p->allows($row, Access::Read), $row->value);
            $this->assertFalse($p->allows($row, Access::Write), $row->value);
        }
    }

    public function testWriteBringsRead(): void
    {
        $p = Permissions::fromForm(['sites' => ['write' => '1']]);

        $this->assertTrue($p->allows(Row::Sites, Access::Read));
        $this->assertTrue($p->allows(Row::Sites, Access::Write));
        $this->assertSame(['sites' => 'write'], $p->toArray());
    }

    public function testNoWriteWhereThereIsNone(): void
    {
        foreach (['status', 'logs', 'github_repositories'] as $row) {
            $this->assertSame([], Permissions::fromForm([$row => ['write' => '1']])->toArray());
            $this->assertSame([$row => 'read'], Permissions::fromForm([$row => ['read' => '1', 'write' => '1']])->toArray());
            $this->assertFalse(Permissions::fromArray([$row => 'write'])->allows(Row::from($row), Access::Write));
        }
    }

    public function testUnknownRowsAreDropped(): void
    {
        $sent = ['panel' => ['write' => '1'], 'jobs' => ['read' => '1'], 'sites' => 'write', 'env' => null, 0 => ['read' => '1'], 'backups' => ['read' => '0', 'write' => []]];

        $this->assertSame(['jobs' => 'read'], Permissions::fromForm($sent)->toArray());
        $this->assertSame(['jobs' => 'read'], Permissions::fromArray(['panel' => 'write', 'jobs' => 'read', 'sites' => 'all', 'env' => null, 'logs' => ['read']])->toArray());
    }

    public function testStoredAndReadBack(): void
    {
        $p = Permissions::fromForm(['jobs' => ['read' => '1'], 'sites' => ['read' => '1', 'write' => '1']]);

        $this->assertEquals($p, Permissions::fromArray($p->toArray()));
    }

    /** What Full access saved before a row existed doesn't give that row. */
    public function testARowThatWasNotStoredStaysOff(): void
    {
        $stored = array_fill_keys(array_column(Row::cases(), 'value'), 'write');
        unset($stored[Row::Env->value], $stored[Row::GithubRepositories->value]);

        $p = Permissions::fromArray($stored);

        $this->assertFalse($p->allows(Row::Env, Access::Read));
        $this->assertFalse($p->allows(Row::Env, Access::Write));
        $this->assertFalse($p->allows(Row::GithubRepositories, Access::Read));
        $this->assertTrue($p->allows(Row::Sites, Access::Write));
        $this->assertNotContains('list_github_repositories', $this->toolNames($this->connection($stored)));
    }

    /** Ticked or stored, it gives nothing on a server that has no GitHub connection to offer. */
    public function testGithubRepositoriesAreOnlyThereWithTheGithubConnection(): void
    {
        $stored = ['github_repositories' => 'read'];
        $this->assertContains('list_github_repositories', $this->toolNames($this->connection($stored)));

        config(['zimam.github.available' => false]);

        $this->assertNotContains(Row::GithubRepositories, Row::shown());
        $this->assertSame([], Permissions::fromForm(['github_repositories' => ['read' => '1']])->toArray());
        $this->assertSame([], Permissions::fromArray($stored)->toArray());
        $tool = $this->connection($stored);
        $this->assertNotContains('list_github_repositories', $this->toolNames($tool));
        $this->callTool('list_github_repositories', [], $tool)->assertJsonPath('error.code', -32602);
    }

    public function testAddsIsTrueOnlyForMoreAccess(): void
    {
        $before = Permissions::fromArray(['jobs' => 'read', 'sites' => 'write']);

        foreach ([['jobs' => 'read', 'sites' => 'write'], ['jobs' => 'read', 'sites' => 'read'], []] as $same) {
            $this->assertFalse(Permissions::fromArray($same)->adds($before));
        }
        foreach ([['jobs' => 'write', 'sites' => 'write'], ['env' => 'read']] as $more) {
            $this->assertTrue(Permissions::fromArray($more)->adds($before));
        }
    }

    public function testCatalogueMatchesTheSpec(): void
    {
        // Written out as D4's table has it: this list decides what asks the owner first.
        $spec = [
            'status' => ['Read' => 'get_health, get_server_status, get_metrics'],
            'checks' => ['Read' => 'get_security_checks', 'Write' => 'run_security_checks'],
            'logs' => ['Read' => 'list_logs, read_log'],
            'jobs' => ['Read' => 'list_jobs, get_job', 'Write' => 'cancel_job'],
            'sites' => ['Read' => 'list_sites, get_site', 'Write' => 'create_site, retry_site_setup, switch_php', 'Approval' => 'delete_site'],
            'domains' => ['Read' => 'get_domains', 'Write' => 'add_domain, issue_certificate', 'Approval' => 'remove_domain'],
            'site_security' => ['Read' => 'get_site_security', 'Approval' => 'set_site_security'],
            'deploys' => ['Read' => 'get_repository, list_deployments, list_releases', 'Write' => 'deploy, set_deploy_settings', 'SetupApproval' => 'connect_repository, set_deploy_script', 'Approval' => 'rollback_site'],
            'github_repositories' => ['Read' => 'list_github_repositories'],
            'env' => ['Read' => 'list_env_keys', 'Approval' => 'set_env_values'],
            'databases' => ['Read' => 'list_databases', 'Write' => 'create_database', 'SetupApproval' => 'connect_database, connect_cache', 'Approval' => 'drop_database'],
            'workers' => ['Read' => 'list_workers, list_cron_jobs', 'Write' => 'restart_workers, set_scheduler', 'Approval' => 'save_worker, delete_worker, save_cron_job, delete_cron_job'],
            'software' => ['Read' => 'get_software', 'Approval' => 'install_software, uninstall_software, set_default_php'],
            'backups' => ['Read' => 'list_backup_plans, list_backup_runs', 'Write' => 'run_backup, create_backup_plan', 'Approval' => 'edit_backup_plan, delete_backup_plan, restore_backup'],
            'notifications' => ['Read' => 'list_notification_channels', 'Approval' => 'set_channel_events, test_channel'],
            'server_security' => ['Read' => 'get_firewall, get_ssh, get_fail2ban, get_cloudflare', 'Approval' => 'set_firewall_rules, set_ssh, set_fail2ban, unban_address, set_cloudflare'],
            'os_updates' => ['Read' => 'get_os_updates', 'Approval' => 'install_os_updates, set_auto_updates, reboot, cancel_reboot'],
            'zimam_updates' => ['Read' => 'get_zimam_updates', 'Approval' => 'upgrade_zimam, rollback_zimam, set_auto_patch, set_release_channel'],
        ];
        $catalogue = [];
        foreach (ToolCatalog::TOOLS as $name => [$row, $kind]) {
            $catalogue[$row->value][$kind->name][] = $name;
        }

        $this->assertEquals($spec, array_map(fn (array $kinds): array => array_map(fn (array $names): string => implode(', ', $names), $kinds), $catalogue));
        $this->assertCount(79, ToolCatalog::TOOLS);
        $this->assertSame(['get_request', 'get_job'], ToolCatalog::ALWAYS);
        foreach (Row::cases() as $row) {
            $tools = array_filter(ToolCatalog::TOOLS, fn (array $tool): bool => $tool[0] === $row);
            $kinds = array_column($tools, 1);
            $this->assertContains(ToolKind::Read, $kinds, $row->value);
            $this->assertSame($row->hasWrite(), array_diff(array_column($kinds, 'name'), ['Read']) !== [], $row->value);
            // The star on the approval page says "asks you in Zimam each time".
            $asks = in_array(ToolKind::Approval, $kinds, true) || in_array(ToolKind::SetupApproval, $kinds, true);
            $this->assertSame($asks, str_contains((string) $row->approvalNote(), '*'), $row->value);
            $this->assertStringNotContainsString('zimam.', $row->label().$row->approvalNote());
        }
    }

    public function testCatalogueAnswers(): void
    {
        $this->assertSame(Row::Status, ToolCatalog::row('get_health'));
        $this->assertSame(ToolKind::SetupApproval, ToolCatalog::kind('connect_database'));
        $this->assertNull(ToolCatalog::row('get_request'));
        $this->assertNull(ToolCatalog::kind('make_coffee'));
        $this->assertSame('App\Mcp\Tools\GetHealth', ToolCatalog::className('get_health'));

        $destructive = array_values(array_filter(array_keys(ToolCatalog::TOOLS), ToolCatalog::destructive(...)));
        $this->assertSame([
            'cancel_job', 'delete_site', 'remove_domain', 'connect_database', 'connect_cache', 'drop_database', 'delete_worker', 'delete_cron_job',
            'install_software', 'uninstall_software', 'edit_backup_plan', 'delete_backup_plan', 'restore_backup',
            'set_firewall_rules', 'reboot', 'rollback_zimam',
        ], $destructive);
    }

    public function testLosingWriteEndsThatRowsOpenRequests(): void
    {
        $tool = $this->connection(['sites' => 'write', 'env' => 'write', 'jobs' => 'read']);
        $other = $this->connection(['sites' => 'write']);
        $gone = $this->request($tool, 'delete_site');
        $stays = $this->request($tool, 'set_env_values');
        $done = $this->request($tool, 'delete_site', AiRequest::APPROVED);
        $others = $this->request($other, 'delete_site');

        app(AiAccess::class)->setPermissions($tool, Permissions::fromArray(['sites' => 'read', 'env' => 'write']));

        $this->assertSame(['sites' => 'read', 'env' => 'write'], $tool->fresh()->permissions);
        $this->assertSame(AiRequest::ENDED, $gone->fresh()->status);
        $this->assertSame(AiRequest::OPEN, $stays->fresh()->status);
        $this->assertSame(AiRequest::APPROVED, $done->fresh()->status);
        $this->assertSame(AiRequest::OPEN, $others->fresh()->status);
    }

    private function request(AiConnection $tool, string $name, string $status = AiRequest::OPEN): AiRequest
    {
        return $tool->requests()->create(['tool' => $name, 'arguments' => [], 'status' => $status, 'expires_at' => now()->addHour()]);
    }
}
