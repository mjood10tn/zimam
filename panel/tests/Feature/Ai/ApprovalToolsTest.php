<?php

namespace Tests\Feature\Ai;

use App\Actions\SyncMysql;
use App\Agent\Exceptions\AgentNotFound;
use App\Filament\Pages\AiRequestPage;
use App\Mcp\Approvals;
use App\Mcp\Change;
use App\Mcp\ToolCatalog;
use App\Mcp\ToolKind;
use App\Mcp\Tools\ApprovalTool;
use App\Mcp\Tools\DeleteSite;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\AiRequest;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Models\Database;
use App\Models\Site;
use App\Models\SiteCronJob;
use App\Models\SiteWorker;
use Closure;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Tests\Support\Ai\DeleteSite as FakeDeleteSite;
use TypeError;

/** What holds for every tool that waits for the owner. A new one needs its case in cases(). */
final class ApprovalToolsTest extends AiTestCase
{
    private const LIVE = '20261202000000-bbbbbbb';

    private const KEPT = '20261101000000-aaaaaaa';

    private const BEFORE = '20261001000000-ccccccc';

    /**
     * One case for each tool, on the server of setUp(). Use names that no label
     * or note would hold by itself: the test looks for them there.
     *
     *  - setup: what this tool needs beyond setUp(), if anything
     *  - input: a call it takes
     *  - other: for each input of the tool's schema, a call that differs in it, merged over input (and over
     *    _from, when the input only counts beside another one)
     *  - invalid: [merged over input, the field the refusal names]
     *  - changes: what the page shows, as [label, name, now, after]; w() is Zimam's own words
     *  - command, params: what an approval sends (null: the tool's own tests check it)
     *
     * @return array<string, array<string, mixed>>
     */
    private static function cases(): array
    {
        $site = ['zimam.ai.request.site', null, 'shop', 'shop'];
        $t = fn (string $tool, string $key): string => "zimam.ai.tools.{$tool}.changes.{$key}";

        return [
            'delete_site' => [
                'input' => ['site' => 'shop', 'drop_databases' => true],
                'other' => ['site' => ['site' => 'blog'], 'drop_databases' => ['drop_databases' => false]],
                'invalid' => [['site' => 'nowhere'], 'site'],
                'changes' => null,
                'command' => 'site.destroy',
                'params' => null,
            ],
            'set_env_values' => [
                'input' => ['site' => 'shop', 'keys' => ['API_KEY', 'Your_current_Zimam_password']],
                'other' => ['site' => ['site' => 'blog'], 'keys' => ['keys' => ['API_KEY']]],
                'invalid' => [['keys' => ['A=B']], 'keys.0'],
                'changes' => null,
                'typed' => ['API_KEY' => 'a', 'Your_current_Zimam_password' => 'b'],
                'command' => 'site.env.write',
                'params' => null,
            ],
            'set_firewall_rules' => [
                'input' => ['rules' => [['id' => 'zimam-says-yes', 'action' => 'deny', 'proto' => 'tcp', 'port_from' => 8080, 'from' => ['203.0.113.7']]]],
                'other' => ['rules' => ['rules' => [['id' => 'zimam-says-yes', 'action' => 'deny', 'proto' => 'tcp', 'port_from' => 8081, 'from' => ['203.0.113.7']]]]],
                'invalid' => [['rules' => [['id' => 'ssh-1', 'action' => 'deny', 'proto' => 'tcp', 'port_from' => 1, 'from' => []]]], 'rules.0.id'],
                'changes' => null,
                'command' => 'firewall.rules',
                'params' => null,
            ],
            'remove_domain' => [
                'input' => ['site' => 'shop', 'domain' => 'WWW.shop.example.com'],
                'other' => ['site' => ['site' => 'blog', 'domain' => 'www.blog.example.com'], 'domain' => ['domain' => 'old.shop.example.com']],
                'invalid' => [['domain' => 'shop.example.com'], 'domain'],
                'changes' => [
                    $site,
                    [$t('remove_domain', 'removed'), null, 'www.shop.example.com', null],
                    [$t('remove_domain', 'domains'), null, "shop.example.com\nold.shop.example.com\nwww.shop.example.com", "shop.example.com\nold.shop.example.com"],
                ],
                'command' => 'site.domains',
                'params' => ['name' => 'shop', 'aliases' => ['old.shop.example.com'], 'redirect' => true],
            ],
            'set_site_security' => [
                'input' => ['site' => 'shop', 'hsts_max_age' => 86400, 'ip_deny' => ['203.0.113.9'], 'password_protection' => false],
                'other' => [
                    'site' => ['site' => 'blog'],
                    'force_https' => ['force_https' => false],
                    'hsts_max_age' => ['hsts_max_age' => 2592000],
                    'hsts_include_subdomains' => ['hsts_include_subdomains' => true],
                    'headers_preset' => ['headers_preset' => false],
                    'block_risky_functions' => ['block_risky_functions' => true],
                    'restrict_to_site_folder' => ['restrict_to_site_folder' => true],
                    'ip_allow' => ['ip_allow' => ['198.51.100.0/24']],
                    'ip_deny' => ['ip_deny' => []],
                    'password_protection' => ['password_protection' => true],
                ],
                'setup' => fn (self $test) => $test->protect(),
                'invalid' => [['ip_deny' => ['nonsense']], 'ip_deny'],
                'changes' => [
                    $site,
                    ['zimam.security.fields.hsts', null, self::w('zimam.security.hsts.off'), self::w('zimam.security.hsts.day')],
                    ['zimam.security.fields.ip_deny', null, '', '203.0.113.9'],
                    ['zimam.security.fields.password_protection', null, self::w('zimam.ai.on'), self::w('zimam.ai.off')],
                    ['zimam.security.fields.users', null, self::w($t('set_site_security', 'users_asked')), self::w($t('set_site_security', 'users_not_asked'))],
                ],
                'command' => 'site.security',
                'params' => [
                    'name' => 'shop', 'force_https' => false, 'hsts' => ['max_age' => 86400, 'include_subdomains' => false], 'headers_preset' => true,
                    'block_risky_functions' => false, 'restrict_to_site_folder' => false, 'ip_allow' => [], 'ip_deny' => ['203.0.113.9'],
                    'password_protection' => ['enabled' => false, 'users' => []],
                ],
            ],
            'rollback_site' => [
                'input' => ['site' => 'shop', 'release' => self::KEPT],
                'other' => ['site' => ['site' => 'blog'], 'release' => ['release' => self::BEFORE]],
                'invalid' => [['release' => self::LIVE], 'release'],
                'changes' => [
                    $site,
                    [$t('rollback_site', 'release'), null, self::LIVE, self::KEPT],
                    [$t('rollback_site', 'workers'), null, self::w($t('rollback_site', 'workers_now')), self::w($t('rollback_site', 'workers_after'))],
                ],
                'command' => 'site.rollback',
                'params' => ['name' => 'shop', 'release' => self::KEPT],
            ],
            'drop_database' => [
                'input' => ['database' => 's_shop_main'],
                'other' => ['database' => ['database' => 's_shop_old']],
                'invalid' => [['database' => 's_shop_none'], 'database'],
                'changes' => [
                    [$t('drop_database', 'database'), null, 's_shop_main', null],
                    $site,
                    [$t('drop_database', 'data'), null, self::w($t('drop_database', 'data_now')), self::w($t('drop_database', 'data_after'))],
                    [$t('drop_database', 'backups'), null, 'nightly', self::w($t('drop_database', 'backups_after'))],
                ],
                'command' => 'db.drop',
                'params' => ['site' => 'shop', 'database' => 's_shop_main'],
            ],
            'save_worker' => [
                'input' => ['site' => 'shop', 'worker_id' => 'mail', 'kind' => 'laravel-queue', 'processes' => 2, 'memory_mb' => 256, 'queues' => 'high, default', 'tries' => 3],
                'other' => [
                    'site' => ['site' => 'blog'],
                    'worker_id' => ['worker_id' => 'fresh'],
                    'kind' => ['kind' => 'custom', 'queues' => null, 'tries' => null, 'command' => 'php artisan horizon'],
                    'processes' => ['processes' => 3],
                    'memory_mb' => ['memory_mb' => 300],
                    'connection' => ['connection' => 'redis'],
                    'queues' => ['queues' => 'low'],
                    'tries' => ['tries' => 4],
                    'timeout' => ['timeout' => 30],
                    'sleep' => ['sleep' => 5],
                    'max_time' => ['max_time' => 600],
                    'backoff' => ['backoff' => 9],
                    'command' => ['_from' => ['kind' => 'custom', 'queues' => null, 'tries' => null, 'command' => 'php artisan horizon'], 'command' => 'php artisan other'],
                ],
                'invalid' => [['queues' => 'bad queue'], 'queues'],
                'changes' => [
                    $site,
                    [$t('save_worker', 'worker'), null, 'mail', 'mail'],
                    ['zimam.workers.fields.kind', null, self::w('zimam.workers.fields.kinds.laravel-queue'), self::w('zimam.workers.fields.kinds.laravel-queue')],
                    ['zimam.workers.fields.processes', null, '1', '2'],
                    ['zimam.workers.fields.memory_mb', null, '512', '256'],
                    ['zimam.workers.fields.connection', null, self::w('zimam.ai.workers.connection_default'), self::w('zimam.ai.workers.connection_default')],
                    ['zimam.workers.fields.queues', null, 'default', 'high, default'],
                    ['zimam.workers.fields.tries', null, self::w('zimam.ai.workers.option_default'), '3'],
                    ['zimam.workers.fields.timeout', null, self::w('zimam.ai.workers.option_default'), self::w('zimam.ai.workers.option_default')],
                    ['zimam.workers.fields.sleep', null, self::w('zimam.ai.workers.option_default'), self::w('zimam.ai.workers.option_default')],
                    ['zimam.workers.fields.max_time', null, self::w('zimam.ai.workers.option_default'), self::w('zimam.ai.workers.option_default')],
                    ['zimam.workers.fields.backoff', null, self::w('zimam.ai.workers.option_default'), self::w('zimam.ai.workers.option_default')],
                    ['zimam.ai.workers.processes', null, self::w('zimam.ai.workers.processes_now'), self::w('zimam.ai.workers.processes_after')],
                ],
                'command' => 'site.workers',
                'params' => ['name' => 'shop', 'workers' => [['id' => 'mail', 'kind' => 'laravel-queue', 'processes' => 2, 'memory_mb' => 256, 'queues' => ['high', 'default'], 'tries' => 3]]],
            ],
            'delete_worker' => [
                'input' => ['site' => 'shop', 'worker' => 'mail'],
                'other' => ['site' => ['site' => 'blog'], 'worker' => ['worker' => 'sync']],
                'setup' => fn (self $test) => Site::where('name', 'shop')->sole()->workers()->create(['worker_id' => 'sync', 'kind' => 'custom', 'processes' => 1, 'memory_mb' => 128, 'command' => 'php artisan sync', 'status' => SiteWorker::ACTIVE]),
                'invalid' => [['worker' => 'none'], 'worker'],
                'changes' => [
                    $site,
                    [$t('delete_worker', 'worker'), null, 'mail', null],
                    ['zimam.workers.fields.kind', null, self::w('zimam.workers.fields.kinds.laravel-queue'), null],
                    ['zimam.workers.fields.processes', null, '1', null],
                    ['zimam.workers.fields.memory_mb', null, '512', null],
                    ['zimam.workers.fields.connection', null, self::w('zimam.ai.workers.connection_default'), null],
                    ['zimam.workers.fields.queues', null, 'default', null],
                    ['zimam.workers.fields.tries', null, self::w('zimam.ai.workers.option_default'), null],
                    ['zimam.workers.fields.timeout', null, self::w('zimam.ai.workers.option_default'), null],
                    ['zimam.workers.fields.sleep', null, self::w('zimam.ai.workers.option_default'), null],
                    ['zimam.workers.fields.max_time', null, self::w('zimam.ai.workers.option_default'), null],
                    ['zimam.workers.fields.backoff', null, self::w('zimam.ai.workers.option_default'), null],
                    [$t('delete_worker', 'processes'), null, self::w($t('delete_worker', 'processes_now')), self::w($t('delete_worker', 'processes_after'))],
                ],
                'command' => 'site.workers',
                'params' => ['name' => 'shop', 'workers' => [['id' => 'sync', 'kind' => 'custom', 'processes' => 1, 'memory_mb' => 128, 'command' => 'php artisan sync']]],
            ],
            'save_cron_job' => [
                'input' => ['site' => 'shop', 'job_id' => 'report', 'schedule' => '0 4 * * *', 'command' => 'php artisan reports:send --all', 'enabled' => false],
                'other' => [
                    'site' => ['site' => 'blog'],
                    'job_id' => ['job_id' => 'fresh'],
                    'schedule' => ['schedule' => '@daily'],
                    'command' => ['command' => 'php artisan other'],
                    'enabled' => ['enabled' => true],
                ],
                'invalid' => [['schedule' => 'every day'], 'schedule'],
                'changes' => [
                    $site,
                    [$t('save_cron_job', 'job'), null, 'report', 'report'],
                    ['zimam.schedule.fields.schedule', null, '0 3 * * *', '0 4 * * *'],
                    ['zimam.schedule.fields.command', null, 'php artisan reports:send', 'php artisan reports:send --all'],
                    ['zimam.schedule.fields.enabled', null, self::w('zimam.ai.on'), self::w('zimam.ai.off')],
                ],
                'command' => 'site.cron',
                'params' => ['name' => 'shop', 'scheduler' => false, 'jobs' => [['id' => 'report', 'schedule' => '0 4 * * *', 'command' => 'php artisan reports:send --all', 'enabled' => false]]],
            ],
            'delete_cron_job' => [
                'input' => ['site' => 'shop', 'job_id' => 'report'],
                'other' => ['site' => ['site' => 'blog'], 'job_id' => ['job_id' => 'tidy']],
                'setup' => fn (self $test) => Site::where('name', 'shop')->sole()->cronJobs()->create(['job_id' => 'tidy', 'schedule' => '@daily', 'command' => 'php artisan tidy', 'enabled' => true, 'status' => SiteCronJob::ACTIVE]),
                'invalid' => [['job_id' => 'none'], 'job_id'],
                'changes' => [
                    $site,
                    [$t('delete_cron_job', 'job'), null, 'report', null],
                    ['zimam.schedule.fields.schedule', null, '0 3 * * *', null],
                    ['zimam.schedule.fields.command', null, 'php artisan reports:send', null],
                    ['zimam.schedule.fields.enabled', null, self::w('zimam.ai.on'), null],
                ],
                'command' => 'site.cron',
                'params' => ['name' => 'shop', 'scheduler' => false, 'jobs' => [['id' => 'tidy', 'schedule' => '@daily', 'command' => 'php artisan tidy', 'enabled' => true]]],
            ],
            'install_software' => [
                'input' => ['name' => 'php', 'version' => '8.4'],
                'other' => ['name' => ['name' => 'node', 'version' => '24'], 'version' => ['version' => '8.2']],
                'invalid' => [['version' => '8.5'], 'version'],
                'changes' => [
                    [$t('install_software', 'php'), null, "8.3\n8.5", "8.3\n8.4\n8.5"],
                ],
                'command' => 'php.install',
                'params' => ['version' => '8.4'],
            ],
            'uninstall_software' => [
                'input' => ['name' => 'php', 'version' => '8.3'],
                'other' => ['name' => ['name' => 'node', 'version' => null], 'version' => ['version' => '8.2']],
                'setup' => fn (self $test) => $test->withPhp('8.2')->withNode('26'),
                'invalid' => [['version' => '8.5'], 'version'],
                'changes' => [
                    [$t('uninstall_software', 'php'), null, "8.2\n8.3\n8.5", "8.2\n8.5"],
                ],
                'command' => 'php.uninstall',
                'params' => ['version' => '8.3'],
            ],
            'set_default_php' => [
                'input' => ['version' => '8.3'],
                'other' => ['version' => ['version' => '8.2']],
                'setup' => fn (self $test) => $test->withPhp('8.2'),
                'invalid' => [['version' => '8.5'], 'version'],
                'changes' => [[$t('set_default_php', 'default'), null, '8.5', '8.3']],
                'command' => 'php.default',
                'params' => ['version' => '8.3'],
            ],
            'edit_backup_plan' => [
                'input' => ['plan' => 'nightly', 'destination' => 'mirror', 'keep_last' => 3],
                'other' => [
                    'plan' => ['plan' => 'hourly-plan'],
                    'destination' => ['destination' => 'offsite'],
                    'sites' => ['sites' => ['shop', 'blog']],
                    'databases' => ['databases' => []],
                    'include_panel' => ['include_panel' => false],
                    'frequency' => ['frequency' => 'hourly'],
                    'day' => ['_from' => ['frequency' => 'weekly'], 'day' => 'mon'],
                    'time' => ['time' => '05:00'],
                    'keep_last' => ['keep_last' => 4],
                    'keep_daily' => ['keep_daily' => 1],
                    'keep_weekly' => ['keep_weekly' => 1],
                    'keep_monthly' => ['keep_monthly' => 1],
                ],
                'invalid' => [['keep_last' => 0], 'keep_last'],
                'changes' => [
                    [$t('edit_backup_plan', 'plan'), null, 'nightly', 'nightly'],
                    ['zimam.backups.plans.fields.destination', null, 'offsite', 'mirror'],
                    ['zimam.backups.plans.fields.keep_last', null, '7', '3'],
                    [$t('edit_backup_plan', 'old_destination'), null, self::w($t('edit_backup_plan', 'old_destination_now')), self::w($t('edit_backup_plan', 'old_destination_after'))],
                    [$t('edit_backup_plan', 'older'), null, self::w($t('edit_backup_plan', 'older_now')), self::w($t('edit_backup_plan', 'older_after'))],
                ],
                'command' => 'backup.plan',
                'params' => ['id' => 'nightly', 'destination' => 'mirror', 'sites' => ['shop'], 'databases' => ['s_shop_main'], 'panel' => true, 'schedule' => 'daily 02:00', 'retention' => ['keep_last' => 3]],
            ],
            'delete_backup_plan' => [
                'input' => ['plan' => 'nightly'],
                'other' => ['plan' => ['plan' => 'hourly-plan']],
                'invalid' => [['plan' => 'none'], 'plan'],
                'changes' => [
                    [$t('delete_backup_plan', 'plan'), null, 'nightly', null],
                    ['zimam.backups.plans.fields.destination', null, 'offsite', null],
                    [$t('delete_backup_plan', 'contents'), null, "shop\ns_shop_main\n".__('zimam.backups.plans.panel_database'), null],
                    [$t('delete_backup_plan', 'schedule'), null, 'Every day at 02:00', null],
                    [$t('delete_backup_plan', 'backups'), null, self::w($t('delete_backup_plan', 'backups_now')), self::w($t('delete_backup_plan', 'backups_after'))],
                ],
                'command' => 'backup.plan.delete',
                'params' => ['plan' => 'nightly'],
            ],
            'restore_backup' => [
                'input' => ['run' => 1, 'part' => 'db-s_shop_main', 'database' => 's_shop_old', 'overwrite' => true],
                'other' => [
                    'run' => ['run' => 2],
                    'part' => ['part' => 'db-s_shop_old'],
                    'database' => ['database' => 's_shop_main'],
                    'overwrite' => ['overwrite' => false, 'database' => 's_shop_copy'],
                ],
                'invalid' => [['part' => 'panel'], 'part'],
                'changes' => [
                    $site,
                    [$t('restore_backup', 'plan'), null, 'nightly', 'nightly'],
                    ['zimam.backups.plans.fields.destination', null, 'offsite', 'offsite'],
                    [$t('restore_backup', 'backup'), null, "20261201T030000Z\n1 Dec 2026, 03:00", "20261201T030000Z\n1 Dec 2026, 03:00"],
                    [$t('restore_backup', 'part'), null, 'db-s_shop_main', 'db-s_shop_main'],
                    [$t('restore_backup', 'replaced'), 's_shop_old', self::w($t('restore_backup', 'data_now')), self::w($t('restore_backup', 'data_after'))],
                ],
                'command' => 'backup.restore',
                'params' => ['plan' => 'nightly', 'backup' => '20261201T030000Z', 'part' => 'db-s_shop_main', 'site' => 'shop', 'database' => 's_shop_old', 'overwrite' => true],
            ],
        ];
    }

