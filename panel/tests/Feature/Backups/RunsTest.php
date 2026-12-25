<?php

namespace Tests\Feature\Backups;

use App\Agent\Exceptions\AgentUnavailable;
use App\Filament\Pages\Backups\RunsTable;
use App\Filament\Resources\SiteResource\Pages\BackupsTab;
use App\Models\AgentJob;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Models\Database;
use App\Models\NotificationChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Livewire\Livewire;

/** Runs synced from the agent's records (R05-D9), their restores (R05-D10), the site's tab and the panel snapshot. */
final class RunsTest extends BackupsTestCase
{
    private const PARTS = [
        ['part' => 'files-shop', 'bytes' => 2048, 'sha256' => 'aa'],
        ['part' => 'db-s_shop_main', 'bytes' => 1024, 'sha256' => 'bb'],
        ['part' => 'panel', 'bytes' => 512, 'sha256' => 'cc'],
    ];

    private function succeededRun(BackupPlan $plan, string $backup = '20261123T020000Z'): BackupRun
    {
        $this->agent->backupRunRecord(['plan' => $plan->key, 'backup' => $backup, 'parts' => self::PARTS]);

        return $plan->runs()->create([
            'backup_id' => $backup, 'trigger' => BackupRun::TIMER, 'status' => BackupRun::SUCCEEDED, 'size_bytes' => 3584,
            'parts' => self::PARTS, 'started_at' => now(), 'finished_at' => now(),
        ]);
    }

    public function testSyncUpsertsRuns(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $this->agent->backupRunRecord(['plan' => 'nightly', 'backup' => '20261122T020000Z', 'parts' => self::PARTS])
            ->backupRunRecord(['plan' => 'nightly', 'backup' => '20261123T020000Z', 'status' => 'running'])
            ->backupRunRecord(['plan' => 'gone', 'backup' => '20261123T020000Z']);

        $this->artisan('zimam:sync-backup-runs')->assertSuccessful();

        $runs = $plan->runs()->orderBy('backup_id')->get();
        $this->assertSame(['20261122T020000Z', '20261123T020000Z'], $runs->pluck('backup_id')->all());
        $this->assertSame([BackupRun::SUCCEEDED, BackupRun::RUNNING], $runs->pluck('status')->all());
        $this->assertSame(3584, $runs[0]->size_bytes);
        $this->assertSame(2, BackupRun::count());

        // The running one finishes: the next poll asks from before it, so it is read again.
        $this->agent->backupRunRecord(['plan' => 'nightly', 'backup' => '20261123T020000Z', 'status' => 'failed', 'error' => 'mysqldump exited 2']);
        $this->artisan('zimam:sync-backup-runs')->assertSuccessful();

        $this->assertContains('20261123T015959Z', $this->askedSince());
        $run = $plan->runs()->where('backup_id', '20261123T020000Z')->sole();
        $this->assertSame(BackupRun::FAILED, $run->status);
        $this->assertSame('mysqldump exited 2', $run->error);
        $this->assertNotNull($run->finished_at);
        $this->assertSame(2, BackupRun::count());

        // With nothing running, it asks only for what came after the newest.
        $asked = count($this->askedSince());
        $this->artisan('zimam:sync-backup-runs')->assertSuccessful();
        $this->assertSame(['20261123T020000Z'], array_slice($this->askedSince(), $asked));
    }

    private function channel(): void
    {
        NotificationChannel::create(['type' => NotificationChannel::SLACK, 'name' => 'slack', 'settings' => ['url' => 'https://hooks.slack.com/services/T000/B000/abc'], 'events' => ['backup'], 'enabled' => true]);
    }

    /** @return list<?string> the since of every backup.runs question */
    private function askedSince(): array
    {
        return array_map(fn (array $call): ?string => $call['params']['since'] ?? null, $this->agent->calls());
    }

