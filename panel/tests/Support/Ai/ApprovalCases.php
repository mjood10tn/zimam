<?php

namespace Tests\Support\Ai;

use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Models\Database;
use App\Models\NotificationChannel;
use App\Models\ServerService;
use App\Models\Site;
use App\Models\SiteCredential;
use App\Models\SiteCronJob;
use App\Models\SiteRepository;
use App\Models\SiteWorker;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** One call of every tool that waits for the owner, on one server. A new such tool needs its case in cases(). */
trait ApprovalCases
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
                'setup' => fn (self $test) => $test->withoutMysql()->withPhpSupported(),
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

    private function withoutMysql(): self
    {
        ServerService::query()->delete();
        $this->agent->changeServer(function (array $status): array {
            $status['services']['mysql']['installed'] = false;

            return $status;
        });

        return $this;
    }

    /** Every PHP version still has security support, whatever today's date is. */
    private function withPhpSupported(): self
    {
        $this->agent->changeServer(function (array $status): array {
            $status['php']['available'] = array_map(fn (array $release): array => ['supported' => true] + $release, $status['php']['available']);

            return $status;
        });

        return $this;
    }
}