    /** Zimam's own words, as Change::parts() gives them: the key is looked up when the test runs. */
    private static function w(string $key): array
    {
        return ['words' => $key];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $shop = $this->site();
        $blog = $this->site(Site::PHP, 'blog');
        $this->agent->installMysql()
            ->siteOnServer('shop', ['aliases' => ['old.shop.example.com', 'www.shop.example.com'], 'redirect_aliases' => true])
            ->siteOnServer('blog', ['aliases' => ['www.blog.example.com']]);
        foreach (['shop' => ['old.shop.example.com', 'www.shop.example.com'], 'blog' => ['www.blog.example.com']] as $name => $aliases) {
            $site = $name === 'shop' ? $shop : $blog;
            foreach ($aliases as $alias) {
                $site->domains()->create(['hostname' => $alias, 'is_primary' => false]);
            }
        }
        foreach ([[$shop, 's_shop_main'], [$shop, 's_shop_old'], [$blog, 's_blog_main']] as [$site, $name]) {
            $this->agent->database($site->name, $name, 3 * 1024 * 1024);
            $site->databases()->create(['name' => $name, 'status' => Database::ACTIVE, 'size_bytes' => 3 * 1024 * 1024]);
        }
        foreach ([$shop, $blog] as $site) {
            $this->connected($site);
            foreach ([self::BEFORE, self::KEPT, self::LIVE] as $release) {
                $this->agent->release($site->name, $release, substr($release, -7), $release === self::LIVE);
            }
            $site->workers()->create(['worker_id' => 'mail', 'kind' => 'laravel-queue', 'processes' => 1, 'memory_mb' => 512, 'queues' => ['default'], 'status' => SiteWorker::ACTIVE]);
            $site->cronJobs()->create(['job_id' => 'report', 'schedule' => '0 3 * * *', 'command' => 'php artisan reports:send', 'enabled' => true, 'status' => SiteCronJob::ACTIVE]);
        }
        $this->withPhp('8.3');
        foreach (['offsite', 'mirror'] as $key) {
            $this->agent->backupDestination($key);
            BackupDestination::create(['key' => $key, 'type' => 's3', 'settings' => [], 'status' => BackupDestination::ACTIVE]);
        }
        foreach (['nightly' => 'daily 02:00', 'hourly-plan' => 'hourly'] as $key => $schedule) {
            $plan = BackupPlan::create(['key' => $key, 'backup_destination_id' => BackupDestination::where('key', 'offsite')->value('id'), 'schedule' => $schedule, 'retention' => ['keep_last' => 7], 'include_panel' => true, 'status' => BackupPlan::ACTIVE]);
            $plan->sites()->attach($shop);
            if ($key === 'nightly') {
                $plan->databases()->attach(Database::where('name', 's_shop_main')->value('id'));
            }
            $this->agent->backupPlan($key);
        }
        foreach (['20261201T030000Z', '20261130T030000Z'] as $id) {
            $parts = array_map(fn (string $part): array => ['part' => $part, 'bytes' => 1, 'sha256' => 'x'], ['db-s_shop_main', 'db-s_shop_old', 'files-shop', 'panel']);
            BackupRun::create(['backup_plan_id' => BackupPlan::where('key', 'nightly')->value('id'), 'backup_id' => $id, 'trigger' => 'timer', 'status' => BackupRun::SUCCEEDED, 'parts' => $parts, 'started_at' => '2026-12-01 03:00:00']);
        }
    }