    /** The agent answers a long history in parts, the oldest first. */
    public function testSyncReadsEveryPage(): void
    {
        NotificationFacade::fake();
        $this->channel();
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $ids = array_map(fn (int $day): string => "202611{$day}T020000Z", range(11, 15));
        $pages = 0;
        $down = true;
        $this->agent->respond('backup.runs', function ($command) use ($ids, &$pages, &$down): array {
            if (++$pages === 2 && $down) {
                throw new AgentUnavailable('timed out');
            }
            $since = $command->params()['since'] ?? '';
            $rest = array_filter($ids, fn (string $id): bool => strcmp($id, $since) > 0);

            return ['runs' => array_map(fn (string $id): array => [
                'plan' => 'nightly', 'backup' => $id, 'trigger' => 'timer', 'status' => 'failed', 'parts' => [], 'error' => 'boom',
                'started_at' => '2026-11-11T02:00:00Z', 'finished_at' => '2026-11-11T02:05:00Z',
            ], array_slice(array_values($rest), 0, 2))];
        });

        // The second question fails: what the first one answered is kept, and told once.
        $this->artisan('zimam:sync-backup-runs')->assertSuccessful();
        $this->assertSame(array_slice($ids, 0, 2), $plan->runs()->whereNotNull('notified_at')->orderBy('backup_id')->pluck('backup_id')->all());

        $down = false;
        $this->artisan('zimam:sync-backup-runs')->assertSuccessful();
        $this->assertSame($ids, $plan->runs()->whereNotNull('notified_at')->orderBy('backup_id')->pluck('backup_id')->all());
        NotificationFacade::assertCount(5);
    }

    /** A record can be gone while the panel still shows its run as running, for example after a panel restore. */
    public function testARunningRowWithoutARecordIsFinished(): void
    {
        NotificationFacade::fake();
        $this->channel();
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $row = fn (string $id): BackupRun => $plan->runs()->create(['backup_id' => $id, 'trigger' => 'timer', 'status' => BackupRun::RUNNING, 'parts' => [], 'started_at' => now()->subDays(20)]);
        $lost = $row('20261101T020000Z');
        // What it had uploaded when it was last seen is no backup.
        $lost->update(['parts' => [['part' => 'files-shop', 'bytes' => 2048, 'sha256' => str_repeat('a', 64)]], 'size_bytes' => 2048]);
        $running = $row('20261123T020000Z');
        $this->agent->backupRunRecord(['plan' => 'nightly', 'backup' => '20261123T020000Z', 'status' => 'running']);

        $this->artisan('zimam:sync-backup-runs')->assertSuccessful();

        $this->assertSame(BackupRun::RUNNING, $running->fresh()->status);
        $lost->refresh();
        $this->assertSame([BackupRun::FAILED, __('zimam.backups.runs.lost'), [], 0], [$lost->status, $lost->error, $lost->parts, $lost->size_bytes]);
        $this->assertNotNull($lost->finished_at);
        $this->assertNotNull($lost->notified_at);
        NotificationFacade::assertNothingSent();
    }

    public function testNothingIsFinishedWhenTheAgentDoesNotAnswer(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $run = $plan->runs()->create(['backup_id' => '20261101T020000Z', 'trigger' => 'timer', 'status' => BackupRun::RUNNING, 'parts' => [], 'started_at' => now()]);
        $this->agent->respond('backup.runs', new AgentUnavailable('timed out'));

        $this->artisan('zimam:sync-backup-runs')->assertSuccessful();

        $this->assertSame(BackupRun::RUNNING, $run->fresh()->status);
    }

    public function testSyncWithoutPlansAsksNothing(): void
    {
        $this->artisan('zimam:sync-backup-runs')->assertSuccessful();

        $this->assertSame([], $this->agent->calls());
    }

    public function testRunsTableShowsRunsAndTheirSize(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $this->succeededRun($plan);
        $plan->runs()->create(['backup_id' => '20261123T030000Z', 'trigger' => 'panel', 'status' => 'failed', 'parts' => [], 'error' => 'rclone: quota exceeded', 'started_at' => now(), 'finished_at' => now()]);

        Livewire::test(RunsTable::class)->assertSee(['nightly', '3.5 KiB', 'rclone: quota exceeded']);
    }

