<?php

namespace Tests\Feature\Backups;

use App\Models\AgentJob;
use App\Models\Site;
use App\Models\SiteRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/** zimam:prepare-restore migrates a checked copy and clears its past work (D9 step 4). */
final class PrepareRestoreTest extends TestCase
{
    use BuildsRestoreCopy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLiveDatabase();
    }

    protected function tearDown(): void
    {
        $this->tearDownLiveDatabase();
        parent::tearDown();
    }

    private function job(string $status): void
    {
        AgentJob::create(['command' => 'site.destroy', 'subject' => 'shop', 'status' => $status, 'params' => []]);
    }

    /** @return list<mixed> */
    private function fromCopy(string $path, string $sql): array
    {
        return (new PDO('sqlite:'.$path))->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testPrepareEmptiesWorkTablesAndFailsLostJobs(): void
    {
        $this->seedPanel();
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);
        DB::table('sessions')->insert(['id' => 'abc', 'payload' => '', 'last_activity' => time()]);
        $this->job(AgentJob::QUEUED);
        $this->job(AgentJob::RUNNING);
        $this->job(AgentJob::SUCCEEDED);
        DB::table('setup_tokens')->insert([
            ['token_hash' => str_repeat('a', 64), 'expires_at' => now()->addHour(), 'used_at' => null, 'created_at' => now(), 'updated_at' => now()],
            ['token_hash' => str_repeat('b', 64), 'expires_at' => now()->addHour(), 'used_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        ]);
        $path = $this->copy();

        $this->artisan('zimam:prepare-restore', ['path' => $path])->assertSuccessful();

        $this->assertSame([], $this->fromCopy($path, 'SELECT id FROM jobs'));
        $this->assertSame([], $this->fromCopy($path, 'SELECT id FROM sessions'));
        $this->assertSame(['failed', 'failed', 'succeeded'], $this->fromCopy($path, 'SELECT status FROM agent_jobs ORDER BY id'));
        $this->assertSame(
            [__('zimam.panel_restore.lost_job'), __('zimam.panel_restore.lost_job'), null],
            $this->fromCopy($path, 'SELECT error_message FROM agent_jobs ORDER BY id'),
        );
        // Nobody will hear how they ended, and a sent one may have run (SiteCode reads this).
        $this->assertSame([AgentJob::LOST, AgentJob::LOST, null], $this->fromCopy($path, 'SELECT error_code FROM agent_jobs ORDER BY id'));
        $this->assertSame([str_repeat('b', 64)], $this->fromCopy($path, 'SELECT token_hash FROM setup_tokens'));
    }

    /** A "Remember me" cookie the owner signed out of after the backup stays signed out, although the copy holds its token. */
    public function testPrepareEndsRememberedLogins(): void
    {
        $admin = $this->seedPanel();
        $guard = Auth::guard('web');
        $guard->login($admin, remember: true);
        $recaller = $guard->getRecallerName();
        $remembered = Cookie::queued($recaller)->getValue();
        $path = $this->copy();
        $this->forgetLogin();

        $this->withCookie($recaller, $remembered)->get('/admin')->assertOk();
        Auth::guard('web')->logout();
        $this->forgetLogin();
        $this->withCookie($recaller, $remembered)->get('/admin')->assertRedirect(Filament::getPanel('admin')->getLoginUrl());

        $this->artisan('zimam:prepare-restore', ['path' => $path])->assertSuccessful();
        // The agent's swap: from here on the panel runs on the copy.
        config(['database.connections.livefile.database' => $path]);
        DB::purge('livefile');
        $this->forgetLogin();

        $this->withCookie($recaller, $remembered)->get('/admin')->assertRedirect(Filament::getPanel('admin')->getLoginUrl());
    }

    /** A new browser: no logged-in user carried over from the last request. */
    private function forgetLogin(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    /** A restore still running when the backup was taken is lost like any other job; an undo settles it in after-restore. */
    public function testPrepareFailsAPanelRestoreRowAsLost(): void
    {
        $this->seedPanel();
        AgentJob::create(['command' => 'panel.restore', 'subject' => 'panel', 'status' => AgentJob::RUNNING, 'params' => []]);
        $this->job(AgentJob::RUNNING);
        $path = $this->copy();

        $this->artisan('zimam:prepare-restore', ['path' => $path])->assertSuccessful();

        $this->assertSame(['failed', 'failed'], $this->fromCopy($path, 'SELECT status FROM agent_jobs ORDER BY id'));
    }

    public function testPrepareMigratesAnOlderCopy(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $this->onCopy($path, 'ALTER TABLE sites DROP COLUMN redirect_aliases');
        $this->onCopy($path, "DELETE FROM migrations WHERE migration LIKE '%redirect_aliases%'");
        $this->assertNotSame(DB::table('migrations')->count(), (int) $this->fromCopy($path, 'SELECT COUNT(*) FROM migrations')[0]);

        $this->artisan('zimam:prepare-restore', ['path' => $path])->assertSuccessful();

        $this->assertSame(
            DB::table('migrations')->orderBy('migration')->pluck('migration')->all(), // by name: the one run again gets the last id
            $this->fromCopy($path, 'SELECT migration FROM migrations ORDER BY migration'),
        );
        $this->assertContains('redirect_aliases', $this->fromCopy($path, "SELECT name FROM pragma_table_info('sites')"));
    }

    /** A backup from before v1.2.0, whose sites all have a deploy key. */
    public function testACopyFromBeforeTheGithubConnectionIsAcceptedAndMigrated(): void
    {
        $this->seedPanel();
        SiteRepository::createFor(Site::create(['name' => 'shop', 'type' => Site::PHP, 'status' => Site::ACTIVE]), 'octo/shop', 'main');
        $path = $this->copy();
        $this->onCopy($path, 'DROP TABLE github_connections');
        foreach (['source', 'github_account_id', 'github_repository_id', 'access_lost_at'] as $column) {
            $this->onCopy($path, "ALTER TABLE site_repositories DROP COLUMN {$column}");
        }
        $this->onCopy($path, "DELETE FROM migrations WHERE migration LIKE '%github%'");

        $this->artisan('zimam:check-restore', ['path' => $path])->assertSuccessful();
        $this->artisan('zimam:prepare-restore', ['path' => $path])->assertSuccessful();

        $this->assertSame([0], $this->fromCopy($path, 'SELECT COUNT(*) FROM github_connections'));
        $this->assertSame([SiteRepository::SOURCE_DEPLOY_KEY], $this->fromCopy($path, 'SELECT source FROM site_repositories'));
    }

    public function testPrepareRefusesAMissingFile(): void
    {
        $this->artisan('zimam:prepare-restore', ['path' => "{$this->dir}/missing.sqlite"])->assertExitCode(1);
        $this->assertFileDoesNotExist("{$this->dir}/missing.sqlite");
    }

    /** CheckRestoreTest holds the whole refusal matrix: both commands run the copy through RestoreConnection; this is the smoke one. */
    public function testPrepareRefusesATriggerAndRunsNothing(): void
    {
        $admin = $this->seedPanel();
        DB::table('sessions')->insert(['id' => 'abc', 'payload' => '', 'last_activity' => time()]);
        $path = $this->copy();
        $this->onCopy($path, self::EVIL_TRIGGER);
        $before = $this->fromCopy($path, 'SELECT password || app_authentication_secret FROM users');

        $this->artisan('zimam:prepare-restore', ['path' => $path])->assertExitCode(1);

        $this->assertSame($before, $this->fromCopy($path, 'SELECT password || app_authentication_secret FROM users'));
        $this->assertSame(['abc'], $this->fromCopy($path, 'SELECT id FROM sessions'));
    }

    public function testPrepareRefusesAForgedForeignKeyAndRunsNothing(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        // The admin's secret becomes a key into sessions that empties itself when its session goes.
        $secret = $this->fromCopy($path, 'SELECT app_authentication_secret FROM users')[0];
        $this->onCopy($path, "INSERT INTO sessions (id, payload, last_activity) VALUES (?, '', 0)", [$secret]);
        $this->forgeSchema($path, "UPDATE sqlite_master SET sql = replace(sql, '\"app_authentication_secret\" text', '\"app_authentication_secret\" text REFERENCES sessions (id) ON DELETE SET NULL') WHERE name = 'users'");
        $this->assertStringContainsString('ON DELETE SET NULL', $this->fromCopy($path, "SELECT sql FROM sqlite_master WHERE name = 'users'")[0]);

        $this->artisan('zimam:prepare-restore', ['path' => $path])
            ->expectsOutput('The copy has a foreign key or generated column the panel does not.')
            ->assertExitCode(1);

        $this->assertSame([$secret], $this->fromCopy($path, 'SELECT app_authentication_secret FROM users'));
        $this->assertSame([$secret], $this->fromCopy($path, 'SELECT id FROM sessions'));
    }

    public function testPrepareRefusesAGeneratedColumn(): void
    {
        $this->seedPanel();
        $path = $this->copy();
        $this->onCopy($path, 'ALTER TABLE users ADD COLUMN shadow TEXT GENERATED ALWAYS AS (NULL) VIRTUAL');

        $this->artisan('zimam:prepare-restore', ['path' => $path])
            ->expectsOutput('The copy has a foreign key or generated column the panel does not.')
            ->assertExitCode(1);
    }

    public function testLiveDatabaseUntouched(): void
    {
        $this->seedPanel();
        $this->job(AgentJob::RUNNING);
        DB::table('sessions')->insert(['id' => 'abc', 'payload' => '', 'last_activity' => time()]);
        $path = $this->copy();
        $before = $this->liveCounts();

        $this->artisan('zimam:prepare-restore', ['path' => $path])->assertSuccessful();

        $this->assertSame($before, $this->liveCounts());
        $this->assertSame(AgentJob::RUNNING, AgentJob::query()->value('status'));
    }
}