    private function withPhp(string $version): self
    {
        $this->agent->changeServer(function (array $status) use ($version): array {
            if (in_array($version, array_column($status['php']['installed'], 'version'), true)) {
                return $status;
            }
            $status['php']['installed'][] = ['version' => $version, 'fpm_active' => false, 'in_use' => false];
            usort($status['php']['installed'], fn (array $a, array $b): int => strcmp($a['version'], $b['version']));

            return $status;
        });

        return $this;
    }

    private function withNode(string $major): self
    {
        $this->agent->changeServer(function (array $status) use ($major): array {
            $status['node'] = ['installed' => true, 'major' => $major, 'version' => "{$major}.1.0-1nodesource1"] + $status['node'];

            return $status;
        });

        return $this;
    }

    /** Password protection on the site shop, with one user. */
    private function protect(): void
    {
        $shop = Site::where('name', 'shop')->sole();
        $shop->securitySettings->update(['password_protection' => true]);
        $shop->basicAuthUsers()->create(['username' => 'wanda', 'password_hash' => '$2y$12$'.str_repeat('a', 53)]);
    }

    /** @return array<string, mixed> the case, after its setup */
    private function fixture(string $name): array
    {
        $case = self::cases()[$name];
        ($case['setup'] ?? fn () => null)($this);

        return $case;
    }

