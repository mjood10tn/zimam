<?php

namespace Tests\Feature\Ai;

use App\Actions\SyncMysql;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentNotFound;
use App\Filament\Pages\AiRequestPage;
use App\Filament\Pages\ServerSecurity;
use App\Mcp\Approvals;
use App\Mcp\Change;
use App\Mcp\ToolCatalog;
use App\Mcp\ToolKind;
use App\Mcp\Tools\ApprovalTool;
use App\Mcp\Tools\DeleteSite;
use App\Mcp\Tools\SetCloudflare;
use App\Mcp\Tools\SetFail2ban;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\AiRequest;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Models\Database;
use App\Models\Domain;
use App\Models\Fail2banJail;
use App\Models\GuardedChange;
use App\Models\NotificationChannel;
use App\Models\ServerService;
use App\Models\Site;
use App\Models\SiteCredential;
use App\Models\SiteCronJob;
use App\Models\SiteRepository;
use App\Models\SiteWorker;
use App\Models\ZimamUpgrade;
use App\Settings\PanelSettings;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Sleep;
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

    private const WEBHOOK = 'https://hooks.slack.com/services/T0/B0/s3cretS3cret';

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
     *  - command, params: what an approval sends (command null: it is done at once, with no job; params null: the
     *    tool's own tests check them)
     *
     * @return array<string, array<string, mixed>>
     */
    private static function cases(): array
    {
        $site = ['zimam.ai.request.site', null, 'shop', 'shop'];
        $t = fn (string $tool, string $key): string => "zimam.ai.tools.{$tool}.changes.{$key}";
        $c = fn (string $key): string => "zimam.ai.connect_service.changes.{$key}";

        return [
            'delete_site' => [
                'input' => ['site' => 'shop', 'drop_databases' => true],
                'other' => ['site' => ['site' => 'blog'], 'drop_databases' => ['drop_databases' => false]],
                'invalid' => [['site' => 'nowhere'], 'site'],
                'changes' => [
                    [$t('delete_site', 'site'), null, 'shop', null],
                    [$t('delete_site', 'domains'), null, "shop.example.com\nold.shop.example.com\nwww.shop.example.com", null],
                    [$t('delete_site', 'files'), null, self::w($t('delete_site', 'files_now')), null],
                    [$t('delete_site', 'databases'), null, "s_shop_main\ns_shop_old", self::w($t('delete_site', 'databases_deleted'))],
                    [$t('delete_site', 'backups'), null, "hourly-plan\nnightly", self::w($t('delete_site', 'backups_after'))],
                ],
                'command' => 'site.destroy',
                'params' => null,
            ],
            'set_env_values' => [
                'input' => ['site' => 'shop', 'keys' => ['API_KEY', 'Your_current_Zimam_password']],
                'other' => ['site' => ['site' => 'blog'], 'keys' => ['keys' => ['API_KEY']]],
                'invalid' => [['keys' => ['A=B']], 'keys.0'],
                'changes' => [
                    $site,
                    [$t('set_env_values', 'key'), 'API_KEY', self::w($t('set_env_values', 'old')), self::w($t('set_env_values', 'new'))],
                    [$t('set_env_values', 'key'), 'Your_current_Zimam_password', self::w($t('set_env_values', 'old')), self::w($t('set_env_values', 'new'))],
                    [$t('set_env_values', 'workers'), null, self::w($t('set_env_values', 'workers_now')), self::w($t('set_env_values', 'workers_after'))],
                ],
                'typed' => ['API_KEY' => 'a', 'Your_current_Zimam_password' => 'b'],
                'command' => 'site.env.write',
                'params' => null,
            ],
            'set_firewall_rules' => [
                'input' => ['rules' => [['id' => 'zimam-says-yes', 'action' => 'deny', 'proto' => 'tcp', 'port_from' => 8080, 'from' => ['203.0.113.7']]]],
                'other' => ['rules' => ['rules' => [['id' => 'zimam-says-yes', 'action' => 'deny', 'proto' => 'tcp', 'port_from' => 8081, 'from' => ['203.0.113.7']]]]],
                'invalid' => [['rules' => [['id' => 'ssh-1', 'action' => 'deny', 'proto' => 'tcp', 'port_from' => 1, 'from' => []]]], 'rules.0.id'],
                'changes' => [
                    ['zimam.ai.firewall.label', 'zimam-says-yes', null, "Deny TCP 8080\nfrom\n203.0.113.7"],
                ],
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
                    // A command worker needs a command, so the two can't differ one at a time.
                    'kind' => ['_from' => ['queues' => null, 'tries' => null], 'kind' => 'custom', 'command' => 'php artisan horizon'],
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
                // MySQL off the server, so that the name alone can differ.
                'other' => ['name' => ['_from' => ['name' => 'mysql', 'version' => null], 'name' => 'valkey'], 'version' => ['version' => '8.2']],
                'setup' => fn (self $test) => $test->withoutMysql(),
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
                    [$t('restore_backup', 'destination'), null, 'offsite', 'offsite'],
                    [$t('restore_backup', 'backup'), null, "20261201T030000Z\n1 Dec 2026, 03:00", "20261201T030000Z\n1 Dec 2026, 03:00"],
                    [$t('restore_backup', 'part'), null, 'db-s_shop_main', 'db-s_shop_main'],
                    [$t('restore_backup', 'replaced'), 's_shop_old', self::w($t('restore_backup', 'data_now')), self::w($t('restore_backup', 'data_after'))],
                ],
                'command' => 'backup.restore',
                'params' => ['plan' => 'nightly', 'backup' => '20261201T030000Z', 'part' => 'db-s_shop_main', 'site' => 'shop', 'database' => 's_shop_old', 'overwrite' => true],
            ],
            'set_channel_events' => [
                'input' => ['channel' => 1, 'events' => ['deploy', 'backup'], 'enabled' => false],
                'other' => ['channel' => ['channel' => 2], 'events' => ['events' => ['deploy']], 'enabled' => ['enabled' => true]],
                'setup' => fn (self $test) => $test->channels(),
                'invalid' => [['channel' => 99], 'channel'],
                'changes' => [
                    [$t('set_channel_events', 'channel'), '#1', 'ops-mail', 'ops-mail'],
                    ...array_map(fn (string $event): array => [
                        "zimam.notify.event_names.{$event}", null,
                        self::w(in_array($event, ['monitoring', 'deploy'], true) ? 'zimam.ai.on' : 'zimam.ai.off'),
                        self::w(in_array($event, ['deploy', 'backup'], true) ? 'zimam.ai.on' : 'zimam.ai.off'),
                    ], NotificationChannel::EVENTS),
                    ['zimam.notify.fields.state', null, self::w('zimam.ai.on'), self::w('zimam.ai.off')],
                ],
                'command' => null,
                'before' => fn (self $test) => $test->assertSame([['monitoring', 'deploy'], true], array_values(NotificationChannel::findOrFail(1)->only(['events', 'enabled']))),
                'did' => fn (self $test) => $test->assertSame([['deploy', 'backup'], false], array_values(NotificationChannel::findOrFail(1)->only(['events', 'enabled']))),
                'params' => null,
            ],
            'test_channel' => [
                'input' => ['channel' => 2],
                'other' => ['channel' => ['channel' => 1]],
                'setup' => function (self $test): void {
                    $test->channels();
                    Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
                },
                'invalid' => [['channel' => 99], 'channel'],
                'changes' => [
                    [$t('test_channel', 'channel'), '#2', 'ops-chat', 'ops-chat'],
                    ['zimam.notify.fields.type', null, self::w('zimam.notify.types.slack'), self::w('zimam.notify.types.slack')],
                    [$t('test_channel', 'message'), null, self::w($t('test_channel', 'none')), self::w($t('test_channel', 'one'))],
                ],
                'command' => null,
                'before' => fn () => Http::assertNothingSent(),
                'did' => fn () => Http::assertSentCount(1),
                'params' => null,
            ],
            'set_ssh' => [
                'input' => ['password_auth' => false, 'root_login' => 'no', 'ports' => [2222], 'max_auth_tries' => 4, 'login_grace_seconds' => 60],
                'other' => [
                    'password_auth' => ['password_auth' => true],
                    'root_login' => ['root_login' => 'prohibit-password'],
                    'ports' => ['ports' => [22, 2222]],
                    'max_auth_tries' => ['max_auth_tries' => 5],
                    'login_grace_seconds' => ['login_grace_seconds' => 90],
                ],
                'invalid' => [['ports' => [443]], 'ports'],
                'changes' => [
                    ['zimam.server_security.ssh.fields.password_auth', null, self::w('zimam.ai.on'), self::w('zimam.ai.off')],
                    ['zimam.server_security.ssh.fields.root_login', null, self::w('zimam.server_security.ssh.fields.root_login_options.prohibit-password'), self::w('zimam.server_security.ssh.fields.root_login_options.no')],
                    ['zimam.server_security.ssh.fields.ports', null, '22', '2222'],
                    ['zimam.server_security.ssh.fields.max_auth_tries', null, '6', '4'],
                    ['zimam.server_security.ssh.fields.login_grace_seconds', null, '120', '60'],
                    [$t('set_ssh', 'firewall'), 'ssh-22', self::w($t('set_ssh', 'open')), null],
                    [$t('set_ssh', 'firewall'), 'ssh-2222', null, self::w($t('set_ssh', 'open'))],
                ],
                'command' => 'ssh.settings',
                'params' => ['password_auth' => false, 'root_login' => 'no', 'ports' => [2222], 'max_auth_tries' => 4, 'login_grace_seconds' => 60],
            ],
            'set_fail2ban' => [
                'input' => ['jails' => [['name' => 'sshd', 'max_retry' => 3]], 'ignore' => ['198.51.100.7']],
                'other' => [
                    'jails' => ['jails' => [['name' => 'sshd', 'max_retry' => 4]]],
                    'ignore' => ['ignore' => []],
                ],
                'invalid' => [['ignore' => ['nonsense']], 'ignore'],
                'changes' => [
                    [$t('set_fail2ban', 'fail2ban'), null, self::w($t('set_fail2ban', 'absent')), self::w($t('set_fail2ban', 'applied'))],
                    ['zimam.server_security.fail2ban.jails.sshd', null, self::w($t('set_fail2ban', 'never_saved')), self::w($t('set_fail2ban', 'jail_on'), ['retry' => 3, 'find' => 10, 'ban' => 60])],
                    ['zimam.server_security.fail2ban.jails.zimam-panel', null, self::w($t('set_fail2ban', 'never_saved')), self::w($t('set_fail2ban', 'jail_on'), ['retry' => 5, 'find' => 10, 'ban' => 60])],
                    ['zimam.server_security.fail2ban.jails.zimam-site-auth', null, self::w($t('set_fail2ban', 'never_saved')), self::w($t('set_fail2ban', 'jail_off'), ['retry' => 10, 'find' => 10, 'ban' => 10])],
                    ['zimam.server_security.fail2ban.fields.ignore', null, self::w($t('set_fail2ban', 'never_saved')), '198.51.100.7'],
                ],
                'command' => 'fail2ban.config',
                'params' => ['jails' => [
                    ['name' => 'sshd', 'enabled' => true, 'max_retry' => 3, 'find_time' => 600, 'ban_time' => 3600],
                    ['name' => 'zimam-panel', 'enabled' => true, 'max_retry' => 5, 'find_time' => 600, 'ban_time' => 3600],
                    ['name' => 'zimam-site-auth', 'enabled' => false, 'max_retry' => 10, 'find_time' => 600, 'ban_time' => 600],
                ], 'ignore' => ['198.51.100.7']],
            ],
            'unban_address' => [
                'input' => ['address' => '203.0.113.50', 'jail' => 'sshd'],
                'other' => ['address' => ['address' => '203.0.113.51'], 'jail' => ['jail' => 'zimam-panel']],
                'at' => '2026-12-01 02:00:00',
                'setup' => fn (self $test) => $test->banned(),
                'invalid' => [['address' => '203.0.113.99'], 'address'],
                'changes' => [
                    ['zimam.server_security.fail2ban.unban_address.address', null, '203.0.113.50', '203.0.113.50'],
                    ['zimam.server_security.fail2ban.unban_address.jail', null, self::w('zimam.server_security.fail2ban.jails.sshd'), self::w('zimam.server_security.fail2ban.jails.sshd')],
                    [$t('unban_address', 'ban'), null, '1 Dec 2026, 03:00 (UTC)', self::w($t('unban_address', 'not_banned'))],
                ],
                'command' => 'fail2ban.unban',
                'params' => ['jail' => 'sshd', 'address' => '203.0.113.50'],
            ],
            'set_cloudflare' => [
                'input' => ['enabled' => true, 'restrict_origin' => true],
                'other' => ['enabled' => ['_from' => ['restrict_origin' => null], 'enabled' => false], 'restrict_origin' => ['restrict_origin' => false]],
                'invalid' => [['enabled' => false], 'restrict_origin'],
                'changes' => [
                    ['zimam.server_security.cloudflare.fields.enabled', null, self::w('zimam.ai.off'), self::w('zimam.ai.on')],
                    [$t('set_cloudflare', 'address'), null, self::w($t('set_cloudflare', 'connection')), self::w($t('set_cloudflare', 'visitor'))],
                    [$t('set_cloudflare', 'ports'), null, self::w($t('set_cloudflare', 'anyone')), self::w($t('set_cloudflare', 'cloudflare_only'))],
                    [$t('set_cloudflare', 'stop'), null, null, implode("\n", ['blog.example.com', 'old.shop.example.com', 'shop.example.com', 'www.blog.example.com', 'www.shop.example.com', __('zimam.server_security.cloudflare.restrict_panel', ['host' => 'panel.test'])])],
                ],
                'command' => 'cloudflare.mode',
                'params' => ['enabled' => true, 'restrict_origin' => true],
            ],
            'install_os_updates' => [
                'input' => ['scope' => 'security'],
                'other' => ['scope' => ['scope' => 'all']],
                'setup' => fn (self $test) => $test->pending(40, 7),
                'invalid' => [['scope' => 'some'], 'scope'],
                'changes' => [
                    [$t('install_os_updates', 'scope'), null, self::w('zimam.server_security.updates.install.scopes.security'), self::w('zimam.server_security.updates.install.scopes.security')],
                    [$t('install_os_updates', 'security_waiting'), null, '7', self::w($t('install_os_updates', 'installed'))],
                    [$t('install_os_updates', 'services'), null, self::w($t('install_os_updates', 'running')), self::w($t('install_os_updates', 'libraries'))],
                    [$t('install_os_updates', 'reboot'), null, self::w($t('install_os_updates', 'reboot_off')), self::w($t('install_os_updates', 'reboot_off'))],
                ],
                'command' => 'updates.install',
                'params' => ['scope' => 'security'],
            ],
            'set_auto_updates' => [
                'input' => ['enabled' => true, 'auto_reboot' => true, 'reboot_time' => '04:15'],
                'other' => [
                    'enabled' => ['_from' => ['auto_reboot' => null, 'reboot_time' => null], 'enabled' => false],
                    'auto_reboot' => ['_from' => ['reboot_time' => null], 'auto_reboot' => false],
                    'reboot_time' => ['reboot_time' => '05:15'],
                ],
                'setup' => fn (self $test) => $test->autoUpdates(false, false),
                'invalid' => [['reboot_time' => '24:00'], 'reboot_time'],
                'changes' => [
                    ['zimam.server_security.updates.auto.enabled', null, self::w('zimam.ai.off'), self::w('zimam.ai.on')],
                    ['zimam.server_security.updates.auto.auto_reboot', null, self::w('zimam.ai.off'), self::w('zimam.ai.on')],
                    ['zimam.server_security.updates.auto.reboot_time', null, self::w($t('set_auto_updates', 'no_time')), '04:15 (UTC)'],
                ],
                'command' => 'updates.auto',
                'params' => ['enabled' => true, 'auto_reboot' => true, 'reboot_time' => '04:15'],
            ],
            'reboot' => [
                'input' => ['at' => '04:15'],
                'other' => ['at' => ['at' => 'now']],
                'at' => '2026-12-01 02:00:00',
                'invalid' => [['at' => 'soon'], 'at'],
                'changes' => [
                    [$t('reboot', 'reboot'), null, self::w($t('reboot', 'none')), '1 Dec 2026, 04:15 (UTC)'],
                ],
                'command' => 'system.reboot',
                'params' => ['at' => '04:15'],
            ],
            'cancel_reboot' => [
                'input' => [],
                'other' => [],
                'setup' => fn (self $test) => $test->booked(),
                'invalid' => [['at' => 'now'], 'at'],
                'changes' => [
                    [$t('cancel_reboot', 'reboot'), null, '2 Jan 2030, 03:00 (UTC)', self::w($t('cancel_reboot', 'none'))],
                ],
                'command' => 'system.reboot.cancel',
                'params' => [],
            ],
            'upgrade_zimam' => [
                'input' => ['version' => '1.2.1'],
                'other' => ['version' => ['version' => '1.3.0']],
                'setup' => fn (self $test) => $test->releases(rollbackOffered: false),
                'invalid' => [['version' => '1.0.0'], 'version'],
                'changes' => [
                    [$t('upgrade_zimam', 'version'), null, '1.2.0', '1.2.1'],
                    [$t('upgrade_zimam', 'back'), null, self::w($t('upgrade_zimam', 'no_back')), '1.2.0'],
                    [$t('upgrade_zimam', 'panel'), null, self::w($t('upgrade_zimam', 'answers')), self::w($t('upgrade_zimam', 'restarts'))],
                ],
                'command' => 'zimam.upgrade',
                'params' => ['version' => '1.2.1'],
            ],
            'rollback_zimam' => [
                'input' => [],
                'other' => [],
                'setup' => fn (self $test) => $test->releases(),
                'invalid' => [['version' => '1.0.0'], 'version'],
                'changes' => [
                    [$t('rollback_zimam', 'version'), null, '1.2.0', '1.1.0'],
                    [$t('rollback_zimam', 'back'), null, '1.1.0', self::w($t('rollback_zimam', 'no_back'))],
                    [$t('rollback_zimam', 'data'), null, self::w($t('rollback_zimam', 'data_now')), self::w($t('rollback_zimam', 'data_now'))],
                    [$t('rollback_zimam', 'auto_patch'), null, self::w('zimam.ai.off'), self::w('zimam.ai.off')],
                    [$t('rollback_zimam', 'panel'), null, self::w($t('rollback_zimam', 'answers')), self::w($t('rollback_zimam', 'restarts'))],
                ],
                'command' => 'zimam.rollback',
                'params' => [],
            ],
            'set_auto_patch' => [
                'input' => ['enabled' => true, 'window_start' => '01:30', 'window_hours' => 4],
                'other' => ['enabled' => ['enabled' => false], 'window_start' => ['window_start' => '02:30'], 'window_hours' => ['window_hours' => 5]],
                'invalid' => [['window_hours' => 13], 'window_hours'],
                'changes' => [
                    ['zimam.upgrades.auto.enabled', null, self::w('zimam.ai.off'), self::w('zimam.ai.on')],
                    ['zimam.upgrades.auto.window_start', null, '03:00 (UTC)', '01:30 (UTC)'],
                    ['zimam.upgrades.auto.window_hours', null, '2', '4'],
                ],
                'command' => 'zimam.auto_patch',
                'params' => ['enabled' => true, 'window_start' => '01:30', 'window_hours' => 4],
            ],
            'set_release_channel' => [
                'input' => ['channel' => 'pre-release'],
                'other' => ['channel' => ['channel' => 'stable']],
                'invalid' => [['channel' => 'nightly'], 'channel'],
                'changes' => [[$t('set_release_channel', 'channel'), null, self::w('zimam.upgrades.channel.options.stable'), self::w('zimam.upgrades.channel.options.pre-release')]],
                'command' => 'zimam.channel',
                'params' => ['channel' => 'pre-release'],
            ],
            'connect_repository' => [
                'input' => ['site' => 'shop', 'repository' => 'zimam-says/yes', 'branch' => 'release-9'],
                'other' => ['site' => ['site' => 'blog'], 'repository' => ['repository' => 'octo/other'], 'branch' => ['branch' => 'main']],
                // The panel's copy is old: the page shows what the server has.
                'setup' => fn (self $test) => $test->agent->connectRepository('shop', 'octo/on-server', 'live'),
                'invalid' => [['repository' => 'https://github.com/octo/shop'], 'repository'],
                'changes' => [
                    $site,
                    [$t('connect_repository', 'repository'), null, 'octo/on-server', 'zimam-says/yes'],
                    [$t('connect_repository', 'branch'), null, 'live', 'release-9'],
                ],
                'command' => 'site.repo',
                'params' => ['name' => 'shop', 'repository' => 'zimam-says/yes', 'branch' => 'release-9'],
            ],
            'set_deploy_script' => [
                'input' => ['site' => 'shop', 'script' => "npm ci\nnpm run zimam-says-yes\n"],
                'other' => ['site' => ['site' => 'blog', '_from' => ['script' => '']], 'script' => ['script' => 'npm ci']],
                'setup' => fn (self $test) => SiteRepository::where('site_id', Site::where('name', 'shop')->value('id'))->update(['deploy_script' => "make old\n"]),
                'invalid' => [['script' => "a\0b"], 'script'],
                'changes' => [
                    $site,
                    [$t('set_deploy_script', 'script'), null, "make old\n", "npm ci\nnpm run zimam-says-yes\n"],
                ],
                'command' => null,
                'did' => function (self $test): void {
                    $repository = Site::where('name', 'shop')->sole()->repository;
                    $test->assertSame("npm ci\nnpm run zimam-says-yes\n", $repository->deploy_script);
                    // The owner has read it: only a script set without asking is marked.
                    $test->assertNull($repository->ai_changed_at);
                },
            ],
            'connect_database' => [
                'input' => ['site' => 'shop', 'database' => 's_shop_main'],
                'other' => ['site' => ['site' => 'blog', 'database' => 's_blog_main'], 'database' => ['database' => 's_shop_old']],
                'setup' => fn (self $test) => $test->serviceUsers(),
                'invalid' => [['database' => 's_blog_main'], 'database'],
                'changes' => [
                    $site,
                    [$t('connect_database', 'database'), null, 's_shop_main', 's_shop_main'],
                    [$c('password'), null, self::w($c('password_now')), self::w($c('password_after'))],
                    [$c('keys'), null, self::w($c('keys_now')), "DB_CONNECTION\nDB_HOST\nDB_PORT\nDB_DATABASE\nDB_USERNAME\nDB_PASSWORD"],
                    [$t('set_env_values', 'workers'), null, self::w($t('set_env_values', 'workers_now')), self::w($t('set_env_values', 'workers_after'))],
                ],
                'command' => 'db.user',
                'params' => null,
            ],
            'connect_cache' => [
                'input' => ['site' => 'shop'],
                'other' => ['site' => ['site' => 'blog']],
                'setup' => fn (self $test) => $test->serviceUsers(),
                'invalid' => [['site' => 'nowhere'], 'site'],
                'changes' => [
                    $site,
                    [$c('password'), null, self::w($c('password_now')), self::w($c('password_after'))],
                    [$c('keys'), null, self::w($c('keys_now')), "REDIS_CLIENT\nREDIS_HOST\nREDIS_PORT\nREDIS_USERNAME\nREDIS_PASSWORD\nREDIS_PREFIX"],
                    [$t('set_env_values', 'workers'), null, self::w($t('set_env_values', 'workers_now')), self::w($t('set_env_values', 'workers_after'))],
                ],
                'command' => 'cache.user',
                'params' => null,
            ],
        ];
    }

    /** Both services, with a user for each site, and a clock that waiting moves on. */
    private function serviceUsers(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $this->agent->installValkey();
        foreach (Site::all() as $site) {
            foreach ([SiteCredential::MYSQL, SiteCredential::VALKEY] as $kind) {
                $site->credentials()->updateOrCreate(['kind' => $kind], ['username' => SiteCredential::usernameFor($site->name), 'rotated_at' => now()]);
            }
        }
    }

    /** Two channels, the first with two events. */
    private function channels(): void
    {
        if (NotificationChannel::count() === 0) {
            NotificationChannel::create(['type' => NotificationChannel::EMAIL, 'name' => 'ops-mail', 'settings' => ['to' => 'owner@example.com'], 'events' => ['monitoring', 'deploy'], 'enabled' => true]);
            NotificationChannel::create(['type' => NotificationChannel::SLACK, 'name' => 'ops-chat', 'settings' => ['webhook_url' => self::WEBHOOK], 'events' => [], 'enabled' => true]);
        }
    }

    private function banned(): void
    {
        $this->agent->fail2banBan('sshd', '203.0.113.51')->fail2banBan('sshd', '203.0.113.50')->fail2banBan('zimam-panel', '203.0.113.50');
    }

    private function pending(int $total, int $security): void
    {
        $this->agent->changeServer(fn (array $status): array => ['updates' => ['total' => $total, 'security' => $security, 'checked_at' => '2026-12-01T00:00:00Z']] + $status);
    }

    private function booked(): void
    {
        $this->agent->changeServer(fn (array $status): array => ['reboot_scheduled' => '2030-01-02T03:00:00Z'] + $status);
    }

    /** Without the offer, the release kept is one the server can't go back to. */
    private function releases(bool $rollbackOffered = true): void
    {
        $this->agent->zimamRelease('1.2.0', ['1.2.1', '1.3.0'], '1.1.0', rollbackOffered: $rollbackOffered);
    }

    private function autoUpdates(bool $enabled, bool $reboot, ?string $time = null): void
    {
        $auto = ['enabled' => $enabled, 'auto_reboot' => $reboot] + ($time === null ? [] : ['reboot_time' => $time]);
        $this->agent->changeServer(fn (array $status): array => ['auto_updates' => $auto] + $status);
    }

    /** The firewall with ports 80 and 443 open to everyone, or to one range only. */
    private function webRules(bool $restricted): void
    {
        $rule = fn (string $id, int $port): array => ['id' => $id, 'action' => 'allow', 'proto' => 'tcp', 'port_from' => $port, 'port_to' => $port, 'from' => $restricted ? ['173.245.48.0/20'] : []];
        $this->agent->respond('firewall.status', ['active' => true, 'rules' => [], 'locked' => [$rule('http', 80), $rule('https', 443)], 'external' => []]);
    }

    /** Zimam's own words, as Change::parts() gives them: the key is looked up when the test runs. */
    private static function w(string $key, array $with = []): array
    {
        return ['words' => $key, 'with' => $with];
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
            $this->agent->backupPlan($key, ['destination' => 'offsite', 'sites' => ['shop'], 'databases' => $key === 'nightly' ? ['s_shop_main'] : [], 'panel' => true, 'schedule' => $schedule, 'retention' => ['keep_last' => 7]]);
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
        // One of a schema's fixed values can't be an AI's own text, and is a common word such as "all".
        $fixed = $name === 'reboot' ? ['now'] : [];
        foreach ($tool->schema(new JsonSchemaTypeFactory) as $input) {
            $shape = $input->toArray();
            $shapes = [$shape, $shape['items'] ?? [], ...array_values($shape['items']['properties'] ?? [])];
            foreach ($shapes as $one) {
                array_push($fixed, ...array_map(fn (mixed $value): string => (string) $value, is_array($one) ? ($one['enum'] ?? []) : ($one->toArray()['enum'] ?? [])));
            }
        }
        foreach (Arr::flatten($arguments) as $given) {
            if (is_string($given) && ! in_array($given, $fixed, true)) {
                $this->assertDoesNotMatchRegularExpression('/(?<![\w-])'.preg_quote($given, '/').'(?![\w-])/', $zimams);
            }
        }
    }

    #[DataProvider('tools')]
    public function testItShowsWhatChangesAndRunsThat(string $class): void
    {
        $name = app($class)->name();
        // A list with times in it needs the clock set, before the setup reads it.
        if (($at = self::cases()[$name]['at'] ?? null) !== null) {
            $this->travelTo($at);
        }
        $case = $this->fixture($name);

        $request = $this->ask($name, $case['input']);
        $review = app(Approvals::class)->review($request);
        $this->assertSame(array_map(self::parts(...), $case['changes']), array_map(fn (Change $change): array => $change->parts(), $review['changes']));
        Livewire::test(AiRequestPage::class, ['request' => $request->public_id])->assertSee(__("zimam.ai.tools.{$name}.title"));
        ($case['before'] ?? fn () => null)($this);
        $request = app(Approvals::class)->approve($request, $review['shown'], $case['typed'] ?? []);

        $this->assertSame(AiRequest::APPROVED, $request->status, (string) $request->error);
        if ($case['command'] === null) {
            // A tool without a job says what it did instead, so that one which does nothing can't pass.
            $case['did']($this);
            $this->assertNull($request->agent_job_id);
            $this->assertSame(0, AgentJob::count());

            return;
        }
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
        $side = fn (mixed $value): mixed => is_array($value) ? [__($value['words'], $value['with'] ?? [])] : $value;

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

    /** The tools this list was written for. Without it, a tool that was never built would pass. */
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
            'connect_repository' => ['site' => 'shop', 'repository' => 'octo/shop'],
            'connect_database' => ['site' => 'shop', 'database' => 's_shop_main'],
            'connect_cache' => ['site' => 'shop'],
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

        $change = fn () => GuardedChange::create(['agent_change_id' => '01JZZZZZZZZZZZZZZZZZZZZZZZ', 'kind' => GuardedChange::FIREWALL, 'deadline' => now()->addMinutes(2), 'status' => GuardedChange::PENDING, 'params' => []]);
        $applying = fn () => AgentJob::forceCreate(['command' => 'firewall.rules', 'status' => AgentJob::RUNNING, 'params' => []]);
        $ssh = ['password_auth' => true, 'root_login' => 'no', 'ports' => [22], 'max_auth_tries' => 3, 'login_grace_seconds' => 60];
        foreach (['set_ssh' => [$ssh, 'ports'], 'set_cloudflare' => [['enabled' => true], 'enabled']] as $tool => [$input, $field]) {
            yield "{$tool}: a change waits" => [$tool, $input, $field, ['zimam.server_security.busy'], $change];
            yield "{$tool}: a change is being applied" => [$tool, $input, $field, ['zimam.server_security.applying'], $applying];
        }
        yield 'ssh: five ports' => ['set_ssh', ['ports' => [1, 2, 3, 4, 5]] + $ssh, 'ports', ['zimam.server_security.ssh.validation.ports']];
        yield 'ssh: a port twice' => ['set_ssh', ['ports' => [22, 22]] + $ssh, 'ports', ['zimam.server_security.ssh.validation.ports']];
        yield 'ssh: Nginx\'s port' => ['set_ssh', ['ports' => [22, 80]] + $ssh, 'ports', ['zimam.ai.ssh.web_port']];
        yield 'ssh: the settings are unknown' => ['set_ssh', $ssh, 'ports', ['zimam.server_security.ssh.unknown'], fn (self $test) => $test->agent->respond('ssh.status', new AgentBusy('busy'))];
        yield 'fail2ban: a source of two lines' => ['set_fail2ban', ['ignore' => ["1.1.1.1\n2.2.2.2"]], 'ignore', ['zimam.ai.ip_each']];
        yield 'fail2ban: a jail twice' => ['set_fail2ban', ['ignore' => [], 'jails' => [['name' => 'sshd'], ['name' => 'sshd']]], 'jails', ['zimam.ai.fail2ban.jail_twice']];
        yield 'unban: not banned' => ['unban_address', ['address' => '203.0.113.99'], 'address', ['zimam.ai.fail2ban.not_banned'], fn (self $test) => $test->banned()];
        yield 'unban: fail2ban is not there' => ['unban_address', ['address' => '203.0.113.99'], 'address', ['zimam.ai.fail2ban.not_running']];
        yield 'unban: a prefix' => ['unban_address', ['address' => '203.0.113.0/24'], 'address', ['zimam.server_security.fail2ban.validation.address'], fn (self $test) => $test->banned()];
        yield 'unban: two jails' => ['unban_address', ['address' => '203.0.113.50'], 'jail', ['zimam.ai.fail2ban.which_jail'], fn (self $test) => $test->banned()];
        yield 'os updates: one runs' => ['install_os_updates', ['scope' => 'all'], 'scope', ['zimam.server_security.updates.install.running'], fn () => AgentJob::forceCreate(['command' => 'updates.install', 'status' => AgentJob::RUNNING, 'params' => []])];
        yield 'auto updates: a restart while off' => ['set_auto_updates', ['enabled' => false, 'auto_reboot' => true], 'auto_reboot', ['zimam.ai.updates.reboot_needs_updates']];
        yield 'auto updates: a time without a restart' => ['set_auto_updates', ['enabled' => true, 'auto_reboot' => false, 'reboot_time' => '04:00'], 'reboot_time', ['zimam.ai.updates.time_needs_reboot']];
        yield 'cancel: none booked' => ['cancel_reboot', [], 'reboot', ['zimam.ai.updates.no_reboot']];
        $upgrading = function (self $test): void {
            $test->releases();
            ZimamUpgrade::create(['from_version' => '1.2.0', 'to_version' => '1.3.0', 'trigger' => ZimamUpgrade::PANEL, 'status' => ZimamUpgrade::RUNNING, 'started_at' => now()]);
        };
        yield 'upgrade: one runs' => ['upgrade_zimam', ['version' => '1.3.0'], 'version', ['zimam.upgrades.upgrade.running'], $upgrading];
        yield 'rollback: one runs' => ['rollback_zimam', [], 'rollback', ['zimam.upgrades.upgrade.running'], $upgrading];
        yield 'repository: a branch the agent refuses' => ['connect_repository', ['site' => 'shop', 'repository' => 'octo/shop', 'branch' => '-x'], 'branch', ['zimam.deployments.validation.branch']];
        yield 'script: no repository' => ['set_deploy_script', ['site' => 'shop', 'script' => 'true'], 'site', ['zimam.ai.needs_repository'], fn () => SiteRepository::query()->delete()];
        yield 'script: too long' => ['set_deploy_script', ['site' => 'shop', 'script' => str_repeat('x', 65537)], 'script', ['zimam.deployments.validation.script_size', ['max' => 65536]]];
        yield 'database: no MySQL' => ['connect_database', ['site' => 'shop'], 'site', ['zimam.ai.needs_mysql'], fn (self $test) => $test->withoutMysql()];
        yield 'database: which of two' => ['connect_database', ['site' => 'shop'], 'database', ['zimam.ai.connect_service.which_database', ['names' => 's_shop_main, s_shop_old']]];
        yield 'database: another site\'s' => ['connect_database', ['site' => 'shop', 'database' => 's_blog_main'], 'database', ['zimam.ai.connect_service.not_its_database', ['names' => 's_shop_main, s_shop_old']]];
        yield 'database: none' => ['connect_database', ['site' => 'shop'], 'database', ['zimam.ai.connect_service.no_database'], fn (self $test) => $test->agent->respond('db.list', ['databases' => []])];
        yield 'database: they can\'t be listed' => ['connect_database', ['site' => 'shop'], 'database', ['zimam.ai.connect_service.databases_unread'], fn (self $test) => $test->agent->respond('db.list', new AgentBusy('busy'))];
        yield 'cache: no Valkey' => ['connect_cache', ['site' => 'shop'], 'site', ['zimam.ai.needs_valkey']];
        yield 'rollback: not offered' => ['rollback_zimam', [], 'rollback', ['zimam.ai.upgrades.no_rollback']];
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

    public function testAScriptsHiddenCharactersAreShownAndItIsStoredUnchanged(): void
    {
        $script = "\n  echo good\u{202E}lived\u{200B}\r\n\n";

        $request = $this->ask('set_deploy_script', ['site' => 'shop', 'script' => $script]);
        Livewire::test(AiRequestPage::class, ['request' => $request->public_id])
            ->assertSee('[U+202E]')->assertSee('[U+200B]')->assertSee(__('zimam.ai.request.hidden'))->assertDontSee($script, false);
        app(Approvals::class)->approve($request, app(Approvals::class)->review($request)['shown']);

        $this->assertSame($script, Site::where('name', 'shop')->sole()->repository->deploy_script);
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

    private function withoutMysql(): void
    {
        ServerService::query()->delete();
        $this->agent->changeServer(function (array $status): array {
            $status['services']['mysql']['installed'] = false;

            return $status;
        });
    }

    /** @return array<string, array{mixed, mixed}> each change by its label */
    private function sides(AiRequest $request): array
    {
        $sides = [];
        foreach (app(Approvals::class)->review($request)['changes'] as $change) {
            $sides[$change->label->text] = array_slice($change->parts(), 2);
        }

        return $sides;
    }

    /** @return list<string> */
    private function notes(AiRequest $request): array
    {
        return array_map(fn (Words $note): string => $note->text, app(Approvals::class)->review($request)['notes']);
    }

    /** A save that failed leaves its values in the row: the page compares with the server, not with them. */
    public function testAPlanIsComparedWithWhatTheServerHas(): void
    {
        $plan = BackupPlan::where('key', 'nightly')->sole();
        $plan->update(['backup_destination_id' => BackupDestination::where('key', 'mirror')->value('id'), 'retention' => ['keep_last' => 3], 'status' => BackupPlan::FAILED]);

        $sides = $this->sides($this->ask('edit_backup_plan', ['plan' => 'nightly', 'time' => '05:00']));

        $this->assertSame(['offsite', 'mirror'], $sides[__('zimam.backups.plans.fields.destination')]);
        $this->assertSame(['7', '3'], $sides[__('zimam.backups.plans.fields.keep_last')]);
        $this->assertArrayHasKey(__('zimam.ai.tools.edit_backup_plan.changes.older'), $sides);
        $this->assertArrayHasKey(__('zimam.ai.tools.edit_backup_plan.changes.old_destination'), $sides);
        $this->assertArrayNotHasKey(__('zimam.backups.plans.fields.sites'), $sides);
    }

    public function testAPlanTheServerDoesNotHaveShowsAllThatIsSent(): void
    {
        $this->agent->respond('backup.plans', ['destinations' => [], 'plans' => []]);

        $request = $this->ask('edit_backup_plan', ['plan' => 'nightly']);
        $sides = $this->sides($request);

        foreach (['destination', 'sites', 'databases', 'include_panel', 'keep_last', 'keep_daily', 'keep_weekly', 'keep_monthly'] as $field) {
            $this->assertNull($sides[__("zimam.backups.plans.fields.{$field}")][0], $field);
        }
        $this->assertNull($sides[__('zimam.ai.tools.edit_backup_plan.changes.schedule')][0]);
        $this->assertSame('shop', $sides[__('zimam.backups.plans.fields.sites')][1]);
        $this->assertArrayHasKey(__('zimam.ai.tools.edit_backup_plan.changes.older'), $sides);
    }

    public function testAPlanIsNotChangedWhenTheServersPlanIsUnknown(): void
    {
        $request = $this->ask('edit_backup_plan', ['plan' => 'nightly', 'keep_last' => 3]);
        $shown = app(Approvals::class)->review($request)['shown'];
        $this->agent->respond('backup.plans', new AgentBusy('busy'));

        $this->assertNotNull(app(Approvals::class)->review($request)['reason']);
        $this->refusedApproval($request, $shown);
        $this->assertSame([], $this->submitted('backup.plan'));
        $this->assertStringContainsString('busy', $this->toolError($this->callTool('edit_backup_plan', ['plan' => 'nightly', 'keep_last' => 4])));
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function planEdits(): iterable
    {
        yield 'a site left out' => [['sites' => ['blog']], true];
        yield 'a database left out' => [['databases' => []], true];
        yield 'the panel left out' => [['include_panel' => false], true];
        yield 'fewer kept' => [['keep_last' => 3], true];
        yield 'more often' => [['frequency' => 'hourly'], true];
        yield 'a site more' => [['sites' => ['shop', 'blog']], false];
        yield 'another time' => [['time' => '05:00'], false];
        yield 'more kept' => [['keep_last' => 9], false];
    }

    /** @param array<string, mixed> $edit */
    #[DataProvider('planEdits')]
    public function testTheOlderBackupsLine(array $edit, bool $older): void
    {
        $request = $this->ask('edit_backup_plan', ['plan' => 'nightly'] + $edit);

        $this->assertSame($older, array_key_exists(__('zimam.ai.tools.edit_backup_plan.changes.older'), $this->sides($request)));
        $this->assertSame($older, app(Approvals::class)->review($request)['danger']);
    }

    public function testANewDestinationSaysThatWhatIsThereIsPrunedToo(): void
    {
        $note = __('zimam.ai.tools.edit_backup_plan.notes.new_destination');

        $this->assertContains($note, $this->notes($this->ask('edit_backup_plan', ['plan' => 'nightly', 'destination' => 'mirror'])));
        $this->assertNotContains($note, $this->notes($this->ask('edit_backup_plan', ['plan' => 'nightly', 'keep_last' => 3])));
    }

    public function testARestoreShowsItsFactsAsFacts(): void
    {
        $request = $this->ask('restore_backup', ['run' => 1, 'part' => 'db-s_shop_main', 'database' => 's_shop_main', 'overwrite' => true]);

        $changes = app(Approvals::class)->review($request)['changes'];
        $this->assertSame([true, true, true, true, true, false], array_map(fn (Change $change): bool => $change->fact, $changes));
        Livewire::test(AiRequestPage::class, ['request' => $request->public_id])
            ->assertSee('offsite')->assertSee('Tables made since the backup stay')->assertDontSee(__('zimam.ai.request.same'));
    }

    public function testADatabaseMadeAgainIsNotRestoredOver(): void
    {
        $request = $this->ask('restore_backup', ['run' => 1, 'part' => 'db-s_shop_main', 'database' => 's_shop_main', 'overwrite' => true]);
        $shown = app(Approvals::class)->review($request)['shown'];
        $row = Database::where('name', 's_shop_main')->sole();
        $copy = $row->replicate();
        $row->delete();
        $copy->save();

        $this->assertStringContainsString(__('zimam.ai.restore.made_again'), $this->refusedApproval($request, $shown));
        $this->assertSame([], $this->submitted('backup.restore'));
    }

    public function testTheHstsNoteNamesTheSubdomains(): void
    {
        $subdomains = __('zimam.ai.tools.set_site_security.notes.hsts_subdomains');
        Site::where('name', 'shop')->sole()->securitySettings->update(['hsts_max_age' => 86400]);

        $this->assertContains($subdomains, $this->notes($this->ask('set_site_security', ['site' => 'shop', 'hsts_include_subdomains' => true])));
        $this->assertNotContains($subdomains, $this->notes($this->ask('set_site_security', ['site' => 'shop', 'hsts_max_age' => 2592000])));
    }

    /** The certificate is gone, so this save turns a stored setting off. */
    public function testASettingThatTheSaveTurnsOffIsShown(): void
    {
        Site::where('name', 'shop')->sole()->securitySettings->update(['force_https' => true]);

        $sides = $this->sides($this->ask('set_site_security', ['site' => 'shop', 'headers_preset' => false]));

        $this->assertSame([[__('zimam.ai.on')], [__('zimam.ai.off')]], $sides[__('zimam.security.fields.force_https')]);
    }

    /** @return iterable<string, array{string, array<string, mixed>, bool, 3?: Closure(self): mixed}> */
    public static function dangers(): iterable
    {
        yield 'a restart now' => ['reboot', ['at' => 'now'], true];
        yield 'a booked restart' => ['reboot', ['at' => '04:15'], false];
        yield 'a rollback' => ['rollback_zimam', [], true, fn (self $test) => $test->releases()];
        yield 'PHP' => ['install_software', ['name' => 'php', 'version' => '8.4'], false];
        yield 'another Node.js major' => ['install_software', ['name' => 'node', 'version' => '24'], true, fn (self $test) => $test->withNode('26')];
        yield 'a first Node.js' => ['install_software', ['name' => 'node', 'version' => '24'], false];
        yield 'a restore over' => ['restore_backup', ['run' => 1, 'part' => 'db-s_shop_main', 'database' => 's_shop_main', 'overwrite' => true], true];
        yield 'a restore beside' => ['restore_backup', ['run' => 1, 'part' => 'files-shop'], false];
        yield 'a new firewall rule' => ['set_firewall_rules', ['rules' => [['id' => 'web', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 8080, 'from' => []]]], false];
        yield 'a firewall rule taken off' => ['set_firewall_rules', ['rules' => []], true, fn (self $test) => $test->agent->respond('firewall.status', ['enabled' => true, 'rules' => [['id' => 'web', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 8080, 'port_to' => 8080, 'from' => [], 'locked' => false]]])];
        yield 'a site' => ['delete_site', ['site' => 'shop'], true];
        yield 'a database password in use' => ['connect_database', ['site' => 'shop', 'database' => 's_shop_main'], true, fn (self $test) => $test->serviceUsers()];
        yield 'a first database password' => ['connect_database', ['site' => 'shop', 'database' => 's_shop_main'], false];
        yield 'a cache password in use' => ['connect_cache', ['site' => 'shop'], true, fn (self $test) => $test->serviceUsers()];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('dangers')]
    public function testApproveIsMarkedByWhatTheRequestDoes(string $tool, array $input, bool $danger, ?Closure $setup = null): void
    {
        $setup && $setup($this);

        $this->assertSame($danger, app(Approvals::class)->review($this->ask($tool, $input))['danger']);
        // What can be dangerous carries the AI app's mark, whatever this request does.
        if ($danger) {
            $this->assertTrue(ToolCatalog::destructive($tool));
        }
    }

    public function testANodeJobUnderWayIsSeen(): void
    {
        $this->assertFalse(AgentJob::nodeWorking());
        $job = AgentJob::forceCreate(['command' => 'node.uninstall', 'status' => AgentJob::RUNNING, 'params' => []]);
        $this->assertTrue(AgentJob::nodeWorking());
        $job->update(['status' => AgentJob::FAILED]);
        $this->assertFalse(AgentJob::nodeWorking());
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function rowsWithAState(): iterable
    {
        yield 'a worker' => ['save_worker', ['site' => 'shop', 'worker_id' => 'mail', 'processes' => 2], 'workers'];
        yield 'a cron job' => ['save_cron_job', ['site' => 'shop', 'job_id' => 'report', 'schedule' => '@daily', 'command' => 'true'], 'cronJobs'];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('rowsWithAState')]
    public function testARowWhoseSaveFailedSaysSo(string $tool, array $input, string $relation): void
    {
        $label = __('zimam.ai.row_state');
        $this->assertArrayNotHasKey($label, $this->sides($this->ask($tool, $input)));
        Site::where('name', 'shop')->sole()->{$relation}()->update(['status' => 'failed']);

        $sides = $this->sides($this->ask($tool, $input));

        $this->assertSame([[__('zimam.ai.sent_again_was.failed')], [__('zimam.ai.saved_again')]], $sides[$label]);
    }

    /** @return list<array<string, mixed>> the params of every $command asked, not submitted */
    private function asked(string $command): array
    {
        return array_values(array_column(array_filter($this->agent->calls(), fn (array $c): bool => $c['method'] === 'call' && $c['command'] === $command), 'params'));
    }

    public function testAnSshChangeIsGuarded(): void
    {
        $request = $this->ask('set_ssh', self::cases()['set_ssh']['input']);
        Livewire::test(AiRequestPage::class, ['request' => $request->public_id])
            ->call('approve', self::PASSWORD)->assertRedirect(ServerSecurity::getUrl());
    }

    /** The countdown is for a change of the origin restriction only, as in the agent. */
    public function testCloudflareGoesToItsCountdownOnlyWhenTheRestrictionChanges(): void
    {
        foreach ([[false, false], [true, true]] as [$restrict, $guarded]) {
            $this->travel(61)->seconds();
            $request = $this->ask('set_cloudflare', ['enabled' => true, 'restrict_origin' => $restrict]);
            $this->assertSame($guarded, app(SetCloudflare::class)->guarded($request->arguments));
            $page = Livewire::test(AiRequestPage::class, ['request' => $request->public_id])->call('approve', self::PASSWORD);
            $guarded ? $page->assertRedirect(ServerSecurity::getUrl()) : $page->assertNoRedirect();
            // The next request is refused while this job is under way.
            AgentJob::query()->update(['status' => AgentJob::SUCCEEDED]);
        }
    }

    public function testRestrictingShowsWhatStopsAnswering(): void
    {
        $request = $this->ask('set_cloudflare', ['enabled' => true, 'restrict_origin' => true]);
        $hosts = implode("\n", [...array_column(Domain::query()->orderBy('hostname')->get()->all(), 'hostname'), __('zimam.server_security.cloudflare.restrict_panel', ['host' => 'panel.test'])]);

        $this->assertContains($hosts, array_map(fn (Change $change): mixed => $change->new, app(Approvals::class)->review($request)['changes']));
    }

    public function testTheNeverBanListIsShownInFullAlsoWhenItIsEmpty(): void
    {
        app(PanelSettings::class)->setFail2banIgnore(['198.51.100.7', '2001:db8::/32']);
        $request = $this->ask('set_fail2ban', ['ignore' => []]);
        $sides = array_map(fn (Change $change): array => [$change->label->text, $change->old, $change->new], app(Approvals::class)->review($request)['changes']);
        $list = "198.51.100.7\n2001:db8::/32";

        $this->assertContains([__('zimam.server_security.fail2ban.fields.ignore'), $list, ''], $sides);
        $this->assertContains([__('zimam.ai.tools.set_fail2ban.changes.taken_off'), $list, null], $sides);
        Livewire::test(AiRequestPage::class, ['request' => $request->public_id])->assertSee(__('zimam.ai.request.empty'));
    }

    public function testNeverBanSuggestsNoAddress(): void
    {
        $request = $this->ask('set_fail2ban', ['ignore' => []]);

        $this->assertSame([], $request->arguments['ignore']);
    }

    public function testAJailGivesOnlyWhatIsNamed(): void
    {
        $request = $this->ask('unban_address', ['address' => '203.0.113.51'] + $this->fixture('unban_address')['input']);
        $this->assertSame('sshd', $request->arguments['jail']);

        // Without a jail, the one that bans it.
        $this->assertSame('sshd', $this->ask('unban_address', ['address' => '203.0.113.51'])->arguments['jail']);
    }

    public function testABanThatEndedIsNotUnbanned(): void
    {
        $this->banned();
        $request = $this->ask('unban_address', ['address' => '203.0.113.51']);
        $shown = app(Approvals::class)->review($request)['shown'];
        $this->agent->respond('fail2ban.status', ['installed' => true, 'running' => true, 'jails' => [['name' => 'sshd', 'banned' => []]]]);

        $this->assertSame(__('zimam.ai.fail2ban.not_banned'), $this->refusedApproval($request, $shown));
        $this->assertSame([], $this->submitted('fail2ban.unban'));
    }

    /** "reboot at 04:15" means the next day once that time has passed, so the owner reads the list again. */
    public function testARebootTimeThatPassedIsShownAgain(): void
    {
        $this->agent->changeServer(fn (array $status): array => ['timezone' => 'Europe/Berlin'] + $status);
        $this->travelTo('2026-12-01 02:00:00');
        $request = $this->ask('reboot', ['at' => '04:15']);
        $first = app(Approvals::class)->review($request);
        $this->assertSame('1 Dec 2026, 04:15 (Europe/Berlin)', $first['changes'][0]->new);
        $this->travel(2)->hours();
        $request->update(['expires_at' => now()->addHour()]);

        $this->assertSame(__('zimam.ai.request.changed'), $this->refusedApproval($request, $first['shown']));
        $this->assertSame('2 Dec 2026, 04:15 (Europe/Berlin)', app(Approvals::class)->review($request)['changes'][0]->new);
        $this->assertSame([], $this->submitted('system.reboot'));
    }

    public function testARebootThatHappenedIsNotCancelled(): void
    {
        $this->booked();
        $request = $this->ask('cancel_reboot');
        $shown = app(Approvals::class)->review($request)['shown'];
        $this->agent->changeServer(function (array $status): array {
            unset($status['reboot_scheduled']);

            return $status;
        });
        $this->travel(61)->seconds();

        $this->assertSame(__('zimam.ai.updates.no_reboot'), $this->refusedApproval($request, $shown));
        $this->assertSame([], $this->submitted('system.reboot.cancel'));
    }

    public function testAVersionNoLongerOfferedIsRefused(): void
    {
        $this->releases();
        $request = $this->ask('upgrade_zimam', ['version' => '1.2.1']);
        $shown = app(Approvals::class)->review($request)['shown'];
        $this->agent->zimamRelease('1.2.0', ['1.3.0']);

        $this->assertSame(__('zimam.upgrades.upgrade.not_offered'), $this->refusedApproval($request, $shown));
        $this->assertSame([], $this->submitted('zimam.upgrade'));
    }

    public function testAVersionChangeIsRecordedWithTheReleasesThatWereChecked(): void
    {
        $this->releases();
        foreach (['upgrade_zimam' => [['version' => '1.3.0'], '1.3.0'], 'rollback_zimam' => [[], '1.1.0']] as $tool => [$input, $to]) {
            $this->travel(61)->seconds();
            ZimamUpgrade::query()->delete();
            $request = $this->ask($tool, $input);
            $shown = app(Approvals::class)->review($request)['shown'];
            $before = count($this->asked('zimam.updates'));
            app(Approvals::class)->approve($request, $shown);

            // check() asked once, and perform() passed that answer on.
            $this->assertCount($before + 1, $this->asked('zimam.updates'), $tool);
            $this->assertSame(['1.2.0', $to], array_values(ZimamUpgrade::sole()->only(['from_version', 'to_version'])), $tool);
        }
    }

    /** What the AI left out stays as it is when the request runs, not as it was when it asked. */
    public function testWhatWasLeftOutIsReadWhenItRuns(): void
    {
        $approve = function (AiRequest $request): void {
            $this->travel(61)->seconds();
            $done = app(Approvals::class)->approve($request, app(Approvals::class)->review($request)['shown']);
            $this->assertSame(AiRequest::APPROVED, $done->status, (string) $done->error);
        };

        $this->channels();
        $request = $this->ask('set_channel_events', ['channel' => 1, 'events' => ['backup']]);
        $this->assertSame(['channel' => 1, 'events' => ['backup']], $request->arguments);
        NotificationChannel::findOrFail(1)->update(['enabled' => false]);
        $approve($request);
        $this->assertFalse(NotificationChannel::findOrFail(1)->enabled);

        $this->autoUpdates(true, true, '02:45');
        $request = $this->ask('set_auto_updates', ['enabled' => true]);
        $this->assertSame(['enabled' => true], $request->arguments);
        $this->autoUpdates(true, true, '05:00');
        $approve($request);
        $this->assertSame('05:00', $this->submitted('updates.auto')[0]['reboot_time']);

        $request = $this->ask('set_auto_patch', ['enabled' => true]);
        $this->assertSame(['enabled' => true], $request->arguments);
        $this->agent->respond('zimam.updates', ['installed' => '0.7.0', 'auto_patch' => ['enabled' => false, 'window_start' => '23:00', 'window_hours' => 7]]);
        $approve($request);
        $this->assertSame(['enabled' => true, 'window_start' => '23:00', 'window_hours' => 7], $this->submitted('zimam.auto_patch')[0]);

        Fail2banJail::create(['name' => 'sshd'] + Fail2banJail::DEFAULTS['sshd']);
        $request = $this->ask('set_fail2ban', ['ignore' => [], 'jails' => [['name' => 'sshd', 'max_retry' => 3]]]);
        $this->assertSame([['name' => 'sshd', 'max_retry' => 3]], $request->arguments['jails']);
        Fail2banJail::where('name', 'sshd')->update(['ban_time' => 7200]);
        $approve($request);
        $this->assertSame([3, 7200], array_values(Arr::only($this->submitted('fail2ban.config')[0]['jails'][0], ['max_retry', 'ban_time'])));

        $this->webRules(false);
        $request = $this->ask('set_cloudflare', ['enabled' => true]);
        $this->assertSame(['enabled' => true], $request->arguments);
        $this->webRules(true);
        $approve($request);
        $this->assertTrue($this->submitted('cloudflare.mode')[0]['restrict_origin']);
    }

    /**
     * What the owner saw is what goes, also when the server or the panel's rows
     * change between the approval's check and the run.
     *
     * @return iterable<string, array{string, Closure(self): mixed, array<string, mixed>, Closure(self): mixed, string, Closure(array<string, mixed>): mixed, mixed}>
     */
    public static function changedAsItRuns(): iterable
    {
        $nothing = fn () => null;
        $second = fn () => Site::where('name', 'shop')->sole()->workers()->create(['worker_id' => 'other', 'kind' => 'custom', 'processes' => 1, 'memory_mb' => 64, 'command' => 'true', 'status' => SiteWorker::ACTIVE]);
        $secondJob = fn () => Site::where('name', 'shop')->sole()->cronJobs()->create(['job_id' => 'other', 'schedule' => '@daily', 'command' => 'true', 'enabled' => true, 'status' => SiteCronJob::ACTIVE]);
        $processes = fn () => SiteWorker::query()->update(['processes' => 5]);
        $commands = fn () => SiteCronJob::query()->update(['command' => 'late']);
        $workers = fn (array $p): array => array_column($p['workers'], 'processes', 'id');
        $jobs = fn (array $p): array => array_column($p['jobs'], 'command', 'id');

        yield 'automatic updates' => [
            'set_auto_updates', fn (self $t) => $t->autoUpdates(true, false, '03:30'), ['enabled' => true],
            function (self $t): void {
                $t->autoUpdates(true, true, '05:00');
                $t->travel(11)->seconds();
            },
            'updates.auto', fn (array $p): array => $p, ['enabled' => true, 'auto_reboot' => false],
        ];
        yield 'fail2ban' => [
            'set_fail2ban', fn () => Fail2banJail::create(['name' => 'sshd'] + Fail2banJail::DEFAULTS['sshd']), ['ignore' => []],
            fn () => Fail2banJail::query()->update(['enabled' => false, 'max_retry' => 99]),
            'fail2ban.config', fn (array $p): array => [$p['jails'][0]['enabled'], $p['jails'][0]['max_retry']], [true, Fail2banJail::DEFAULTS['sshd']['max_retry']],
        ];
        yield 'a backup plan' => [
            'edit_backup_plan', $nothing, ['plan' => 'nightly', 'time' => '05:00'],
            fn () => BackupPlan::where('key', 'nightly')->sole()->update(['retention' => ['keep_last' => 1]]),
            'backup.plan', fn (array $p): int => $p['retention']['keep_last'], 7,
        ];
        yield 'a worker saved' => ['save_worker', $second, ['site' => 'shop', 'worker_id' => 'mail'], $processes, 'site.workers', $workers, ['mail' => 1, 'other' => 1]];
        yield 'a worker deleted' => ['delete_worker', $second, ['site' => 'shop', 'worker' => 'mail'], $processes, 'site.workers', $workers, ['other' => 1]];
        yield 'a cron job saved' => [
            'save_cron_job', $secondJob, ['site' => 'shop', 'job_id' => 'report', 'schedule' => '@daily', 'command' => 'new'],
            $commands, 'site.cron', $jobs, ['report' => 'new', 'other' => 'true'],
        ];
        yield 'a cron job deleted' => ['delete_cron_job', $secondJob, ['site' => 'shop', 'job_id' => 'report'], $commands, 'site.cron', $jobs, ['other' => 'true']];
        yield 'site security' => [
            'set_site_security', $nothing, ['site' => 'shop', 'hsts_max_age' => 86400],
            fn () => Site::where('name', 'shop')->sole()->securitySettings()->update(['headers_preset' => false]),
            'site.security', fn (array $p): bool => $p['headers_preset'], true,
        ];
        yield 'a domain removed' => [
            'remove_domain', $nothing, ['site' => 'shop', 'domain' => 'www.shop.example.com'],
            fn () => Site::where('name', 'shop')->sole()->domains()->create(['hostname' => 'late.shop.example.com', 'is_primary' => false]),
            'site.domains', fn (array $p): array => $p['aliases'], ['old.shop.example.com'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('changedAsItRuns')]
    public function testWhatIsSentIsWhatWasShownAlsoWhenItChangesAsItRuns(string $tool, Closure $setup, array $input, Closure $change, string $command, Closure $part, mixed $expected): void
    {
        $setup($this);
        $request = $this->ask($tool, $input);
        $shown = app(Approvals::class)->review($request)['shown'];
        // The claim is the last step before the tool runs.
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $change): void {
            if (! $changed && str_starts_with($query->sql, 'update "ai_requests"') && in_array(AiRequest::APPROVED, $query->bindings, true)) {
                $changed = true;
                $change($this);
            }
        });

        $request = app(Approvals::class)->approve($request, $shown);

        $this->assertTrue($changed);
        $this->assertSame(AiRequest::APPROVED, $request->status, (string) $request->error);
        $this->assertSame($expected, $part($this->submitted($command)[0]));
    }

    public function testArgumentsThatAToolCannotUseEndInAReason(): void
    {
        $request = $this->ask('set_cloudflare', ['enabled' => true]);
        $page = Livewire::test(AiRequestPage::class, ['request' => $request->public_id]);
        $request->update(['arguments' => []]);

        $page->call('approve', self::PASSWORD)->assertHasErrors(['request']);

        $this->assertSame(AiRequest::OPEN, $request->fresh()->status);
        $this->assertSame(0, AgentJob::count());
    }

    /** A second read could fail where the check's one didn't, and the owner would miss the countdown. */
    public function testWhetherThereIsACountdownComesFromTheChecksOwnRead(): void
    {
        $this->webRules(false);
        $request = $this->ask('set_cloudflare', ['enabled' => true, 'restrict_origin' => true]);
        $page = Livewire::test(AiRequestPage::class, ['request' => $request->public_id]);
        $before = count($this->asked('firewall.status'));

        $page->call('approve', self::PASSWORD)->assertRedirect(ServerSecurity::getUrl());

        $this->assertCount($before + 1, $this->asked('firewall.status'));
    }

    /** The labels are the pages' own words; a note says which "Now" is only what Zimam saved. */
    public function testSettingsThatCannotBeReadAreSaidInANote(): void
    {
        $this->assertContains(__('zimam.ai.tools.set_cloudflare.notes.saved'), $this->notes($this->ask('set_cloudflare', ['enabled' => true])));
        $this->assertContains(__('zimam.ai.tools.set_fail2ban.notes.saved'), $this->notes($this->ask('set_fail2ban', ['ignore' => []])));
    }

    /** The agent decides from the firewall, so the page does too, whatever the panel saved. */
    public function testTheOriginRestrictionIsReadFromTheFirewall(): void
    {
        $ports = __('zimam.ai.tools.set_cloudflare.changes.ports');
        $stop = __('zimam.ai.tools.set_cloudflare.changes.stop');
        $countdown = __('zimam.ai.tools.set_cloudflare.notes.countdown');
        $anyone = [__('zimam.ai.tools.set_cloudflare.changes.anyone')];
        $only = [__('zimam.ai.tools.set_cloudflare.changes.cloudflare_only')];

        $this->webRules(true);
        $kept = $this->ask('set_cloudflare', ['enabled' => true]);
        $this->assertSame([$only, $only], $this->sides($kept)[$ports]);
        $this->assertNotContains($countdown, $this->notes($kept));
        $opened = $this->ask('set_cloudflare', ['enabled' => true, 'restrict_origin' => false]);
        $this->assertSame([$only, $anyone], $this->sides($opened)[$ports]);
        $this->assertContains($countdown, $this->notes($opened));
        Livewire::test(AiRequestPage::class, ['request' => $opened->public_id])->call('approve', self::PASSWORD)->assertRedirect(ServerSecurity::getUrl());

        AgentJob::query()->update(['status' => AgentJob::SUCCEEDED]);
        app(PanelSettings::class)->setCloudflare(true, true);
        $this->webRules(false);
        $closed = $this->ask('set_cloudflare', ['enabled' => true, 'restrict_origin' => true]);
        $this->assertArrayHasKey($stop, $this->sides($closed));
        $this->assertContains($countdown, $this->notes($closed));
    }

    /** @return iterable<string, array{string, array{bool, bool, 2?: string}, string}> */
    public static function restartLines(): iterable
    {
        yield 'security: no time' => ['security', [true, true], 'reboot_after_install'];
        yield 'security: periodic updates off' => ['security', [false, true], 'reboot_after_install'];
        yield 'all: no time' => ['all', [true, true], 'reboot_next_run'];
        yield 'all: periodic updates off' => ['all', [false, true], 'reboot_off'];
        yield 'no restart' => ['security', [true, false], 'reboot_off'];
    }

    /** @param array{bool, bool, 2?: string} $auto */
    #[DataProvider('restartLines')]
    public function testTheRestartLineSaysWhatTheServerDoes(string $scope, array $auto, string $key): void
    {
        $this->autoUpdates(...$auto);

        $sides = $this->sides($this->ask('install_os_updates', ['scope' => $scope]));

        $this->assertSame([__("zimam.ai.tools.install_os_updates.changes.{$key}")], $sides[__('zimam.ai.tools.install_os_updates.changes.reboot')][0]);
    }

    public function testARestartTimeIsShownForPeriodicUpdatesOffToo(): void
    {
        $this->autoUpdates(false, true, '02:45');

        $sides = $this->sides($this->ask('install_os_updates', ['scope' => 'security']));

        $this->assertSame('02:45 (UTC)', $sides[__('zimam.ai.tools.install_os_updates.changes.reboot')][0]);
    }

    public function testAnOfferedRollbackIsShownBeforeAnUpgrade(): void
    {
        $this->releases();

        $sides = $this->sides($this->ask('upgrade_zimam', ['version' => '1.3.0']));

        $this->assertSame('1.1.0', $sides[__('zimam.ai.tools.upgrade_zimam.changes.back')][0]);
    }

    public function testABusyServerEndsARestartAndQueuesNothing(): void
    {
        $request = $this->ask('reboot', ['at' => 'now']);
        $this->agent->respond('system.reboot', new AgentBusy('A job is running'));

        $request = app(Approvals::class)->approve($request, app(Approvals::class)->review($request)['shown']);

        $this->assertSame([AiRequest::FAILED, 'A job is running'], [$request->status, $request->error]);
        $this->assertSame(0, AgentJob::count());
    }

    public function testEveryFieldOfAJailIsShown(): void
    {
        $tool = app(SetFail2ban::class);
        $shown = fn (array $jail): string => ApprovalTool::fingerprint($tool->changes($tool->check(['ignore' => [], 'jails' => [$jail]])));

        foreach (['enabled' => false, 'max_retry' => 9, 'find_minutes' => 20, 'ban_minutes' => 90] as $field => $value) {
            $this->assertNotSame($shown(['name' => 'sshd']), $shown(['name' => 'sshd', $field => $value]), $field);
        }
        $this->assertNotSame($shown(['name' => 'sshd', 'max_retry' => 9]), $shown(['name' => 'zimam-panel', 'max_retry' => 9]), 'name');
    }

    public function testASavedJailShowsItsSavedSettings(): void
    {
        Fail2banJail::create(['name' => 'sshd'] + Fail2banJail::DEFAULTS['sshd']);

        $sides = $this->sides($this->ask('set_fail2ban', ['ignore' => []]));

        $this->assertStringContainsString('5', $sides[__('zimam.server_security.fail2ban.jails.sshd')][0][0]);
        $this->assertSame([__('zimam.ai.tools.set_fail2ban.changes.never_saved')], $sides[__('zimam.server_security.fail2ban.jails.zimam-panel')][0]);
    }

    public function testTurningUpdatesOffSaysThatThePackageCanBeInstalled(): void
    {
        $this->assertContains(__('zimam.ai.tools.set_auto_updates.notes.installs'), $this->notes($this->ask('set_auto_updates', ['enabled' => false])));
    }

    public function testChannelEventsAreSavedAndTheRestStays(): void
    {
        $this->channels();
        $request = $this->ask('set_channel_events', ['channel' => 2, 'events' => ['backup', 'deploy', 'backup']]);
        $request = app(Approvals::class)->approve($request, app(Approvals::class)->review($request)['shown']);

        $channel = NotificationChannel::findOrFail(2);
        $this->assertSame(AiRequest::APPROVED, $request->status);
        $this->assertSame([['deploy', 'backup'], true, 'ops-chat', self::WEBHOOK], [$channel->events, $channel->enabled, $channel->name, $channel->settings['webhook_url']]);
    }

    public function testATestSendsOneMessage(): void
    {
        $this->channels();
        Http::fake(['*' => Http::response('ok')]);
        $request = $this->ask('test_channel', ['channel' => 2]);
        Http::assertNothingSent();
        $request = app(Approvals::class)->approve($request, app(Approvals::class)->review($request)['shown']);

        $this->assertSame(AiRequest::APPROVED, $request->status);
        Http::assertSentCount(1);
    }

    public function testAChannelsAddressNeverShows(): void
    {
        $this->channels();
        Http::fake(fn () => throw new ConnectionException('cURL error 6 for '.self::WEBHOOK));
        $answers = [];
        foreach (['set_channel_events' => ['channel' => 2, 'events' => []], 'test_channel' => ['channel' => 2]] as $tool => $input) {
            $request = $this->ask($tool, $input);
            $review = app(Approvals::class)->review($request);
            $answers[] = [$request->arguments, array_map(fn (Change $change): array => $change->parts(), $review['changes']), $review['notes']];
            $request = app(Approvals::class)->approve($request, $review['shown']);
            $answers[] = $request->toArray();
        }
        $answers[] = $this->callTool('get_request', ['request' => $request->public_id])->json();

        $this->assertSame(AiRequest::FAILED, $request->status);
        $this->assertSame(__('zimam.ai.channels.test_failed'), $request->error);
        $this->assertStringNotContainsString('s3cret', var_export($answers, true));
        $this->assertStringNotContainsString('owner@example.com', var_export($answers, true));
    }
}
