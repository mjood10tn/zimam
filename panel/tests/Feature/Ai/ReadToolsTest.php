<?php

namespace Tests\Feature\Ai;

use App\Agent\Commands\LogsRead;
use App\Agent\Commands\SystemStatus;
use App\Agent\Commands\ZimamUpdates;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\FileJobLogReader;
use App\Agent\JobLogChunk;
use App\Agent\JobLogReader;
use App\Agent\ServerStatus;
use App\Mcp\Access;
use App\Mcp\Row;
use App\Mcp\ToolCatalog;
use App\Mcp\ToolKind;
use App\Models\AgentJob;
use App\Models\AiRequest;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Models\Database;
use App\Models\Fail2banJail;
use App\Models\FirewallRule;
use App\Models\NotificationChannel;
use App\Models\PhpVersion;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Settings\PanelSettings;
use App\Support\PanelLog;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

/** The tools that only read: what each answers, who may call it, and what never leaves the server (D4). */
final class ReadToolsTest extends AiTestCase
{
    /** In every secret of testNoAnswerHoldsASecret. */
    private const MARKER = 'zzSECRETzz';

    private Site $shop;

    private AgentJob $job;

    /** @var array<string, list<string>> job logs by agent job id */
    private array $jobLogs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $logs = &$this->jobLogs;
        $this->app->instance(JobLogReader::class, new class($logs) implements JobLogReader
        {
            /** @param array<string, list<string>> $logs */
            public function __construct(private array &$logs) {}

            public function read(string $jobId, int $offset): JobLogChunk
            {
                // Two lines at a time: the tool has to read on to the end.
                $lines = array_slice($this->logs[$jobId] ?? [], $offset, 2);

                return new JobLogChunk($lines, $offset + count($lines));
            }
        });
    }

    /** A server with something of everything. */
    private function prepare(): void
    {
        $this->shop = $this->site(Site::LARAVEL);
        $this->connected($this->shop);
        $this->shop->certificate()->create(['status' => 'issued', 'expires_at' => now()->addDays(60)]);
        $this->shop->basicAuthUsers()->create(['username' => 'alice', 'password_hash' => 'hash-'.self::MARKER]);
        $this->shop->workers()->create(['worker_id' => 'default', 'kind' => 'laravel-queue', 'processes' => 1, 'memory_mb' => 512, 'status' => 'active']);
        $this->shop->cronJobs()->create(['job_id' => 'nightly', 'schedule' => '0 3 * * *', 'command' => 'php artisan backup', 'enabled' => true, 'status' => 'active']);
        $this->shop->credentials()->create(['kind' => 'mysql', 'username' => 's_shop']);
        $this->agent->installMysql()->database('shop', 's_shop_main', 2048)->env('shop', "APP_KEY=base64:x\nDB_PASSWORD=".self::MARKER."\n");
        Database::create(['site_id' => $this->shop->id, 'name' => 's_shop_main', 'size_bytes' => 2048, 'status' => Database::ACTIVE]);
        $this->job = AgentJob::create([
            'agent_job_id' => '01JAAAAAAAAAAAAAAAAAAAAAAA', 'command' => 'site.deploy', 'params' => [], 'status' => AgentJob::FAILED,
            'related_type' => $this->shop->getMorphClass(), 'related_id' => $this->shop->id,
            'error_message' => 'exit 1', 'started_at' => now(), 'finished_at' => now(),
        ]);
        $this->job->related()->associate($this->shop)->save();
        $this->jobLogs[$this->job->agent_job_id] = ['one', 'two', 'three', 'four', 'five'];
        $this->shop->deployments()->create(['agent_job_id' => $this->job->id, 'trigger' => 'manual', 'status' => 'failed', 'commit' => str_repeat('a', 40)]);
        $destination = BackupDestination::create(['key' => 'offsite', 'type' => 's3', 'status' => 'active', 'settings' => [
            'endpoint' => 'https://s3.example.com', 'region' => 'eu', 'bucket' => 'b', 'prefix' => '',
            'access_key_id' => 'AK'.self::MARKER, 'secret_access_key' => 'SK'.self::MARKER,
        ]]);
        $plan = BackupPlan::create(['key' => 'nightly', 'backup_destination_id' => $destination->id, 'schedule' => 'daily 03:00', 'retention' => ['keep_last' => 7], 'include_panel' => true, 'status' => 'active']);
        $plan->sites()->attach($this->shop);
        BackupRun::create(['backup_plan_id' => $plan->id, 'backup_id' => '20261201T030000Z', 'trigger' => 'timer', 'status' => 'succeeded', 'size_bytes' => 10, 'parts' => [['part' => 'files-shop', 'bytes' => 10], ['part' => 'panel', 'bytes' => 1]], 'started_at' => now(), 'finished_at' => now()]);
        NotificationChannel::create(['type' => 'slack', 'name' => 'Team', 'events' => ['deploy'], 'enabled' => true, 'settings' => ['webhook_url' => 'https://hooks.slack.com/services/'.self::MARKER]]);
        SecurityFinding::create(['scope' => 'server', 'check' => 'firewall_active', 'status' => 'pass', 'detail' => 'Active', 'checked_at' => now()]);
        SecurityFinding::create(['scope' => 'site', 'site_id' => $this->shop->id, 'check' => 'dotfiles_blocked', 'status' => 'fail', 'detail' => 'Open', 'checked_at' => now()]);
    }

    /** @return array<string, array{string, array<string, mixed>, list<string>}> a tool, what it gets, and its answer's keys */
    public static function tools(): array
    {
        $site = ['site' => 'shop'];

        return [
            'get_security_checks' => ['get_security_checks', [], ['checks']],
            'list_logs' => ['list_logs', [], ['sources']],
            'read_log' => ['read_log', ['source' => 'journal.system'], ['note', 'lines', 'cut', 'before', 'stopped']],
            'list_jobs' => ['list_jobs', [], ['jobs', 'more']],
            'get_job' => ['get_job', [], ['id', 'title', 'site', 'status', 'created_at', 'started_at', 'finished_at', 'by', 'error', 'log']],
            'list_sites' => ['list_sites', [], ['sites']],
            'get_site' => ['get_site', $site, ['name', 'domain', 'type', 'php', 'status', 'https', 'setup', 'warnings']],
            'get_domains' => ['get_domains', $site, ['main', 'extra', 'redirect', 'certificate']],
            'get_site_security' => ['get_site_security', $site, ['force_https', 'hsts_max_age', 'hsts_include_subdomains', 'headers_preset', 'block_risky_functions', 'restrict_to_site_folder', 'ip_allow', 'ip_deny', 'password_protection', 'users']],
            'get_repository' => ['get_repository', $site, ['connected', 'source', 'github_account', 'repository', 'branch', 'public_key', 'key_page', 'auto_deploy', 'run_composer', 'keep_releases', 'deploy_script']],
            'list_deployments' => ['list_deployments', $site, ['deployments', 'more']],
            'list_releases' => ['list_releases', $site, ['releases', 'missing', 'unlisted']],
            'list_github_repositories' => ['list_github_repositories', [], ['accounts', 'repositories', 'total', 'more']],
            'list_env_keys' => ['list_env_keys', $site, ['keys']],
            'list_databases' => ['list_databases', [], ['databases', 'sites']],
            'list_workers' => ['list_workers', $site, ['workers']],
            'list_cron_jobs' => ['list_cron_jobs', $site, ['scheduler_enabled', 'timezone', 'cron_jobs']],
            'get_software' => ['get_software', [], ['as_of', 'php', 'mysql', 'valkey', 'node']],
            'list_backup_plans' => ['list_backup_plans', [], ['plans']],
            'list_backup_runs' => ['list_backup_runs', [], ['runs', 'more']],
            'list_notification_channels' => ['list_notification_channels', [], ['channels']],
            'get_firewall' => ['get_firewall', [], ['active', 'rules', 'external']],
            'get_ssh' => ['get_ssh', [], ['current', 'password_auth', 'root_login', 'ports', 'max_auth_tries', 'login_grace_seconds']],
            'get_fail2ban' => ['get_fail2ban', [], ['installed', 'running', 'jails', 'never_ban', 'cloudflare']],
            'get_cloudflare' => ['get_cloudflare', [], ['enabled', 'restrict_origin', 'ranges']],
            'get_os_updates' => ['get_os_updates', [], ['as_of', 'updates', 'reboot_required', 'reboot_scheduled', 'automatic', 'runs', 'more_runs']],
            'get_zimam_updates' => ['get_zimam_updates', [], ['installed', 'previous', 'rollback_offered', 'channel', 'available', 'checked_at', 'auto_patch', 'running', 'history', 'more_history']],
        ];
    }

    public function testEveryReadToolIsCovered(): void
    {
        $read = array_keys(array_filter(ToolCatalog::TOOLS, fn (array $tool): bool => $tool[1] === ToolKind::Read && $tool[0] !== Row::Status));

        $this->assertEqualsCanonicalizing($read, array_keys(self::tools()));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $keys
     */
    #[DataProvider('tools')]
    public function testAnswersWithItsBoxAndIsRefusedWithout(string $tool, array $arguments, array $keys): void
    {
        $this->prepare();
        if ($tool === 'get_job') {
            $arguments = ['job' => $this->job->id];
        }
        $row = ToolCatalog::row($tool);

        $answer = $this->callTool($tool, $arguments, $this->connection([$row->value => 'read']))->assertOk();
        $this->assertNull($answer->json('result.isError') ?: null, (string) $answer->json('result.content.0.text'));
        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, $answer->json('result.structuredContent'), $key);
        }

        $others = [];
        foreach (Row::cases() as $case) {
            if ($case !== $row) {
                $others[$case->value] = ($case->hasWrite() ? Access::Write : Access::Read)->value;
            }
        }
        $refused = $this->callTool($tool, $arguments, $this->connection($others));
        if ($tool === 'get_job') {
            $this->assertStringStartsWith('job: ', $this->toolError($refused));
        } else {
            $refused->assertJsonPath('error.code', -32602)->assertJsonMissingPath('result');
        }
    }

    public function testGetJobWorksForTheConnectionsOwnJobWithoutTheJobsBox(): void
    {
        $this->prepare();
        $tool = $this->connection();
        $other = AgentJob::create(['command' => 'site.php', 'params' => [], 'status' => AgentJob::WAITING]);
        $this->job->update(['ai_connection_id' => $tool->id]);

        $own = $this->callTool('get_job', ['job' => $this->job->id], $tool)->json('result.structuredContent');
        $this->assertSame([$this->job->id, 'shop', 'failed', 'Claude', 'exit 1'], [$own['id'], $own['site'], $own['status'], $own['by'], $own['error']]);
        $this->assertSame(['one', 'two', 'three', 'four', 'five'], $own['log']['lines']);

        // Another's job is told as one that doesn't exist.
        $refused = $this->toolError($this->callTool('get_job', ['job' => $other->id], $tool));
        $this->assertSame($refused, $this->toolError($this->callTool('get_job', ['job' => 999999], $tool)));
    }

    public function testTheLogOfALongJobSaysItWasCut(): void
    {
        $this->prepare();
        $this->jobLogs[$this->job->agent_job_id] = array_map(fn (int $i): string => "line {$i}", range(1, 450));

        $log = $this->callTool('get_job', ['job' => $this->job->id])->json('result.structuredContent.log');

        $this->assertCount(200, $log['lines']);
        $this->assertSame('line 450', $log['lines'][199]);
        $this->assertTrue($log['cut']);
    }

    public function testListJobsFiltersAndLimits(): void
    {
        $this->prepare();
        $this->job->replicate()->fill(['status' => AgentJob::SUCCEEDED, 'agent_job_id' => null])->save();
        AgentJob::create(['command' => 'php.install', 'params' => [], 'status' => AgentJob::WAITING]);
        $list = fn (array $arguments): array => $this->callTool('list_jobs', $arguments)->json('result.structuredContent');

        $this->assertCount(3, $list([])['jobs']);
        $this->assertSame([2, false], [count($list(['site' => 'shop'])['jobs']), $list(['site' => 'shop'])['more']]);
        $this->assertSame(['failed'], array_column($list(['status' => 'failed'])['jobs'], 'status'));
        $one = $list(['limit' => 1]);
        $this->assertSame([1, true], [count($one['jobs']), $one['more']]);
        foreach ([0, 51] as $limit) {
            $this->assertStringStartsWith('limit: ', $this->toolError($this->callTool('list_jobs', ['limit' => $limit])));
        }
        foreach (['list_deployments' => ['site' => 'shop'], 'list_backup_runs' => []] as $tool => $arguments) {
            foreach ([0, 51] as $limit) {
                $this->assertStringStartsWith('limit: ', $this->toolError($this->callTool($tool, $arguments + ['limit' => $limit])), $tool);
            }
        }
    }

    public function testAnUnknownSiteIsNamed(): void
    {
        foreach (['get_security_checks', 'list_logs', 'list_jobs', 'get_site', 'get_domains', 'get_site_security', 'get_repository', 'list_deployments', 'list_releases', 'list_env_keys', 'list_databases', 'list_workers', 'list_cron_jobs'] as $tool) {
            $this->assertSame('site: '.__('zimam.ai.unknown_site'), $this->toolError($this->callTool($tool, ['site' => 'nope'])), $tool);
        }
        $this->assertStringStartsWith('site: ', $this->toolError($this->callTool('read_log', ['source' => 'site.cron', 'site' => 'nope'])));
        $this->assertStringStartsWith('plan: ', $this->toolError($this->callTool('list_backup_runs', ['plan' => 'nope'])));
    }

    public function testSetupSaysWhetherThisToolMayStillSetTheSiteUp(): void
    {
        $this->prepare();
        $mine = $this->connection(['sites' => 'read']);
        $other = $this->connection(['sites' => 'read']);
        $this->shop->update(['ai_setup_connection_id' => $mine->id]);

        $this->assertTrue($this->callTool('get_site', ['site' => 'shop'], $mine)->json('result.structuredContent.setup'));
        $this->assertFalse($this->callTool('list_sites', as: $other)->json('result.structuredContent.sites.0.setup'));
    }

    public function testDatesAreIso8601AndUnknownIsNull(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-26T10:00:00Z'));
        $this->prepare();
        $this->site(Site::STATIC, 'plain');

        $sites = $this->callTool('list_sites')->json('result.structuredContent.sites');
        $this->assertSame([null, false], [$sites[0]['php'], $sites[0]['https']]);
        $this->assertSame('2026-12-26T10:00:00+00:00', $this->callTool('get_job', ['job' => $this->job->id])->json('result.structuredContent.finished_at'));
        $this->assertNull($this->callTool('get_domains', ['site' => 'plain'])->json('result.structuredContent.certificate'));
        $this->assertNull($this->callTool('get_repository', ['site' => 'plain'])->json('result.structuredContent.repository'));
        $this->assertSame(['connected' => false, 'releases' => [], 'missing' => [], 'unlisted' => []], $this->callTool('list_releases', ['site' => 'plain'])->json('result.structuredContent'));
        $cron = $this->callTool('list_cron_jobs', ['site' => 'shop'])->json('result.structuredContent.cron_jobs.0.next_runs');
        $this->assertSame(['2026-12-27T03:00:00+00:00', '2026-12-28T03:00:00+00:00', '2026-12-29T03:00:00+00:00'], $cron);
    }

    /** Zimam's defaults may not be what the server has, so only what was saved is given. */
    public function testFail2banSettingsNeverSavedAreNull(): void
    {
        $answer = fn (): array => $this->callTool('get_fail2ban')->assertOk()->json('result.structuredContent');
        $settings = fn (): array => array_map(fn (array $jail): array => [$jail['enabled'], $jail['max_retry'], $jail['find_time_seconds'], $jail['ban_time_seconds']], array_column($answer()['jails'], null, 'name'));
        $unknown = [null, null, null, null];

        $this->assertNull($answer()['never_ban']);
        $this->assertSame(['sshd' => $unknown, 'zimam-panel' => $unknown, 'zimam-site-auth' => $unknown], $settings());

        Fail2banJail::create(['name' => 'sshd', 'enabled' => false, 'max_retry' => 3, 'find_time' => 60, 'ban_time' => 120]);
        app(PanelSettings::class)->setFail2banIgnore([]);

        $this->assertSame([], $answer()['never_ban']);
        $this->assertSame(['sshd' => [false, 3, 60, 120], 'zimam-panel' => $unknown, 'zimam-site-auth' => $unknown], $settings());
    }

    public function testWhatTheAgentDoesNotAnswerIsUnknown(): void
    {
        $this->prepare();
        $down = new AgentUnavailable('The agent does not answer.');
        foreach (['firewall.status', 'ssh.status', 'fail2ban.status', 'zimam.updates'] as $command) {
            $this->agent->respond($command, $down);
        }
        $content = fn (string $tool): array => $this->callTool($tool)->assertOk()->json('result.structuredContent');

        $this->assertNull($content('get_firewall')['active']);
        $this->assertFalse($content('get_ssh')['current']);
        $this->assertNull($content('get_fail2ban')['installed']);
        $this->assertNull($content('get_zimam_updates')['installed']);
        $this->agent->respond('site.releases', $down);
        $this->assertSame(__('zimam.agent.unavailable.body'), $this->toolError($this->callTool('list_releases', ['site' => 'shop'])));
    }

    /** Ubuntu's defaults may not be what the server has, so only settings once kept are given. */
    public function testSshSettingsNeverSavedAreNull(): void
    {
        $this->prepare();
        $this->agent->respond('ssh.status', new AgentUnavailable('The agent does not answer.'));
        $answer = fn (): array => $this->callTool('get_ssh')->assertOk()->json('result.structuredContent');

        $this->assertSame(['current' => false, 'password_auth' => null, 'root_login' => null, 'ports' => null, 'max_auth_tries' => null, 'login_grace_seconds' => null], $answer());
        $saved = ['password_auth' => false, 'root_login' => 'no', 'ports' => [2222], 'max_auth_tries' => 3, 'login_grace_seconds' => 60];
        app(PanelSettings::class)->setSsh($saved);
        $this->assertSame(['current' => false] + $saved, $answer());
    }

    public function testAnEnvThatCantBeListedGivesTheLineOnly(): void
    {
        $this->prepare();
        $this->agent->env('shop', "A=1\n".self::MARKER."\n");

        $error = $this->toolError($this->callTool('list_env_keys', ['site' => 'shop']));

        $this->assertSame('site: '.__('zimam.ai.env_malformed', ['line' => 2]), $error);
    }

    public function testListLogsGivesArchivesForOneSource(): void
    {
        $this->prepare();
        $ids = fn (array $arguments): array => array_column($this->callTool('list_logs', $arguments)->json('result.structuredContent.sources'), 'archives', 'source');

        $this->assertNull($ids([])['file.certbot']);
        $this->assertSame([], $ids([])['journal.system']);
        $this->assertSame([], array_filter($this->agent->calls(), fn (array $c): bool => $c['command'] === 'logs.list'));
        $this->assertCount(1, $ids(['source' => 'file.certbot'])['file.certbot']);
        $this->assertSame(['site.nginx-access', 'site.nginx-error', 'site.php-error', 'site.laravel', 'site.cron', 'site.workers'], array_keys($ids(['site' => 'shop'])));
        $this->assertStringStartsWith('source: ', $this->toolError($this->callTool('list_logs', ['source' => 'site.cron'])));
    }

    public function testASourceTheSiteDoesNotHaveIsRefused(): void
    {
        $this->site(Site::STATIC, 'plain');

        foreach ([['source' => 'site.workers', 'site' => 'plain'], ['source' => 'site.cron'], ['source' => 'journal.system', 'site' => 'plain'], ['source' => 'journal.php-7.0']] as $arguments) {
            $this->assertStringStartsWith('source: ', $this->toolError($this->callTool('read_log', $arguments)), json_encode($arguments));
        }
        $this->assertSame([], array_filter($this->agent->calls(), fn (array $c): bool => str_starts_with($c['command'], 'logs.')));
    }

    public function testArchivesAreOnlyThoseOfTheSourceAndSite(): void
    {
        $this->site();
        $this->site(name: 'blog');
        $this->agent->respond('logs.list', fn ($command): array => ['source' => 'site.cron', 'current' => null, 'archives' => [
            ['name' => "cron.log-{$command->params()['name']}.gz", 'size' => 1, 'modified' => '2026-12-01T00:00:00Z'],
        ]]);

        $this->assertStringStartsWith('archive: ', $this->toolError($this->callTool('read_log', ['source' => 'site.cron', 'site' => 'shop', 'archive' => 'cron.log-blog.gz'])));
        $this->assertStringStartsWith('archive: ', $this->toolError($this->callTool('read_log', ['source' => 'journal.system', 'archive' => 'x.gz'])));
        $this->assertStringStartsWith('priority: ', $this->toolError($this->callTool('read_log', ['source' => 'file.certbot', 'priority' => 3])));
        $this->assertStringStartsWith('before: ', $this->toolError($this->callTool('read_log', ['source' => 'file.certbot', 'before' => 'abc'])));
        $this->assertStringStartsWith('before: ', $this->toolError($this->callTool('read_log', ['source' => 'file.certbot', 'before' => '5', 'search' => 'x'])));
        foreach ([0, 201] as $lines) {
            $this->assertStringStartsWith('lines: ', $this->toolError($this->callTool('read_log', ['source' => 'file.certbot', 'lines' => $lines])));
        }
    }

    public function testBeforeGoesOnWhereTheAnswerEnded(): void
    {
        $read = fn (array $more): array => $this->callTool('read_log', ['source' => 'file.certbot', 'lines' => 100] + $more)->json('result.structuredContent');

        $first = $read([]);
        $this->assertSame(['file.certbot line 201', 'file.certbot line 300'], [$first['lines'][0], $first['lines'][99]]);
        $second = $read(['before' => $first['before']]);
        $this->assertSame(['file.certbot line 101', 'file.certbot line 200'], [$second['lines'][0], $second['lines'][99]]);

        // Also when the answer's size left lines out: none is skipped.
        $this->agent->respond('logs.read', ['lines' => array_map(fn (int $i): array => ['offset' => $i * 3000, 'text' => "{$i} ".str_repeat('a', 2990)], range(1, 100)), 'back_offset' => 3000, 'search_stopped' => '']);
        $big = $read([]);
        $this->assertTrue($big['cut']);
        $this->assertSame((string) ((int) $big['lines'][0] * 3000), $big['before']);
    }

    /**
     * Where the panel's tokens can end up, the search never reaches the agent:
     * its answer would tell by how many lines it gave and why it stopped.
     */
    public function testASearchTellsNothingAboutATokenInALogThatCanHoldOne(): void
    {
        $this->site();
        $token = 'https://panel.test/hooks/deploy/shop/0a1b2c3d';
        $this->agent->respond('logs.read', fn (LogsRead $command): array => [
            'lines' => [['offset' => 0, 'text' => "curl {$token} failed"], ['offset' => 100, 'text' => 'ordinary line']],
            'back_offset' => null,
            // What the agent says of a search would depend on what it matched.
            'search_stopped' => $command->search === null ? '' : 'matches',
        ]);
        $sources = [['source' => 'file.nginx-error'], ['source' => 'journal.nginx'], ['source' => 'site.cron', 'site' => 'shop']];
        foreach ($sources as $source) {
            $read = fn (string $search): array => $this->callTool('read_log', $source + ['search' => $search])->json('result.structuredContent');
            $hit = $read('0a1b');
            $this->assertSame($hit, $read('ffff'), $source['source']);
            $this->assertSame([[], null, null, false], [$hit['lines'], $hit['before'], $hit['stopped'], $hit['cut']]);
            $this->assertCount(1, $read('ORDINARY')['lines']);
        }
        foreach ($this->agent->calls() as $call) {
            $this->assertArrayNotHasKey('search', $call['params']);
        }
    }

    public function testASearchOfTheRecentLinesSaysThereAreOlderOnes(): void
    {
        $this->agent->respond('logs.read', ['lines' => [['offset' => 5000, 'text' => 'needle']], 'back_offset' => 5000, 'search_stopped' => '']);

        $answer = $this->callTool('read_log', ['source' => 'file.nginx-error', 'search' => 'needle'])->json('result.structuredContent');

        $this->assertSame([['needle', 'needle'], 'recent', null], [$answer['lines'], $answer['stopped'], $answer['before']]);
        $this->assertCount(2, array_filter($this->agent->calls(), fn (array $c): bool => $c['command'] === 'logs.read'));
    }

    public function testALogWithoutTokensIsSearchedWholeByTheAgent(): void
    {
        $this->agent->respond('logs.read', ['lines' => [['offset' => 0, 'text' => 'Needle one']], 'search_stopped' => 'end']);

        $answer = $this->callTool('read_log', ['source' => 'file.certbot', 'search' => 'needle'])->json('result.structuredContent');

        $this->assertSame([['Needle one'], null, null], [$answer['lines'], $answer['stopped'], $answer['before']]);
        $this->assertSame('needle', $this->agent->calls()[array_key_last($this->agent->calls())]['params']['search']);
    }

    /** @return array<string, array{array<string, string>, list<string>}> what to add to the search, and the agent's calls */
    public static function earlyStops(): array
    {
        return [
            'the current log' => [[], ['logs.read', 'logs.read', 'logs.read']],
            'an archive: its check takes a window' => [['archive' => 'access.log-20261201-1.gz'], ['logs.list', 'logs.read', 'logs.read']],
        ];
    }

    /**
     * The agent searches from the oldest line on and stops at 2,000 matches, so
     * what it gave then is not the newest.
     *
     * @param  array<string, string>  $more
     * @param  list<string>  $commands
     */
    #[DataProvider('earlyStops')]
    public function testASearchTheAgentStoppedEarlyAnswersWithTheNewestLines(array $more, array $commands): void
    {
        $this->site();
        $this->agent->setLog('site.nginx-access', array_map(fn (int $i): string => "needle {$i}", range(1, 5000)), 'shop');
        $this->agent->respond('logs.list', ['source' => 'site.nginx-access', 'current' => null, 'archives' => [['name' => 'access.log-20261201-1.gz', 'size' => 1, 'modified' => '2026-12-01T00:00:00Z']]]);

        $answer = $this->callTool('read_log', ['source' => 'site.nginx-access', 'site' => 'shop', 'search' => 'needle', 'lines' => 2] + $more)->json('result.structuredContent');

        $this->assertSame([['needle 4999', 'needle 5000'], 'recent', null], [$answer['lines'], $answer['stopped'], $answer['before']]);
        $this->assertSame($commands, array_values(array_filter(array_column($this->agent->calls(), 'command'), fn (string $c): bool => str_starts_with($c, 'logs.'))));
    }

    public function testAnEarlyStopDropsWhatTheAgentFound(): void
    {
        $this->agent->respond('logs.read', fn (LogsRead $command): array => [
            'lines' => [['offset' => 0, 'text' => $command->search === null ? 'needle new' : 'needle old']],
            'back_offset' => null,
            'search_stopped' => $command->search === null ? '' : 'matches',
        ]);

        $answer = $this->callTool('read_log', ['source' => 'file.certbot', 'search' => 'needle'])->json('result.structuredContent');

        $this->assertSame(['needle new'], $answer['lines']);
    }

    /** The job that saved a row may end between the agent's list and the sync's look at the jobs. */
    public function testListDatabasesLeavesTheRowsAloneWhileAJobWorksOnThem(): void
    {
        $site = $this->site();
        $this->agent->installMysql();
        $row = fn (string $name, string $status) => Database::create(['site_id' => $site->id, 'name' => $name, 'size_bytes' => 1, 'status' => $status]);
        $names = fn (array $arguments = []): array => array_column($this->callTool('list_databases', $arguments)->json('result.structuredContent.databases'), 'name');
        $row('s_shop_new', Database::ACTIVE);

        foreach (['db.create', 'mysql.install'] as $command) {
            $job = AgentJob::create(['command' => $command, 'params' => [], 'status' => AgentJob::RUNNING]);
            $this->assertSame(['s_shop_new'], $names(), $command);
            $this->assertSame(['s_shop_new'], $names(['site' => 'shop']), $command);
            $job->update(['status' => AgentJob::SUCCEEDED]);
        }
        // A row in a passing state, however long its job row takes.
        $passing = $row('s_shop_dropping', Database::DROPPING);
        $this->travel(1)->hours();
        $this->assertSame(['s_shop_dropping', 's_shop_new'], $names());
        $this->assertNotContains('db.list', array_column($this->agent->calls(), 'command'));

        // With nothing under way the agent's list counts again.
        $passing->delete();
        $this->assertSame([], $names());
    }

    public function testGetSoftwareLeavesTheRowsAloneWhileAJobWorksOnThem(): void
    {
        $status = fn (): ?string => collect($this->callTool('get_software')->json('result.structuredContent.php.versions'))->firstWhere('version', '8.2')['status'] ?? null;
        $row = PhpVersion::create(['version' => '8.2', 'status' => PhpVersion::INSTALLING]);
        $this->assertSame(PhpVersion::INSTALLING, $status());

        $row->update(['status' => PhpVersion::INSTALLED]);
        $job = AgentJob::create(['command' => 'php.install', 'params' => [], 'status' => AgentJob::QUEUED]);
        $this->assertSame(PhpVersion::INSTALLED, $status());

        $job->update(['status' => AgentJob::SUCCEEDED]);
        $this->assertNull($status());
    }

    public function testGetFirewallLeavesTheRulesAloneWhileAChangeIsUnderWay(): void
    {
        FirewallRule::create(['key' => 'web', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 8080, 'port_to' => 8080, 'from' => [], 'locked' => false]);
        $rules = fn (): array => array_column($this->callTool('get_firewall')->json('result.structuredContent.rules'), 'id');
        $job = AgentJob::create(['command' => 'firewall.rules', 'params' => [], 'status' => AgentJob::RUNNING]);

        $this->assertContains('web', $rules());

        $job->update(['status' => AgentJob::SUCCEEDED]);
        $this->assertNotContains('web', $rules());
    }

    /** A field the agent gets later is not sent without a decision. */
    public function testOnlyNamedFieldsOfTheAgentsDataAreSent(): void
    {
        $this->agent->firewall([], [['action' => 'allow', 'proto' => 'tcp', 'port' => '22', 'from' => 'any', 'ipv6' => false, 'extra' => self::MARKER]]);
        $status = $this->agent->call(new SystemStatus)->data;
        $status['auto_updates']['extra'] = self::MARKER;
        $status['node']['extra'] = self::MARKER;
        $status['node']['available'][0]['extra'] = self::MARKER;
        $this->agent->respond('system.status', $status);
        $updates = $this->agent->call(new ZimamUpdates)->data;
        $updates['auto_patch']['extra'] = self::MARKER;
        $this->agent->respond('zimam.updates', $updates);
        ServerStatus::fresh();

        foreach (['get_software' => 'node', 'get_os_updates' => 'automatic', 'get_zimam_updates' => 'auto_patch', 'get_firewall' => 'external'] as $tool => $key) {
            $answer = $this->callTool($tool)->json("result.structuredContent.{$key}");

            $this->assertNotEmpty($answer, $tool);
            $this->assertStringNotContainsString(self::MARKER, json_encode($answer), $tool);
        }
    }

    public function testTheLogBehindATooLongLineSaysItWasCut(): void
    {
        $this->prepare();
        $dir = sys_get_temp_dir().'/'.uniqid('joblog');
        mkdir($dir);
        $path = "{$dir}/{$this->job->agent_job_id}.log";
        file_put_contents($path, "first\n".str_repeat('a', FileJobLogReader::MAX_BYTES + 1)."\nlast\n");
        $this->app->instance(JobLogReader::class, new FileJobLogReader($dir));

        $log = $this->callTool('get_job', ['job' => $this->job->id])->json('result.structuredContent.log');

        $this->assertSame([['first'], true], [$log['lines'], $log['cut']]);
        unlink($path);
        rmdir($dir);
    }

    public function testThePanelsOwnLogIsMaskedToo(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'log');
        file_put_contents($path, "GET /setup/tok3n\nplain\n");
        $this->app->instance(PanelLog::class, new PanelLog($path));

        $answer = $this->callTool('read_log', ['source' => PanelLog::SOURCE])->json('result.structuredContent');

        $this->assertSame(['GET /setup/[redacted]', 'plain'], $answer['lines']);
        unlink($path);
    }

    public function testAJournalEntryHasItsTimeAndUnit(): void
    {
        $this->agent->respond('logs.read', ['entries' => [['cursor' => 's=1', 'time' => '2026-12-01T10:00:00Z', 'priority' => 3, 'unit' => 'ssh.service', 'message' => "two\nlines"]], 'back_cursor' => null]);

        $answer = $this->callTool('read_log', ['source' => 'journal.ssh', 'priority' => 3])->json('result.structuredContent');

        $this->assertSame(['2026-12-01T10:00:00+00:00 ssh.service: two lines'], $answer['lines']);
    }

    public function testNoAnswerHoldsASecret(): void
    {
        $this->prepare();
        $marker = self::MARKER;
        $deploy = "https://panel.test/hooks/deploy/shop/{$marker}";
        $setup = "https://panel.test/setup/{$marker}";
        config(['app.key' => 'base64:'.base64_encode(str_pad($marker, 32, '.'))]);
        $this->user->forceFill(['password' => $marker, 'app_authentication_secret' => $marker])->saveQuietly();
        $this->shop->repository->forceFill(['webhook_secret' => "w{$marker}", 'deploy_token_hash' => "h{$marker}", 'deploy_script' => "curl -X POST {$deploy}"])->save();
        $this->shop->cronJobs()->update(['command' => "curl {$deploy}"]);
        $this->shop->workers()->create(['worker_id' => 'hook', 'kind' => 'custom', 'processes' => 1, 'memory_mb' => 64, 'command' => "curl {$setup}", 'status' => 'active']);
        $this->shop->update(['last_error' => "Failed: {$deploy}"]);
        $this->shop->deployments()->update(['error_message' => "Failed: {$deploy}"]);
        $this->job->update(['params' => ['password' => $marker], 'result' => ['token' => $marker], 'error_message' => "curl: {$deploy}\nsee {$setup}", 'finished_at' => now()]);
        $this->jobLogs[$this->job->agent_job_id] = ["GET {$setup}", "POST {$deploy}"];
        BackupPlan::query()->update(['last_error' => "upload {$setup}"]);
        BackupRun::query()->update(['status' => 'failed', 'error' => "upload {$deploy}"]);
        NotificationChannel::query()->update(['last_error' => "cURL error 6 for https://hooks.slack.com/services/{$marker} with path /services/{$marker}"]);
        NotificationChannel::create(['type' => 'telegram', 'name' => 'Phone', 'events' => [], 'enabled' => true, 'settings' => ['bot_token' => "123456:{$marker}", 'chat_id' => '42'], 'last_error' => "POST https://api.telegram.org/bot123456:{$marker}/sendMessage: 401 for 123456:{$marker}"]);
        $this->agent->respond('logs.read', ['lines' => [['offset' => 0, 'text' => "POST {$deploy} then {$setup}"]], 'search_stopped' => '']);

        $everything = $this->everything();
        $request = $everything->requests()->create(['tool' => 'reboot', 'arguments' => [], 'status' => AiRequest::OPEN, 'expires_at' => now()->addHour()]);
        $calls = [
            ['get_health', []], ['get_server_status', []], ['get_metrics', []], ['get_request', ['request' => $request->public_id]],
            ['get_job', ['job' => $this->job->id]], ['read_log', ['source' => 'file.nginx-error']], ['read_log', ['source' => 'file.certbot', 'search' => 'POST']],
            ['list_logs', ['site' => 'shop']], ['list_databases', ['site' => 'shop']], ['get_security_checks', ['site' => 'shop']],
        ];
        foreach (self::tools() as [$tool, $arguments]) {
            if (! in_array($tool, ['get_job', 'read_log'], true)) {
                $calls[] = [$tool, $arguments];
            }
        }
        foreach ($calls as [$tool, $arguments]) {
            $answer = $this->callTool($tool, $arguments)->assertOk();
            $this->assertNotTrue($answer->json('result.isError'), "{$tool}: ".$answer->json('result.content.0.text'));
            $this->assertStringNotContainsString($marker, $answer->getContent(), $tool);
            $this->assertStringNotContainsString('$2y$', $answer->getContent(), $tool);
        }
    }
}