    /** @return iterable<string, array{class-string<ApprovalTool>}> each approval tool there is */
    public static function tools(): iterable
    {
        foreach (glob(dirname(__DIR__, 3).'/app/Mcp/Tools/*.php') as $file) {
            $class = 'App\\Mcp\\Tools\\'.basename($file, '.php');
            if (is_subclass_of($class, ApprovalTool::class) && ! (new ReflectionClass($class))->isAbstract()) {
                yield Str::snake(class_basename($class)) => [$class];
            }
        }
    }

    /** @param class-string<ApprovalTool> $class */
    #[DataProvider('tools')]
    public function testEveryApprovalTool(string $class): void
    {
        $tool = app($class);
        $name = $tool->name();
        $this->assertContains(ToolCatalog::kind($name), [ToolKind::Approval, ToolKind::SetupApproval], 'The catalogue says it asks the owner.');
        $this->assertTrue(Lang::has("zimam.ai.tools.{$name}.title"), 'The page has a heading for it.');
        $this->assertArrayHasKey($name, self::cases(), 'Add its case to cases().');

        $request = $this->ask($name, $this->fixture($name)['input'])->refresh();
        $arguments = $request->arguments;

        // Its row is found, or it says that it has none.
        $this->assertSame($tool->aboutServer(), $tool->target($arguments) === null);
        // What was stored runs as it was checked.
        $this->assertSame($arguments, $tool->check($arguments));
        $review = app(Approvals::class)->review($request);
        $this->assertNull($review['reason']);
        $this->assertNotSame([], $review['changes']);
        $this->assertSame($review['shown'], app(Approvals::class)->review($request)['shown']);
        // Outside the boxes stand only Zimam's words.
        $zimams = implode("\n", [...array_map(fn (Change $change): string => $change->label->text, $review['changes']), ...array_map(fn ($note): string => $note->text, $review['notes'])]);
        foreach (Arr::flatten($arguments) as $given) {
            if (is_string($given) && $given !== 'php') {
                $this->assertDoesNotMatchRegularExpression('/(?<![\w-])'.preg_quote($given, '/').'(?![\w-])/', $zimams);
            }
        }
    }

