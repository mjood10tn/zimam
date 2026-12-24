<?php

namespace Tests\Feature\Backups;

use App\Actions\SyncBackupList;
use App\Agent\Exceptions\AgentInternal;
use App\Agent\Exceptions\AgentUnavailable;
use App\Filament\Pages\Backups\RunsTable;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Livewire\Livewire;

/** The daily sync of backup_runs with the destination: a backup stays restorable while it exists. */
final class SyncBackupListTest extends BackupsTestCase
{
    private const PARTS = [['part' => 'files-shop', 'bytes' => 2048, 'sha256' => 'aa'], ['part' => 'db-s_shop_main', 'bytes' => 1024, 'sha256' => 'bb']];

    private function id(int $daysAgo, string $time = '020000'): string
    {
        return now()->utc()->subDays($daysAgo)->format('Ymd')."T{$time}Z";
    }

    /** A run row as the minute sync made it. */
    private function row(BackupPlan $plan, string $backup, string $status = BackupRun::SUCCEEDED): BackupRun
    {
        $at = CarbonImmutable::createFromFormat(BackupRun::ID_FORMAT, $backup, 'UTC');

        return $plan->runs()->create([
            'backup_id' => $backup, 'trigger' => BackupRun::TIMER, 'status' => $status, 'size_bytes' => 3072,
            'parts' => self::PARTS, 'started_at' => $at, 'finished_at' => $status === BackupRun::RUNNING ? null : $at,
        ]);
    }

    /** A backup on the destination, as backup.list reports it. */
    private function onDestination(string $plan, string $backup, string $status = 'succeeded'): void
    {
        $this->agent->backupRunRecord(['plan' => $plan, 'backup' => $backup, 'parts' => self::PARTS, 'status' => $status]);
    }

    private function sync(): void
    {
        $this->agent->respond('backup.runs', ['runs' => []]);
        $this->artisan('zimam:sync-backup-lists')->assertSuccessful();
        $this->artisan('zimam:prune-history')->assertSuccessful();
    }

    /** @return list<string> */
    private function backups(BackupPlan $plan): array
    {
        return $plan->runs()->orderBy('backup_id')->pluck('backup_id')->all();
    }

    public function testOldRunsStayWhileTheirBackupExists(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $old = $this->id(60);
        $this->row($plan, $old);
        $this->onDestination('nightly', $old);

        $this->sync();

        $this->assertSame([$old], $this->backups($plan));
    }

    public function testRunsGoWithTheirBackup(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $gone = $this->id(60);
        $young = $this->id(2);
        $this->row($plan, $gone);
        $this->row($plan, $young);
        $this->onDestination('nightly', $young);

        $this->sync();

        $this->assertSame([$young], $this->backups($plan));
    }

    public function testAnEmptyListDeletesNothing(): void
    {
        // The agent answers an empty list, not an error, for a folder or bucket
        // that is missing (a volume that isn't mounted). Retention keeps at least
        // one backup, so an empty list is never its work.
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $old = $this->id(60);
        $this->row($plan, $old);

        $this->sync();

        $this->assertSame([$old], $this->backups($plan));
    }

    public function testMissingRunsComeBack(): void
    {
        NotificationFacade::fake();
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $missing = $this->id(60);
        $this->row($plan, $this->id(1));
        $this->onDestination('nightly', $missing);

        $this->sync();

        $run = $plan->runs()->where('backup_id', $missing)->sole();
        $this->assertSame(BackupRun::SUCCEEDED, $run->status);
        $this->assertSame(BackupRun::UNKNOWN, $run->trigger);
        $this->assertSame(3072, $run->size_bytes);
        $this->assertSame(self::PARTS, $run->parts);
        $this->assertNotNull($run->started_at);
        $this->assertNotNull($run->finished_at);
        $this->assertNotNull($run->notified_at);
        NotificationFacade::assertNothingSent();
        $this->assertSame(2, BackupRun::count());
        // A second sync changes nothing.
        $this->sync();
        $this->assertSame(2, BackupRun::count());
    }

    public function testExistingRowsAreNeverOverwritten(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $id = $this->id(3);
        $row = $this->row($plan, $id);
        $row->update(['trigger' => BackupRun::PANEL]);
        $this->onDestination('nightly', $id);

        $this->sync();

        $this->assertSame(BackupRun::PANEL, $row->fresh()->trigger);
    }

