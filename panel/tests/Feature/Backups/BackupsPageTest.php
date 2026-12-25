<?php

namespace Tests\Feature\Backups;

use App\Filament\Pages\Backups;
use App\Filament\Pages\Backups\DestinationsTable;
use App\Filament\Pages\Backups\PlansTable;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use Livewire\Livewire;

/** The Backups page's opening, and which of its buttons is the primary one. */
final class BackupsPageTest extends BackupsTestCase
{
    private function backupRun(BackupPlan $plan, string $status, int $hoursAgo): BackupRun
    {
        $at = now()->subHours($hoursAgo);

        return BackupRun::create(['backup_plan_id' => $plan->id, 'backup_id' => $at->format('Ymd\THis\Z'), 'trigger' => 'timer', 'status' => $status, 'size_bytes' => 0, 'parts' => [], 'started_at' => $at, 'finished_at' => $status === BackupRun::RUNNING ? null : $at]);
    }

    public function testOpeningSaysHowTheBackupsAre(): void
    {
        Livewire::test(Backups::class)->assertSee('No backups are set up yet.');

        $plan = $this->plan($this->destination());
        Livewire::test(Backups::class)->assertSee('No backup has run yet.');

        $this->backupRun($plan, BackupRun::FAILED, 30);
        $this->backupRun($plan, BackupRun::SUCCEEDED, 6);
        Livewire::test(Backups::class)->assertSee('No backup failed in the last day.')->assertSee('The last run, nightly, succeeded');

        $this->backupRun($plan, BackupRun::FAILED, 5);
        Livewire::test(Backups::class)->assertSee('One backup failed in the last day.')->assertSee('The last run, nightly, failed');

        $this->backupRun($plan, BackupRun::FAILED, 4);
        $running = $this->backupRun($plan, BackupRun::RUNNING, 0);
        $this->agent->backupRunRecord(['plan' => 'nightly', 'backup' => $running->backup_id, 'status' => 'running']);
        Livewire::test(Backups::class)->assertSee('Two backups failed in the last day.')->assertSee('nightly is running now.');
    }

    /** One primary button: the next step while backups are being set up, and none after that. */
    public function testOnlyTheNextStepIsPrimary(): void
    {
        $colors = fn (): array => [
            Livewire::test(DestinationsTable::class)->instance()->addAction()->getColor(),
            Livewire::test(PlansTable::class)->instance()->createAction()->getColor(),
        ];
        $this->assertSame([null, 'gray'], $colors());

        $destination = $this->destination();
        $this->assertSame(['gray', null], $colors());

        $this->plan($destination);
        $this->assertSame(['gray', 'gray'], $colors());
    }
}