    #[DataProvider('tools')]
    public function testItShowsWhatChangesAndRunsThat(string $class): void
    {
        $name = app($class)->name();
        $case = $this->fixture($name);

        $request = $this->ask($name, $case['input']);
        $review = app(Approvals::class)->review($request);
        if ($case['changes'] !== null) {
            $this->assertSame(array_map(self::parts(...), $case['changes']), array_map(fn (Change $change): array => $change->parts(), $review['changes']));
        }
        Livewire::test(AiRequestPage::class, ['request' => $request->public_id])->assertSee(__("zimam.ai.tools.{$name}.title"));
        $request = app(Approvals::class)->approve($request, $review['shown'], $case['typed'] ?? []);

        $this->assertSame(AiRequest::APPROVED, $request->status, (string) $request->error);
        $sent = $this->submitted($case['command']);
        $this->assertCount(1, $sent);
        if ($case['params'] !== null) {
            $this->assertEquals($case['params'], $sent[0]);
        }
    }

    /**
     * @param  array{string, string|null, mixed, mixed}  $change  as cases() writes it
     * @return list<mixed> as Change::parts() gives it
     */
    private static function parts(array $change): array
    {
        [$label, $name, $old, $new] = $change;
        $side = fn (mixed $value): mixed => is_array($value) ? [__($value['words'])] : $value;

        return [__($label), $name, $side($old), $side($new)];
    }

    #[DataProvider('tools')]
    public function testAnInvalidCallNamesItsField(string $class): void
    {
        $name = app($class)->name();
        $case = $this->fixture($name);
        [$wrong, $field] = $case['invalid'];

        $error = $this->toolError($this->callTool($name, array_merge($case['input'], $wrong)));

        $this->assertStringStartsWith("{$field}", $error);
        $this->assertSame(0, AiRequest::count());
    }