    public function testUnreadableListDeletesNothing(): void
    {
        $destination = $this->destination();
        $one = $this->plan($destination, 'nightly', sites: [$this->site()]);
        $two = $this->plan($destination, 'weekly');
        $this->row($one, $this->id(60));
        $this->row($two, $this->id(60));
        $this->row($one, $this->id(1));
        $this->row($two, $this->id(1));
        $listed = fn () => $this->listing($this->id(70), $this->id(60));
        $failures = [new AgentUnavailable('timed out'), new AgentInternal('rclone failed'), ['backups' => 'nope'], ['backups' => [['backup' => 'bad']]]];

        foreach ($failures as $failure) {
            $this->agent->respond('backup.list', fn ($command) => $command->params()['plan'] === 'nightly'
                ? ($failure instanceof \Throwable ? throw $failure : $failure)
                : $listed());
            $this->sync();

            $this->assertSame([$this->id(60), $this->id(1)], $this->backups($one), 'nightly keeps its rows');
        }
        // The other plan still synced: its listed older backup was imported.
        $this->assertSame([$this->id(70), $this->id(60), $this->id(1)], $this->backups($two));
    }

    /** A failed run can leave a backup with the parts that didn't fail: its row goes with that backup too. */
    public function testAFailedRunWithABackupStaysWhileItExists(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $partial = $this->row($plan, $this->id(60), BackupRun::FAILED);
        $partial->update(['error' => '1 of 3 parts failed: files-blog. The rest was backed up.']);
        $this->onDestination('nightly', $this->id(60), 'failed');
        $this->row($plan, $this->id(61), BackupRun::FAILED);
        $this->row($plan, $this->id(1));
        $this->onDestination('nightly', $this->id(1));

        $this->sync();

        $this->assertSame([$this->id(60), $this->id(1)], $this->backups($plan));
        $this->assertSame([BackupRun::FAILED, $partial->error], [$partial->fresh()->status, $partial->fresh()->error]);
    }

    public function testFailedRunsStillExpire(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $this->row($plan, $this->id(60), BackupRun::FAILED)->update(['parts' => []]);
        $this->row($plan, $this->id(61, '030000'), BackupRun::RUNNING);
        $this->row($plan, $this->id(1));
        $this->artisan('zimam:prune-history')->assertSuccessful();

        $this->assertSame([$this->id(61, '030000'), $this->id(1)], $this->backups($plan));
        $this->row($plan, $this->id(90));
        $this->artisan('zimam:prune-history')->assertSuccessful();
        $this->assertContains($this->id(90), $this->backups($plan));
    }

    /** A listing of these backups, as backup.list answers it. */
    private function listing(string ...$ids): array
    {
        return ['backups' => array_map(fn (string $b): array => ['backup' => $b, 'started_at' => now()->toIso8601String(), 'finished_at' => now()->toIso8601String(), 'parts' => self::PARTS], $ids)];
    }

    public function testAnEmptyTableGetsItsOldBackupsBack(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $this->agent->respond('backup.runs', ['runs' => []]);
        $this->agent->respond('backup.list', $this->listing($this->id(60), $this->id(20)));

        $this->artisan('zimam:sync-backup-lists')->assertSuccessful();

        $this->assertSame([$this->id(60), $this->id(20)], $this->backups($plan));
    }

    public function testABackupNewerThanEveryRowButOlderThanADayIsImportedAndLaterRunsAreStillRead(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $this->row($plan, $this->id(5));
        $this->agent->respond('backup.runs', ['runs' => []]);
        $this->agent->respond('backup.list', $this->listing($this->id(3)));

        $this->artisan('zimam:sync-backup-lists')->assertSuccessful();

        $this->assertSame(BackupRun::UNKNOWN, $plan->runs()->where('backup_id', $this->id(3))->sole()->trigger);

        // A failed run that started after it: the minute sync still reads and announces it.
        NotificationFacade::fake();
        $this->agent->respond('backup.runs');
        $this->agent->backupRunRecord(['plan' => 'nightly', 'backup' => $this->id(2), 'status' => 'failed', 'error' => 'boom']);
        $this->artisan('zimam:sync-backup-runs')->assertSuccessful();

        $failed = $plan->runs()->where('backup_id', $this->id(2))->sole();
        $this->assertSame([BackupRun::FAILED, BackupRun::TIMER, 'boom'], [$failed->status, $failed->trigger, $failed->error]);
        $this->assertNotNull($failed->notified_at);
    }

