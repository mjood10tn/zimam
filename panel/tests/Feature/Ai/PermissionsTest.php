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
            $this->assertSame($row !== Row::Env, $p->allows($row, Access::Read), $row->value);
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
        foreach (['status', 'logs'] as $row) {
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
        $kinds = array_count_values(array_map(fn (array $tool): string => $tool[1]->name, ToolCatalog::TOOLS));

        $this->assertCount(78, ToolCatalog::TOOLS);
        $this->assertEquals(['Read' => 29, 'Write' => 14, 'Approval' => 31, 'SetupApproval' => 4], $kinds);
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
            'delete_site', 'remove_domain', 'drop_database', 'delete_worker', 'delete_cron_job',
            'uninstall_software', 'delete_backup_plan', 'restore_backup',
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