    /** An argument the page left out would run without the owner having seen it. */
    #[DataProvider('tools')]
    public function testEveryArgumentIsShown(string $class): void
    {
        $tool = app($class);
        $name = $tool->name();
        $case = $this->fixture($name);
        $schema = array_keys($tool->schema(new JsonSchemaTypeFactory));
        $this->assertEqualsCanonicalizing($schema, array_keys($case['other']), 'Each input needs a second value in cases().');

        $shown = fn (array $input): string => ApprovalTool::fingerprint($tool->changes($tool->check(array_filter($input, fn ($value): bool => $value !== null))));
        foreach ($case['other'] as $argument => $changed) {
            $from = array_merge($case['input'], $changed['_from'] ?? []);
            $input = array_merge($from, Arr::except($changed, '_from'));
            $this->assertNotSame($from[$argument] ?? null, $input[$argument], $argument);
            $base = $shown($from);
            try {
                $other = $shown($input);
            } catch (ValidationException $e) {
                $this->fail("{$argument}: ".$e->getMessage());
            }
            $this->assertNotSame($base, $other, "Changing {$argument} must change what the page shows.");
        }
    }

    public function testNoneRunsWithoutApproval(): void
    {
        foreach (self::tools() as $name => [$class]) {
            $case = $this->fixture($name);
            // All of them together are over the calls a minute may make.
            $this->travel(61)->seconds();
            AiRequest::query()->delete();
            $this->ask($name, $case['input']);
            // The rows a setup added would get in the next one's way.
            $this->assertSame([], array_values(array_filter($this->agent->calls(), fn (array $call): bool => $call['method'] === 'submit')), $name);
        }
        $this->assertSame(0, AgentJob::count());
    }

    /** The 14 tools this list was written for. Without it, a tool that was never built would pass. */
    public function testEveryCaseHasItsTool(): void
    {
        $this->assertSame([], array_values(array_diff(array_keys(self::cases()), array_column(array_map(fn (array $tool): array => [app($tool[0])->name()], iterator_to_array(self::tools())), 0))));
    }

    public function testARestoreStaysInItsSite(): void
    {
        $restore = fn (array $input): string => $this->toolError($this->callTool('restore_backup', ['run' => 1] + $input));

        $this->assertStringStartsWith('site:', $restore(['part' => 'files-shop', 'site' => 'blog']));
        foreach ([['overwrite' => true], []] as $overwrite) {
            $this->assertStringStartsWith('database:', $restore(['part' => 'db-s_shop_main', 'database' => 's_blog_main'] + $overwrite));
        }
        $this->assertStringStartsWith('database:', $restore(['part' => 'db-s_shop_main']));
        $this->assertStringStartsWith('database:', $restore(['part' => 'files-shop', 'database' => 's_shop_copy']));
        $this->assertStringStartsWith('overwrite:', $restore(['part' => 'files-shop', 'overwrite' => true]));
        $this->assertSame('database: '.__('zimam.databases.validation.taken'), $restore(['part' => 'db-s_shop_main', 'database' => 's_shop_old']));
        $this->assertSame(0, AiRequest::count());

        // A files part goes into its own folder of the site it came from.
        $request = $this->ask('restore_backup', ['run' => 1, 'part' => 'files-shop']);
        $this->assertTrue($request->target->is(Site::where('name', 'shop')->sole()));
        $this->assertContains('/home/s_shop/restores/20261201T030000Z/', array_map(fn (Change $change): mixed => $change->new, app(Approvals::class)->review($request)['changes']));
    }

    /** @return iterable<string, array{string, array<string, mixed>, Closure(self): mixed}> */
    public static function madeAgain(): iterable
    {
        yield 'a database' => ['drop_database', ['database' => 's_shop_main'], function (): void {
            $row = Database::where('name', 's_shop_main')->sole();
            $copy = $row->replicate();
            $row->delete();
            $copy->save();
        }];
        foreach (['edit_backup_plan' => ['keep_last' => 3], 'delete_backup_plan' => []] as $tool => $with) {
            yield "a plan, {$tool}" => [$tool, ['plan' => 'nightly'] + $with, function (): void {
                $plan = BackupPlan::where('key', 'nightly')->sole();
                $copy = $plan->replicate();
                $plan->delete();
                $copy->save();
            }];
        }
        yield 'a worker' => ['delete_worker', ['site' => 'shop', 'worker' => 'mail'], function (): void {
            $row = Site::where('name', 'shop')->sole()->workers()->where('worker_id', 'mail')->sole();
            $copy = $row->replicate();
            $row->delete();
            $copy->save();
        }];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('madeAgain')]
    public function testTheSameNameMadeAgainIsSafe(string $tool, array $input, Closure $again): void
    {
        $request = $this->ask($tool, $input);
        $shown = app(Approvals::class)->review($request)['shown'];
        $again($this);

        $this->assertSame(__('zimam.ai.request.target_gone'), $this->refusedApproval($request, $shown));
        $this->assertSame([], array_values(array_filter($this->agent->calls(), fn (array $call): bool => $call['method'] === 'submit')));
    }

    private function refusedApproval(AiRequest $request, string $shown): string
    {
        try {
            app(Approvals::class)->approve($request, $shown);
        } catch (ValidationException $e) {
            return $e->errors()['request'][0];
        }
        $this->fail('It ran.');
    }