    public function testABackupYoungerThanADayIsLeftToTheMinuteSync(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $this->agent->respond('backup.runs', ['runs' => []]);
        $this->agent->respond('backup.list', $this->listing(now()->utc()->subHours(2)->format(BackupRun::ID_FORMAT)));

        $this->artisan('zimam:sync-backup-lists')->assertSuccessful();

        $this->assertSame([], $this->backups($plan));
    }

    public function testARunningRowIsNeverTouched(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $running = $this->row($plan, $this->id(60), BackupRun::RUNNING);
        $this->row($plan, $this->id(1));
        // Its manifest is already listed while its record still says running.
        $this->onDestination('nightly', $this->id(60), 'running');
        $this->agent->respond('backup.list', $this->listing($this->id(60), $this->id(1)));

        $this->artisan('zimam:sync-backup-lists')->assertSuccessful();
        $this->artisan('zimam:prune-history')->assertSuccessful();

        $this->assertSame(BackupRun::RUNNING, $running->fresh()->status);
        $this->assertNull($running->fresh()->notified_at);
    }

    /** A run whose record is gone is marked failed, but its backup can be whole: the list says so. */
    public function testAListedBackupReplacesALostRun(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $lost = $this->row($plan, $this->id(60), BackupRun::RUNNING);
        $lost->update(['parts' => [self::PARTS[0]]]);
        $this->agent->respond('backup.runs', ['runs' => []]);
        $this->artisan('zimam:sync-backup-runs')->assertSuccessful();
        $this->assertSame([BackupRun::FAILED, []], [$lost->fresh()->status, $lost->fresh()->parts]);
        $this->agent->respond('backup.list', $this->listing($this->id(60)));

        $this->artisan('zimam:sync-backup-lists')->assertSuccessful();

        $run = $plan->runs()->sole();
        $this->assertSame([BackupRun::SUCCEEDED, null, self::PARTS, 3072], [$run->status, $run->error, $run->parts, $run->size_bytes]);
    }

    /** The agent leaves the oldest backups out of a list that doesn't fit in one answer. */
    public function testALongListDeletesNoRowOlderThanItsOldest(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $this->row($plan, $this->id(90));
        $this->row($plan, $this->id(61, '030000'));
        $this->row($plan, $this->id(61));
        $long = $this->listing($this->id(61), $this->id(60));
        $long['backups'][0]['parts'][0]['part'] = 'files-'.str_repeat('x', 740 * 1024);
        $this->agent->respond('backup.list', $long);

        $this->sync();

        $this->assertSame([$this->id(90), $this->id(61), $this->id(60)], $this->backups($plan));
    }

    public function testABackupMadeWhileTheListIsReadKeepsItsRow(): void
    {
        $plan = $this->plan($this->destination(), sites: [$this->site()]);
        $old = $this->id(60);
        $this->row($plan, $old);
        $made = $this->row($plan, $this->id(0, now()->utc()->format('His')));
        $made->update(['started_at' => now()->subDays(30)]);
        // The row appears after the list was asked for, and is not in its answer.
        $this->agent->respond('backup.list', function () use ($made) {
            $made->forceFill(['created_at' => now()->addSecond()])->saveQuietly();

            return $this->listing($this->id(10));
        });

        app(SyncBackupList::class)->run($plan);

        $this->assertNull($plan->runs()->where('backup_id', $old)->first());
        $this->assertNotNull($plan->runs()->where('backup_id', $made->backup_id)->first());
    }

    public function testRestoreOfferedOnAnOldRunAndTheLogIsGone(): void
    {
        $shop = $this->site();
        $plan = $this->plan($this->destination(), sites: [$shop], databases: [$this->database($shop)]);
        $this->row($plan, $this->id(1));
        $old = $this->id(60);
        $this->onDestination('nightly', $old);
        $this->sync();
        $run = $plan->runs()->where('backup_id', $old)->sole();

        // The log dialog reads the file; its absence is a message, not an error.
        $this->assertNull($run->logTail());
        $this->assertStringContainsString(__('zimam.backups.runs.no_log'), view('filament.backups.run-log', ['log' => $run->logTail()])->render());

        Livewire::test(RunsTable::class)
            ->assertTableActionVisible('restore', $run)
            ->assertSee(__('zimam.backups.runs.trigger.unknown'))
            ->callTableAction('restore', $run, ['part' => 'files-shop'])
            ->assertHasNoTableActionErrors();

        $this->assertSame([['plan' => 'nightly', 'backup' => $old, 'part' => 'files-shop', 'site' => 'shop']], $this->submitted('backup.restore'));
    }
}
