<?php

namespace Tests\Feature\Actions;

use App\Actions\ChangeZimamVersion;
use App\Actions\CreateDatabase;
use App\Actions\DeleteBackupPlan;
use App\Actions\DropDatabase;
use App\Actions\InstallOsUpdates;
use App\Actions\InstallService;
use App\Actions\ManagePhp;
use App\Actions\RunSecurityChecks;
use App\Actions\SaveBackupPlan;
use App\Actions\TestChannel;
use App\Agent\AgentClient;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\FakeAgentClient;
use App\Models\AgentJob;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Models\Database;
use App\Models\FirewallRule;
use App\Models\NotificationChannel;
use App\Models\OsUpdateRun;
use App\Models\PhpVersion;
use App\Models\ServerService;
use App\Models\Site;
use App\Models\ZimamUpgrade;
use Closure;
use Filament\Support\Exceptions\Halt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Throwable;

/** The server pages' submits as actions: what they undo, and the form rules a tool shares. */
final class ServerActionsTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgentClient $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->agent = new FakeAgentClient;
        $this->app->instance(AgentClient::class, $this->agent);
    }

    private function site(string $name = 'shop', string $status = Site::ACTIVE): Site
    {
        return Site::create(['name' => $name, 'type' => Site::PHP, 'php_version' => '8.5', 'status' => $status]);
    }

    private function database(string $name = 's_shop_main', string $status = Database::ACTIVE): Database
    {
        return Database::create(['site_id' => (Site::first() ?? $this->site())->id, 'name' => $name, 'size_bytes' => 0, 'status' => $status]);
    }

    private function destination(string $key = 'offsite', string $status = BackupDestination::ACTIVE): BackupDestination
    {
        return BackupDestination::create(['key' => $key, 'type' => BackupDestination::S3, 'settings' => [], 'status' => $status]);
    }

    private function plan(): BackupPlan
    {
        $plan = BackupPlan::create([
            'key' => 'nightly', 'backup_destination_id' => $this->destination()->id, 'schedule' => 'daily 02:00',
            'retention' => ['keep_last' => 7], 'include_panel' => true, 'status' => BackupPlan::FAILED, 'last_error' => 'old',
        ]);
        $plan->sites()->sync([$this->site()->id]);

        return $plan;
    }

    /**
     * $run is refused, then meets an unreachable agent: each rethrows and leaves every row as it was.
     */
    private function assertUndone(string $command, Closure $run): void
    {
        $before = $this->rows();
        foreach ([[new AgentConflict('No.'), AgentConflict::class], [new AgentUnavailable('down'), Halt::class]] as [$answer, $thrown]) {
            $this->agent->respond($command, $answer);
            try {
                $run();
                $this->fail("Nothing thrown, {$thrown} expected");
            } catch (Throwable $e) {
                $this->assertInstanceOf($thrown, $e);
            }
            $this->assertEquals($before, $this->rows());
        }
    }

    /** @return array<string, mixed> every row the actions touch */
    private function rows(): array
    {
        $rows = [];
        foreach ([Database::class, ServerService::class, PhpVersion::class, BackupPlan::class, OsUpdateRun::class, ZimamUpgrade::class, AgentJob::class] as $model) {
            $rows[$model] = $model::query()->orderBy('id')->get()->map(fn ($row): array => collect($row->getAttributes())->except('updated_at')->all())->all();
        }
        foreach (BackupPlan::all() as $plan) {
            $rows["plan {$plan->id}"] = [$plan->sites()->orderBy('sites.id')->pluck('sites.id')->all(), $plan->databases()->orderBy('databases.id')->pluck('databases.id')->all()];
        }

        return $rows;
    }

    public function testCreateDatabaseIsUndone(): void
    {
        $site = $this->site();
        $this->assertUndone('db.create', fn () => app(CreateDatabase::class)->run($site, 'main'));
    }

    public function testDropDatabaseIsUndone(): void
    {
        $row = $this->database();
        $this->assertUndone('db.drop', fn () => app(DropDatabase::class)->run($row));
        // What an earlier drop or sync said about the database stays.
        $row->update(['status' => Database::FAILED, 'last_error' => 'old']);
        $this->assertUndone('db.drop', fn () => app(DropDatabase::class)->run($row));
    }

    public function testInstallServiceIsUndone(): void
    {
        $this->assertUndone('mysql.install', fn () => app(InstallService::class)->run(ServerService::MYSQL));
        ServerService::create(['name' => ServerService::VALKEY, 'status' => ServerService::FAILED, 'last_error' => 'old']);
        $this->assertUndone('valkey.install', fn () => app(InstallService::class)->run(ServerService::VALKEY));
    }

    public function testManagePhpIsUndone(): void
    {
        $this->assertUndone('php.install', fn () => app(ManagePhp::class)->install('8.4'));
        $row = PhpVersion::create(['version' => '8.3', 'status' => PhpVersion::FAILED]);
        $this->assertUndone('php.install', fn () => app(ManagePhp::class)->install('8.3'));
        $row->update(['status' => PhpVersion::INSTALLED]);
        $this->assertUndone('php.uninstall', fn () => app(ManagePhp::class)->uninstall($row));
        $this->assertUndone('php.default', fn () => app(ManagePhp::class)->setDefault($row));
    }

    public function testSaveBackupPlanIsUndone(): void
    {
        $data = ['destination' => null, 'sites' => [], 'databases' => [], 'include_panel' => true, 'frequency' => 'hourly', 'keep_last' => 1];
        $destination = $this->destination();
        $data['destination'] = $destination->id;
        $this->assertUndone('backup.plan', fn () => app(SaveBackupPlan::class)->run(new BackupPlan(['key' => 'weekly']), $data));
        $destination->delete();
        $plan = $this->plan();
        $data = ['destination' => $plan->backup_destination_id, 'databases' => [$this->database()->id]] + $data;
        $this->assertUndone('backup.plan', fn () => app(SaveBackupPlan::class)->run($plan->fresh(), $data));
    }

    /** The page loads the destination with the plan, before the save changes it. */
    public function testSaveBackupPlanSendsTheNewDestination(): void
    {
        $plan = $this->plan();
        $plan->load('destination');
        $data = ['destination' => $this->destination('mirror')->id, 'sites' => [], 'include_panel' => true, 'frequency' => 'hourly', 'keep_last' => 1];

        $this->agent->respond('backup.plan', new AgentConflict('No.'), ['job' => 'j1']);
        try {
            app(SaveBackupPlan::class)->run($plan, $data);
            $this->fail('Nothing thrown');
        } catch (AgentConflict) {
            $this->assertSame('offsite', $plan->destination->key);
        }
        app(SaveBackupPlan::class)->run($plan, $data);

        $sent = array_values(array_filter($this->agent->calls(), fn (array $c): bool => $c['method'] === 'submit'));
        $this->assertSame(['mirror', 'mirror'], array_column(array_column($sent, 'params'), 'destination'));
        $this->assertSame('mirror', $plan->destination->key);
    }

    public function testDeleteBackupPlanIsUndone(): void
    {
        $plan = $this->plan();
        $this->assertUndone('backup.plan.delete', fn () => app(DeleteBackupPlan::class)->run($plan));
    }

    public function testInstallOsUpdatesIsUndone(): void
    {
        $this->assertUndone('updates.install', fn () => app(InstallOsUpdates::class)->run('security'));
    }

    public function testChangeZimamVersionIsUndone(): void
    {
        $this->assertUndone('zimam.upgrade', fn () => app(ChangeZimamVersion::class)->upgrade('9.9.9'));
        $this->assertUndone('zimam.rollback', fn () => app(ChangeZimamVersion::class)->rollback());
    }

    public function testAVersionChangeAsksForTheReleasesItWasNotGiven(): void
    {
        $installed = ZimamUpgrade::releases()['installed'];

        app(ChangeZimamVersion::class)->upgrade('9.9.9');

        $this->assertSame([$installed, '9.9.9'], [ZimamUpgrade::sole()->from_version, ZimamUpgrade::sole()->to_version]);
    }

    public function testRunSecurityChecksStopsAtARefusal(): void
    {
        $this->site();
        $this->assertUndone('security.check', fn () => app(RunSecurityChecks::class)->run());
        $this->assertSame(0, AgentJob::count());
    }

    public function testRunSecurityChecksKeepsTheJobsSentBeforeARefusal(): void
    {
        $this->site();
        $this->agent->respond('security.check', ['job' => 'j1'], new AgentConflict('No.'));

        try {
            app(RunSecurityChecks::class)->run();
            $this->fail('Nothing thrown');
        } catch (AgentConflict) {
            $this->assertSame([['scope' => 'server']], AgentJob::all()->pluck('params')->all());
        }
    }

    public function testRunSecurityChecksAnswersTheServersJob(): void
    {
        $this->site();

        $this->assertSame(['scope' => 'server'], app(RunSecurityChecks::class)->run()->params);
        $this->assertSame(2, AgentJob::count());
    }

    public function testTestingAChannelAnswersTheReason(): void
    {
        Http::fake(['*' => Http::sequence()->push('no_service', 404)->push('ok')]);
        $channel = NotificationChannel::create([
            'type' => NotificationChannel::SLACK, 'name' => 'ops', 'enabled' => true, 'events' => [],
            'settings' => ['webhook_url' => 'https://hooks.slack.com/services/T0/B0/x'],
        ]);

        $reason = app(TestChannel::class)->run($channel);
        $this->assertNotNull($reason);
        $this->assertSame($reason, $channel->fresh()->last_error);
        $this->assertNull(app(TestChannel::class)->run($channel));
    }

    public function testNewDatabaseNameError(): void
    {
        $this->database();
        $this->database('s_shop_old', Database::FAILED);
        $this->assertNull(Database::newNameError('s_shop_new'));
        $this->assertNull(Database::newNameError('s_shop_old'));
        $this->assertSame(__('zimam.databases.validation.taken'), Database::newNameError('s_shop_main'));
        $this->assertSame(__('zimam.databases.validation.reserved'), Database::newNameError('mysql'));
        $this->assertSame(__('zimam.databases.validation.too_long'), Database::newNameError('s_shop_'.str_repeat('a', 56)));
        foreach (['', "s_shop_a\n", "s_shop_\xff"] as $bad) {
            $this->assertSame(__('zimam.databases.validation.name'), Database::newNameError($bad));
        }
    }

    public function testFirewallRuleErrors(): void
    {
        $good = ['key' => 'app', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 8080, 'port_to' => null, 'from' => "203.0.113.0/24\n\n 2001:db8::7 ", 'extra' => ['x']];
        $this->assertSame([], FirewallRule::errors($good, null));
        $this->assertSame(['key', 'action', 'proto', 'port_from'], array_keys(FirewallRule::errors([], null)));
        $all = ['key', 'action', 'proto', 'port_from', 'port_to', 'from'];
        foreach ([['x'], str_repeat('a', 300), "a\n\xff"] as $bad) {
            $this->assertSame($all, array_keys(FirewallRule::errors(array_fill_keys($all, $bad), null)));
        }
        $this->assertSame(__('zimam.server_security.firewall.validation.key_locked'), FirewallRule::errors(['key' => 'ssh-22'] + $good, null)['key']);
        $this->assertSame(__('zimam.server_security.firewall.validation.port_order'), FirewallRule::errors(['port_to' => 80] + $good, null)['port_to']);
        $this->assertSame(__('zimam.server_security.firewall.validation.too_many_sources'), FirewallRule::errors(['from' => str_repeat("203.0.113.1\n", 21)] + $good, null)['from']);
        $rule = FirewallRule::create(['key' => 'app', 'action' => 'allow', 'proto' => 'tcp', 'port_from' => 80, 'port_to' => 80, 'from' => [], 'locked' => false]);
        $this->assertSame(__('zimam.server_security.firewall.validation.key_taken'), FirewallRule::errors($good, null)['key']);
        $this->assertSame([], FirewallRule::errors($good, $rule));
        $this->assertSame([], FirewallRule::errors(array_diff_key($good, ['key' => 1]), $rule));
    }

    public function testBackupPlanErrors(): void
    {
        $plan = $this->plan();
        $good = [
            'key' => 'weekly', 'destination' => (string) $plan->backup_destination_id, 'sites' => [Site::first()->id], 'databases' => [$this->database()->id],
            'include_panel' => false, 'frequency' => 'weekly', 'day' => 'sun', 'time' => '02:00',
            'keep_last' => 365, 'keep_daily' => 0, 'keep_weekly' => '0', 'keep_monthly' => 0, 'extra' => ['x'],
        ];
        $this->assertSame([], BackupPlan::errors($good, null));
        $this->assertSame(['key', 'destination', 'frequency', 'time', 'keep_last', 'keep_daily', 'keep_weekly', 'keep_monthly'], array_keys(BackupPlan::errors(['include_panel' => true], null)));
        $all = ['key', 'destination', 'sites', 'databases', 'include_panel', 'frequency', 'time', 'keep_last', 'keep_daily', 'keep_weekly', 'keep_monthly'];
        foreach ([[['x']], str_repeat('a', 300), "a\n\xff"] as $bad) {
            $this->assertEqualsCanonicalizing($all, array_keys(BackupPlan::errors(array_fill_keys($all, $bad), null)));
        }
        $this->assertSame(['day', 'time'], array_keys(BackupPlan::errors(['day' => ['x'], 'time' => "02:00\n"] + $good, null)));
        $this->assertSame([], BackupPlan::errors(['frequency' => 'hourly', 'day' => null, 'time' => null] + $good, null));
        $this->assertSame(['keep_last', 'keep_daily'], array_keys(BackupPlan::errors(['keep_last' => 0, 'keep_daily' => 366] + $good, null)));
        $this->assertSame(['keep_last'], array_keys(BackupPlan::errors(['keep_last' => true] + $good, null)));
        $this->assertSame(__('zimam.backups.validation.nothing'), BackupPlan::errors(['sites' => [], 'databases' => []] + $good, null)['sites']);
        $this->assertSame(['sites'], array_keys(BackupPlan::errors(['sites' => [$this->site('gone', Site::FAILED)->id]] + $good, null)));
        $this->assertSame(['databases'], array_keys(BackupPlan::errors(['databases' => [999]] + $good, null)));
        $this->assertSame(['destination'], array_keys(BackupPlan::errors(['destination' => $this->destination('broken', BackupDestination::FAILED)->id] + $good, null)));
        // Blank text is no yes or no, though the model's cast would make it a yes.
        foreach (['', '  ', "\0"] as $blank) {
            $this->assertSame(['include_panel'], array_keys(BackupPlan::errors(['include_panel' => $blank] + $good, null)));
        }
        // A form never sends these: a list where one id goes, and text where a list goes.
        $this->assertSame(['destination'], array_keys(BackupPlan::errors(['destination' => [$plan->backup_destination_id]] + $good, null)));
        foreach (['', '  '] as $blank) {
            $this->assertSame(['sites', 'databases'], array_keys(BackupPlan::errors(['sites' => $blank, 'databases' => $blank, 'include_panel' => true] + $good, null)));
        }
        $this->assertSame(__('zimam.backups.validation.key_taken'), BackupPlan::errors(['key' => 'nightly'] + $good, null)['key']);
        $this->assertSame([], BackupPlan::errors(['key' => 'nightly'] + $good, $plan));
    }

    public function testSiteOfAPart(): void
    {
        $shop = $this->site();
        $blog = $this->site('shop-blog');
        $this->database('s_shop_blog_x');

        $this->assertTrue(BackupRun::siteOf('files-shop-blog')->is($blog));
        $this->assertTrue(BackupRun::siteOf('db-s_shop_blog_x')->is($shop));
        $this->assertTrue(BackupRun::siteOf('db-s_shop_blog_gone')->is($blog));
        $this->assertNull(BackupRun::siteOf('files-nothing'));
    }
}