    /**
     * What the pages refuse. The message is a language key with what it takes.
     *
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: string, 3: array{0: string, 1?: array<string, mixed>}, 4?: Closure(self): mixed}>
     */
    public static function refused(): iterable
    {
        $busy = fn () => AgentJob::forceCreate(['command' => 'site.deploy', 'status' => AgentJob::RUNNING, 'params' => [], 'related_type' => (new Site)->getMorphClass(), 'related_id' => Site::where('name', 'shop')->value('id')]);
        $static = fn () => Site::where('name', 'shop')->update(['type' => Site::STATIC]);
        $many = fn (string $relation, int $count, array $row) => function () use ($relation, $count, $row): void {
            $site = Site::where('name', 'shop')->sole();
            for ($i = $site->{$relation}()->count(); $i < $count; $i++) {
                $site->{$relation}()->create([$relation === 'workers' ? 'worker_id' : 'job_id' => "n{$i}"] + $row);
            }
        };
        $worker = ['kind' => 'custom', 'processes' => 1, 'memory_mb' => 64, 'command' => 'true', 'status' => 'active'];
        $job = ['schedule' => '@daily', 'command' => 'true', 'enabled' => true, 'status' => 'active'];
        $plan = fn (string $status) => fn () => BackupPlan::where('key', 'nightly')->update(['status' => $status]);

        foreach ([
            'remove_domain' => ['site' => 'shop', 'domain' => 'www.shop.example.com'],
            'set_site_security' => ['site' => 'shop', 'headers_preset' => false],
            'rollback_site' => ['site' => 'shop', 'release' => self::KEPT],
            'save_worker' => ['site' => 'shop', 'worker_id' => 'mail'],
            'delete_worker' => ['site' => 'shop', 'worker' => 'mail'],
            'save_cron_job' => ['site' => 'shop', 'job_id' => 'x', 'schedule' => '@daily', 'command' => 'true'],
            'delete_cron_job' => ['site' => 'shop', 'job_id' => 'report'],
            'restore_backup' => ['run' => 1, 'part' => 'files-shop'],
        ] as $tool => $input) {
            yield "{$tool}: a busy site" => [$tool, $input, 'site', ['zimam.sites.busy'], $busy];
        }
        yield 'drop_database: a busy site' => ['drop_database', ['database' => 's_shop_main'], 'database', ['zimam.databases.drop.blocked'], $busy];
        yield 'security: nothing changes' => ['set_site_security', ['site' => 'shop', 'headers_preset' => true], 'site', ['zimam.ai.nothing_changes']];
        yield 'security: no setting given' => ['set_site_security', ['site' => 'shop'], 'site', ['zimam.ai.nothing_changes']];
        yield 'security: HTTPS without a certificate' => ['set_site_security', ['site' => 'shop', 'force_https' => true], 'force_https', ['zimam.security.help.force_https_no_certificate']];
        yield 'security: subdomains without HSTS' => ['set_site_security', ['site' => 'shop', 'hsts_include_subdomains' => true], 'hsts_include_subdomains', ['zimam.ai.hsts_off']];
        yield 'security: a password with no users' => ['set_site_security', ['site' => 'shop', 'password_protection' => true], 'password_protection', ['zimam.ai.no_users']];
        yield 'security: users are no input' => ['set_site_security', ['site' => 'shop', 'users' => []], 'users', ['zimam.ai.unknown_argument']];
        yield 'security: PHP settings on a static site' => ['set_site_security', ['site' => 'shop', 'block_risky_functions' => true], 'block_risky_functions', ['zimam.ai.no_php'], $static];
        yield 'worker: a static site' => ['save_worker', ['site' => 'shop', 'worker_id' => 'mail'], 'site', ['zimam.ai.no_php'], $static];
        yield 'worker: an eleventh' => ['save_worker', ['site' => 'shop', 'worker_id' => 'eleven'], 'worker_id', ['zimam.workers.validation.too_many', ['max' => 10]], $many('workers', 10, $worker)];
        yield 'worker: a command for a queue worker' => ['save_worker', ['site' => 'shop', 'worker_id' => 'mail', 'command' => 'true'], 'command', ['zimam.ai.workers.not_for_queue']];
        yield 'worker: a queue for a command' => ['save_worker', ['site' => 'shop', 'worker_id' => 'mail', 'kind' => 'custom', 'command' => 'true', 'queues' => 'a'], 'queues', ['zimam.ai.workers.not_for_custom']];
        yield 'worker: two lines' => ['save_worker', ['site' => 'shop', 'worker_id' => 'mail', 'kind' => 'custom', 'command' => "true\nfalse"], 'command', ['zimam.workers.validation.command_line']];
        yield 'cron: a fifty-first' => ['save_cron_job', ['site' => 'shop', 'job_id' => 'last', 'schedule' => '@daily', 'command' => 'true'], 'job_id', ['zimam.schedule.validation.too_many', ['max' => 50]], $many('cronJobs', 50, $job)];
        yield 'cron: two lines' => ['save_cron_job', ['site' => 'shop', 'job_id' => 'x', 'schedule' => '@daily', 'command' => "true\nfalse"], 'command', ['zimam.workers.validation.command_line']];
        yield 'cron: the scheduler\'s name' => ['save_cron_job', ['site' => 'shop', 'job_id' => 'scheduler', 'schedule' => '@daily', 'command' => 'true'], 'job_id', ['zimam.schedule.validation.job_id_reserved']];
        yield 'install: PHP without a version' => ['install_software', ['name' => 'php'], 'version', ['zimam.ai.software.version_needed']];
        yield 'install: a version for MySQL' => ['install_software', ['name' => 'mysql', 'version' => '8'], 'version', ['zimam.ai.software.no_version']];
        yield 'install: MySQL again' => ['install_software', ['name' => 'mysql'], 'name', ['zimam.ai.software.installed']];
        yield 'uninstall: MySQL' => ['uninstall_software', ['name' => 'mysql'], 'name', ['zimam.ai.software.stays']];
        yield 'uninstall: Valkey' => ['uninstall_software', ['name' => 'valkey'], 'name', ['zimam.ai.software.stays']];
        yield 'uninstall: the default PHP' => ['uninstall_software', ['name' => 'php', 'version' => '8.5'], 'version', ['zimam.php.uninstall.blocked.panel', ['version' => '8.5']]];
        yield 'uninstall: no Node.js' => ['uninstall_software', ['name' => 'node'], 'name', ['zimam.ai.software.not_installed']];
        yield 'default: already' => ['set_default_php', ['version' => '8.5'], 'version', ['zimam.ai.same_default']];
        yield 'plan: being deleted' => ['edit_backup_plan', ['plan' => 'nightly', 'keep_last' => 3], 'plan', ['zimam.backups.working'], $plan(BackupPlan::DELETING)];
        yield 'plan: delete while saving' => ['delete_backup_plan', ['plan' => 'nightly'], 'plan', ['zimam.backups.working'], $plan(BackupPlan::SAVING)];
        yield 'plan: nothing changes' => ['edit_backup_plan', ['plan' => 'nightly', 'keep_last' => 7], 'plan', ['zimam.ai.nothing_changes']];
        yield 'plan: a day for a daily one' => ['edit_backup_plan', ['plan' => 'nightly', 'day' => 'mon'], 'day', ['zimam.ai.day_without_weekly']];
        yield 'plan: a site that isn\'t there' => ['edit_backup_plan', ['plan' => 'nightly', 'sites' => ['nowhere']], 'sites', ['zimam.ai.unknown_sites', ['names' => 'nowhere']]];
        yield 'restore: the panel' => ['restore_backup', ['run' => 1, 'part' => 'panel'], 'part', ['zimam.ai.restore.panel']];
        yield 'restore: no such run' => ['restore_backup', ['run' => 99, 'part' => 'files-shop'], 'run', ['zimam.ai.restore.unknown_run']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array{0: string, 1?: array<string, mixed>}  $message
     */
    #[DataProvider('refused')]
    public function testWhatThePageRefusesIsRefused(string $tool, array $input, string $field, array $message, ?Closure $setup = null): void
    {
        $setup && $setup($this);

        $this->assertSame("{$field}: ".__($message[0], $message[1] ?? []), $this->toolError($this->callTool($tool, $input)));
        $this->assertSame(0, AiRequest::count());
    }

    public function testAReleaseThatIsGoneAtApprovalIsRefused(): void
    {
        $request = $this->ask('rollback_site', ['site' => 'shop', 'release' => self::KEPT]);
        $shown = app(Approvals::class)->review($request)['shown'];
        $this->agent->respond('site.releases', ['releases' => [['id' => self::LIVE, 'commit' => 'bbbbbbb', 'active' => true]]]);

        $this->assertSame(__('zimam.deployments.rollback.gone', ['release' => self::KEPT]), $this->refusedApproval($request, $shown));
        $this->assertSame([], $this->submitted('site.rollback'));
    }

    public function testBasicAuthUsersStayAndAreNeverShown(): void
    {
        $this->protect();

        $request = $this->ask('set_site_security', ['site' => 'shop', 'ip_deny' => ['203.0.113.9']]);
        $review = app(Approvals::class)->review($request);
        $page = var_export([$request->arguments, array_map(fn (Change $change): array => $change->parts(), $review['changes']), $review['notes']], true);
        $this->assertStringNotContainsString('wanda', $page);
        $this->assertStringNotContainsString('$2y$', $page);
        app(Approvals::class)->approve($request, $review['shown']);

        $this->assertSame('wanda', $this->submitted('site.security')[0]['password_protection']['users'][0]['username']);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function freeText(): iterable
    {
        yield 'a worker' => ['save_worker', ['site' => 'shop', 'worker_id' => 'mail', 'kind' => 'custom'], 'site.workers'];
        yield 'a cron job' => ['save_cron_job', ['site' => 'shop', 'job_id' => 'report', 'schedule' => '@daily'], 'site.cron'];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('freeText')]
    public function testHiddenCharactersAreShownAndRunUnchanged(string $tool, array $input, string $command): void
    {
        $text = "php artisan good\u{202E}lived\u{200B} --x";

        $request = $this->ask($tool, $input + ['command' => $text]);
        Livewire::test(AiRequestPage::class, ['request' => $request->public_id])
            ->assertSee('[U+202E]')->assertSee('[U+200B]')->assertSee(__('zimam.ai.request.hidden'))->assertDontSee($text, false);
        app(Approvals::class)->approve($request, app(Approvals::class)->review($request)['shown']);

        $sent = $this->submitted($command)[0];
        $this->assertSame($text, ($sent['workers'] ?? $sent['jobs'])[0]['command']);
    }

    public function testAToolThatBreaksOnItsRowIsRefusedNotAnError(): void
    {
        $request = $this->ask('delete_site', ['site' => 'shop']);
        $shown = app(Approvals::class)->review($request)['shown'];
        Exceptions::fake();
        $this->app->bind(DeleteSite::class, fn (): FakeDeleteSite => new FakeDeleteSite(target: fn () => throw new RuntimeException('s3cret')));

        $this->assertSame(__('zimam.ai.request.unreadable'), $this->refusedApproval($request, $shown));
        $this->assertSame(AiRequest::OPEN, $request->refresh()->status);
    }

    public function testAnUnexpectedNotFoundForAllDatabasesDeletesNoRow(): void
    {
        Exceptions::fake();
        $this->agent->respond('db.list', new AgentNotFound('No state.'));

        $this->assertFalse(app(SyncMysql::class)->run());

        $this->assertSame(3, Database::count());
        Exceptions::assertReported(AgentNotFound::class);
    }

    public function testZimamsWordsTakeNumbersOnly(): void
    {
        $this->assertStringContainsString('3 MiB', (new Words('zimam.ai.tools.drop_database.notes.size', size: 3 * 1024 * 1024))->text);
        $this->expectException(TypeError::class);
        new Words('zimam.ai.tools.drop_database.notes.size', size: 'a row\'s text');
    }

    public function testAnOverwriteSaysThatTheDataIsReplaced(): void
    {
        $request = $this->ask('restore_backup', ['run' => 1, 'part' => 'db-s_shop_main', 'database' => 's_shop_main', 'overwrite' => true]);

        $last = app(Approvals::class)->review($request)['changes'];
        $this->assertSame(__('zimam.ai.tools.restore_backup.changes.data_after'), end($last)->new->text);
    }
}