    public function testRestoreDatabaseNeedsConfirmationToOverwrite(): void
    {
        $shop = $this->site();
        $db = $this->database($shop);
        $run = $this->succeededRun($this->plan($this->destination(), sites: [$shop], databases: [$db]));

        Livewire::test(RunsTable::class)
            ->callTableAction('overwrite', $run, ['part' => 'db-s_shop_main', 'database' => 's_shop_main'])
            ->assertHasTableActionErrors(['current_password']);
        Livewire::test(RunsTable::class)
            ->callTableAction('overwrite', $run, ['part' => 'db-s_shop_main', 'database' => 's_shop_main', 'current_password' => 'not the password'])
            ->assertHasTableActionErrors(['current_password']);
        $this->assertSame([], $this->submitted('backup.restore'));

        Livewire::test(RunsTable::class)
            ->callTableAction('overwrite', $run, ['part' => 'db-s_shop_main', 'database' => 's_shop_main', 'current_password' => self::PASSWORD])
            ->assertHasNoTableActionErrors()
            ->assertNotified(__('zimam.backups.restore.submitted'));

        $this->assertSame([[
            'plan' => 'nightly', 'backup' => '20261123T020000Z', 'part' => 'db-s_shop_main', 'site' => 'shop', 'database' => 's_shop_main', 'overwrite' => true,
        ]], $this->submitted('backup.restore'));
        $job = $this->trackToTheEnd(AgentJob::sole());
        $this->assertSame('site:shop', $job->subject);
        $this->assertTrue($job->related->is($shop));
    }

    public function testRestoreDatabaseIntoANewOne(): void
    {
        $shop = $this->site();
        $run = $this->succeededRun($this->plan($this->destination(), sites: [$shop], databases: [$this->database($shop)]));

        Livewire::test(RunsTable::class)
            ->callTableAction('restore', $run, ['part' => 'db-s_shop_main', 'suffix' => 'restored'])
            ->assertHasNoTableActionErrors();

        $this->assertSame([[
            'plan' => 'nightly', 'backup' => '20261123T020000Z', 'part' => 'db-s_shop_main', 'site' => 'shop', 'database' => 's_shop_restored',
        ]], $this->submitted('backup.restore'));
        $this->trackToTheEnd(AgentJob::sole());
        // The outcome syncs MySQL, so the new database shows up.
        $this->assertSame(Database::ACTIVE, Database::where('name', 's_shop_restored')->sole()->status);
    }

    public function testRestoreFilesGoesToTheRestoreFolderAndTheTabShowsSkippedLinks(): void
    {
        $shop = $this->site();
        $run = $this->succeededRun($this->plan($this->destination(), sites: [$shop]));
        $this->agent->scriptJob('backup.restore', ['running', 'succeeded'], result: [
            'site' => 'shop', 'part' => 'files-shop', 'folder' => '/home/s_shop/restores/20261123T020000Z', 'skipped_links' => ['site/shared/public/storage'],
        ]);

        Livewire::test(RunsTable::class)
            ->callTableAction('restore', $run, ['part' => 'files-shop'])
            ->assertHasNoTableActionErrors();

        $this->assertSame([['plan' => 'nightly', 'backup' => '20261123T020000Z', 'part' => 'files-shop', 'site' => 'shop']], $this->submitted('backup.restore'));
        $this->trackToTheEnd(AgentJob::sole());
        Livewire::test(BackupsTab::class, ['site' => $shop])
            ->assertSee(['nightly', '/home/s_shop/restores/20261123T020000Z', 'site/shared/public/storage']);
    }

    /** A failed run's backup holds the parts that didn't fail: those are offered, and nothing while it runs. */
    public function testAFailedRunOffersThePartsItKept(): void
    {
        $shop = $this->site();
        $plan = $this->plan($this->destination(), sites: [$shop, $this->site('blog')], databases: [$this->database($shop)]);
        $partial = $this->succeededRun($plan);
        $partial->update(['status' => BackupRun::FAILED, 'error' => '1 of 4 parts failed: files-blog. The rest was backed up.']);
        $empty = $plan->runs()->create(['backup_id' => '20261122T020000Z', 'trigger' => 'timer', 'status' => BackupRun::FAILED, 'parts' => [], 'started_at' => now()]);
        $running = $plan->runs()->create(['backup_id' => '20261124T020000Z', 'trigger' => 'timer', 'status' => BackupRun::RUNNING, 'parts' => self::PARTS, 'started_at' => now()]);

        $table = Livewire::test(RunsTable::class)->assertSee('1 of 4 parts failed: files-blog.');
        foreach (['restore', 'overwrite', 'restorePanel'] as $action) {
            $table->assertTableActionVisible($action, $partial)
                ->assertTableActionHidden($action, $empty)
                ->assertTableActionHidden($action, $running);
        }
        $table->callTableAction('restore', $partial, ['part' => 'files-blog'])->assertHasTableActionErrors(['part']);
        Livewire::test(RunsTable::class)->callTableAction('restore', $partial, ['part' => 'files-shop'])->assertHasNoTableActionErrors();

        $this->assertSame([['plan' => 'nightly', 'backup' => '20261123T020000Z', 'part' => 'files-shop', 'site' => 'shop']], $this->submitted('backup.restore'));
    }

