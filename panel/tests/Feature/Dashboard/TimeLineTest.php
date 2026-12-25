<?php

namespace Tests\Feature\Dashboard;

use App\Filament\Resources\AgentJobResource;
use App\Filament\Widgets\TimeLine;
use App\Models\AgentJob;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/** The Dashboard's time line: what ended last, what runs or waits now, and what comes next. */
final class TimeLineTest extends DashboardTestCase
{
    public function testFinishedJobsOldestFirst(): void
    {
        $this->job('site.deploy', 'site:oldest', AgentJob::SUCCEEDED, '2026-10-20 01:00');
        $this->job('backup.run', 'backup:nightly', AgentJob::FAILED, '2026-10-30 18:41');
        $this->job('site.deploy', 'site:shop', AgentJob::SUCCEEDED, '2026-11-01 01:22');
        $last = $this->job('php.install', 'php:8.4', AgentJob::CANCELLED, '2026-11-01 03:10');

        Livewire::test(TimeLine::class)
            ->assertSeeInOrder([
                'Backup · nightly', '30 Oct', 'Failed',
                'Deploy · shop', '01:22', 'Succeeded',
                'Install PHP · 8.4', '03:10', 'Cancelled',
                'Now', '03:41', 'Nothing is running.',
            ])
            ->assertDontSee('oldest')
            ->assertSeeHtml('<span class="zimam-word zimam-word-critical">Failed</span>')
            ->assertSeeHtml('href="'.AgentJobResource::getUrl('view', ['record' => $last]).'"')
            ->assertSeeHtml('href="'.AgentJobResource::getUrl('index').'"');
    }

    /** The daily checks submit a job for the server and one for each site: they are one event here. */
    public function testDailyChecksShowOnce(): void
    {
        $this->job('site.deploy', 'site:shop', AgentJob::SUCCEEDED, '2026-11-01 01:22');
        foreach (['server', 'site:api', 'site:blog', 'site:shop'] as $i => $subject) {
            $this->job('security.check', $subject, AgentJob::SUCCEEDED, "2026-11-01 03:3{$i}");
        }

        $html = Livewire::test(TimeLine::class)->assertSeeInOrder(['Deploy · shop', 'Security checks', '03:33'])->html();
        $finished = substr($html, 0, (int) strpos($html, 'zimam-now'));
        $this->assertSame(1, substr_count($finished, 'Security checks'));
    }

    /** A plan's timer runs it without a panel job, so its run stands in; a run from the panel has its job already. */
    public function testTimerBackupsCount(): void
    {
        $plan = $this->plan('daily 04:05');
        foreach ([BackupRun::TIMER => '02:05', BackupRun::PANEL => '02:35'] as $trigger => $time) {
            $plan->runs()->create(['backup_id' => '20261101T0'.$time[1].$time[3].$time[4].'00Z', 'trigger' => $trigger, 'status' => BackupRun::SUCCEEDED, 'parts' => [], 'started_at' => "2026-11-01 {$time}", 'finished_at' => "2026-11-01 {$time}"]);
        }

        Livewire::test(TimeLine::class)->assertSeeInOrder(['Backup · nightly', '02:05', 'Succeeded', 'Now'])->assertDontSee('02:35');
    }

    public function testRunningAndWaitingJobs(): void
    {
        $this->job('site.deploy', 'site:shop', AgentJob::RUNNING, null, ['started_at' => now()->subSeconds(370), 'runtime_max_seconds' => 1800]);
        $waiting = $this->job('cert.issue', null, AgentJob::WAITING, null, ['runtime_max_seconds' => 300]);
        $waiting->related()->associate($this->site('blog')->certificate)->save();

        Livewire::test(TimeLine::class)
            ->assertSeeInOrder(['Now', 'Deploy · shop', '6:10 of 30:00', 'width: 20%', 'Certificate · blog', 'Waiting'], false)
            ->assertDontSee('Nothing is running.');
    }

    public function testManyUnfinishedJobsAreCounted(): void
    {
        foreach (range(1, 8) as $n) {
            $this->job('site.deploy', "site:s{$n}", AgentJob::QUEUED, null);
        }

        Livewire::test(TimeLine::class)->assertSee('s5')->assertDontSee('s6')->assertSee('3 more');
    }

    /** Backups run in the server's zone, the checks at 03:30 UTC; each stands in the panel's zone. */
    public function testWhatComesNext(): void
    {
        $this->agent->respond('system.status', $this->statusWith(['timezone' => 'Asia/Riyadh']));
        $this->plan('daily 07:05');
        $this->site('shop', 6);
        $this->site('api', 48);

        Livewire::test(TimeLine::class)
            ->assertSeeInOrder([
                'Backup · nightly', '04:05',
                'Security checks', '03:30 tomorrow',
                'Certificate for shop.example.com ends', '7 Nov', 'In 6 days',
            ])
            ->assertDontSee('api.example.com');
    }

    /** Nothing is due for a plan that isn't on the server. */
    public function testPlanThatFailedToSaveIsNotDue(): void
    {
        $this->plan('hourly')->update(['status' => BackupPlan::FAILED]);

        Livewire::test(TimeLine::class)->assertDontSee('nightly');
    }

    public function testFirstRunAndAgentDown(): void
    {
        Livewire::test(TimeLine::class)->assertSeeInOrder(['Nothing has run yet.', 'Now', 'Nothing is running.', 'Security checks']);

        $this->agentDown();

        Livewire::test(TimeLine::class)
            ->assertSeeHtml('<s>03:41</s>')
            ->assertSee('The agent isn’t answering.')
            ->assertDontSee('Nothing is running.');
    }

    /** @param array<string, mixed> $with */
    private function job(string $command, ?string $subject, string $status, ?string $finished, array $with = []): AgentJob
    {
        return AgentJob::query()->create($with + ['params' => [], 'command' => $command, 'subject' => $subject, 'status' => $status, 'finished_at' => $finished === null ? null : Carbon::parse($finished, 'UTC')]);
    }

    private function plan(string $schedule): BackupPlan
    {
        $destination = BackupDestination::query()->create(['key' => 'offsite', 'type' => BackupDestination::S3, 'settings' => [], 'status' => BackupDestination::ACTIVE]);

        return BackupPlan::query()->create(['key' => 'nightly', 'backup_destination_id' => $destination->id, 'schedule' => $schedule, 'retention' => ['keep_last' => 7], 'status' => BackupPlan::ACTIVE]);
    }
}