    public function testThePanelPartIsNotOffered(): void
    {
        $shop = $this->site();
        $run = $this->succeededRun($this->plan($this->destination(), sites: [$shop]));

        Livewire::test(RunsTable::class)
            ->callTableAction('restore', $run, ['part' => 'panel'])
            ->assertHasTableActionErrors(['part']);
        $this->assertSame([], $this->submitted('backup.restore'));
    }

    public function testSiteTabListsItsPlansAndRuns(): void
    {
        $shop = $this->site();
        $other = $this->site('blog');
        $plan = $this->plan($this->destination(), sites: [$shop]);
        $this->plan(BackupDestination::sole(), 'blogs', sites: [$other]);
        $this->succeededRun($plan);

        Livewire::test(BackupsTab::class, ['site' => $shop])
            ->assertSee('nightly')
            ->assertDontSee('blogs');
    }

    /** A failed restore says so in words and gives its reason; one that runs is dashed. */
    public function testSiteTabStatesWhatEachRestoreDid(): void
    {
        $shop = $this->site();
        foreach ([[AgentJob::FAILED, 'The backup is no longer on the destination.'], [AgentJob::RUNNING, null]] as [$status, $error]) {
            AgentJob::forceCreate([
                'command' => 'backup.restore', 'status' => $status, 'error_message' => $error,
                'params' => ['plan' => 'nightly', 'backup' => '20261123T020000Z', 'part' => 'files-shop'],
                'related_type' => $shop->getMorphClass(), 'related_id' => $shop->id,
            ]);
        }

        $html = Livewire::test(BackupsTab::class, ['site' => $shop])
            ->assertSeeHtml('<span class="zimam-word zimam-word-critical">'.__('zimam.jobs.status.failed').'</span>')
            ->assertSee('The backup is no longer on the destination.')
            ->html();
        $this->assertSame(1, substr_count($html, 'zimam-pending'));
    }

    /**
     * VACUUM INTO can't run inside the test's transaction, so this runs it
     * against a file database of its own, as the panel's is on a server.
     */
    public function testSnapshotDbProducesConsistentCopy(): void
    {
        $dir = sys_get_temp_dir().'/zimam-snapshot-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $source = "{$dir}/panel.sqlite";
        $path = "{$dir}/copy.sqlite";
        touch($source);
        config(['database.connections.snapshot' => ['driver' => 'sqlite', 'database' => $source, 'prefix' => '', 'foreign_key_constraints' => true]]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('snapshot');
        try {
            DB::statement('PRAGMA journal_mode = WAL');
            DB::statement('CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT)');
            DB::table('sites')->insert([['name' => 'shop'], ['name' => 'blog']]);

            $this->artisan('zimam:snapshot-db', ['path' => $path])->assertSuccessful();

            $copy = new \PDO('sqlite:'.$path);
            $this->assertSame('ok', $copy->query('PRAGMA integrity_check')->fetchColumn());
            $this->assertSame(['shop', 'blog'], $copy->query('SELECT name FROM sites ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
            $copy = null;

            // It never writes over a file, nor to a relative path.
            $this->artisan('zimam:snapshot-db', ['path' => $path])->assertFailed();
            $this->artisan('zimam:snapshot-db', ['path' => 'relative.sqlite'])->assertFailed();
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('snapshot');
            array_map('unlink', glob("{$dir}/*"));
            rmdir($dir);
        }
    }
}
