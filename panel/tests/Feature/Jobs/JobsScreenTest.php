<?php

namespace Tests\Feature\Jobs;

use App\Agent\AgentClient;
use App\Agent\Commands\E2eSleep;
use App\Agent\Commands\PhpInstall;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\FakeAgentClient;
use App\Filament\Resources\AgentJobResource\Pages\ListAgentJobs;
use App\Filament\Resources\AgentJobResource\Pages\ViewAgentJob;
use App\Filament\Resources\SiteResource\Pages\ViewSite;
use App\Jobs\SubmitAgentJob;
use App\Livewire\SiteJobs;
use App\Models\AgentJob;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** The Jobs screen (§7.3): every job, filters, a job's page and Cancel. */
final class JobsScreenTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgentClient $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->agent = new FakeAgentClient;
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    private function job(string $command, string $status, ?string $agentJobId = null, ?Site $related = null): AgentJob
    {
        $job = new AgentJob(['agent_job_id' => $agentJobId, 'command' => $command, 'subject' => 'server', 'status' => $status, 'params' => ['version' => '8.4']]);
        $job->related()->associate($related);
        $job->save();

        return $job;
    }

    /** A job the fake agent really runs, so cancel has something to stop. */
    private function liveJob(): AgentJob
    {
        $accepted = $this->agent->submit(new E2eSleep(30, 'jobs'));

        return $this->job('e2e.sleep', AgentJob::RUNNING, $accepted->id);
    }

    private static function ulid(): string
    {
        return strtoupper((string) Str::ulid());
    }

    public function testListShowsJobs(): void
    {
        $jobs = [$this->job('php.install', AgentJob::SUCCEEDED), $this->job('site.provision', AgentJob::FAILED)];

        Livewire::test(ListAgentJobs::class)
            ->assertCanSeeTableRecords($jobs)
            ->assertSee(['php.install', 'site.provision', __('zimam.jobs.status.succeeded'), __('zimam.jobs.status.failed')]);
    }

    /** The list opens with what runs now, what waits and what failed lately. */
    public function testListOpensWithWhatRuns(): void
    {
        Livewire::test(ListAgentJobs::class)->assertSeeInOrder(['zimam-opening', 'No job is running.', 'Every change Zimam makes on the server runs as a job'], false);

        $this->job('site.deploy', AgentJob::RUNNING);
        $this->job('php.install', AgentJob::QUEUED);
        $this->job('cert.issue', AgentJob::WAITING);
        $this->job('backup.run', AgentJob::FAILED)->update(['finished_at' => now()->subDays(8)]);
        $this->job('backup.run', AgentJob::FAILED)->update(['finished_at' => now()->subDays(6)]);

        Livewire::test(ListAgentJobs::class)->assertSee(['Two jobs are running.', 'One waits for the server or its site. One failed in the last 7 days.']);
    }

    /** A job is named in words above its command, and a running one shows its time against its limit. */
    public function testListNamesJobsAndTimesThem(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->job('php.install', AgentJob::SUCCEEDED);
        Livewire::test(ListAgentJobs::class)->assertSeeInOrder(['Install PHP', 'php.install'])->assertDontSee('zimam-bar', false);

        $this->job('site.deploy', AgentJob::RUNNING)->update(['started_at' => now()->subSeconds(370), 'runtime_max_seconds' => 1800]);
        Livewire::test(ListAgentJobs::class)->assertSeeInOrder(['Deploy', 'site.deploy', 'Running', '6:10 of 30:00', 'width: 20%'], false);
    }

    public function testFilters(): void
    {
        $install = $this->job('php.install', AgentJob::SUCCEEDED);
        $failed = $this->job('site.provision', AgentJob::FAILED);
        $running = $this->job('site.provision', AgentJob::RUNNING);

        Livewire::test(ListAgentJobs::class)
            ->filterTable('status', AgentJob::FAILED)
            ->assertCanSeeTableRecords([$failed])
            ->assertCanNotSeeTableRecords([$install, $running]);
        Livewire::test(ListAgentJobs::class)
            ->filterTable('command', 'site.provision')
            ->assertCanSeeTableRecords([$failed, $running])
            ->assertCanNotSeeTableRecords([$install])
            ->filterTable('status', AgentJob::CANCELLED)
            ->assertSee('No job matches these filters.');
    }

    public function testViewShowsStatusTimesAndError(): void
    {
        $job = $this->job('site.provision', AgentJob::FAILED);
        $job->update(['error_message' => 'configuration test failed: nginx: [emerg] bogus', 'started_at' => now(), 'finished_at' => now()]);

        Livewire::test(ViewAgentJob::class, ['record' => $job->getRouteKey()])
            ->assertOk()
            ->assertSee(['site.provision', __('zimam.jobs.status.failed'), 'configuration test failed: nginx: [emerg] bogus']);
    }

    /** A job's page opens with its name and how it went, then a failure's error, its log and the details. */
    public function testViewOpensWithTheOutcome(): void
    {
        $this->travelTo('2026-12-25 04:10:00');
        $job = $this->job('site.deploy', AgentJob::WAITING);
        $job->update(['subject' => 'site:shop']);
        $page = fn () => Livewire::test(ViewAgentJob::class, ['record' => $job->getRouteKey()]);

        $page()->assertSeeInOrder(['zimam-opening', 'Deploy · shop', 'Waiting for the server or its site'], false)->assertDontSee('View job');
        $job->update(['status' => AgentJob::RUNNING, 'started_at' => now()->subSeconds(74)]);
        $page()->assertSee('Running since 25 Dec 04:08.');
        $job->update(['status' => AgentJob::SUCCEEDED, 'finished_at' => now()]);
        $page()->assertSee('Succeeded in 1:14, on 25 Dec 04:10.');
        $job->update(['status' => AgentJob::FAILED, 'error_message' => 'composer install failed']);
        $page()->assertSeeInOrder(['Failed after 1:14, on 25 Dec 04:10.', '</header>', 'composer install failed', 'job-log', 'Agent job id'], false);
        $job->update(['status' => AgentJob::CANCELLED, 'error_message' => null]);
        $page()->assertSee('Cancelled after 1:14, on 25 Dec 04:10.');
        $job->update(['started_at' => null, 'error_message' => __('zimam.jobs.cancel.waiting_reason')]);
        $page()->assertSeeInOrder(['zimam-opening', __('zimam.jobs.cancel.waiting_reason'), '</header>'], false);
        $job->update(['status' => AgentJob::FAILED, 'error_message' => 'refused']);
        $page()->assertSee('Failed before it started, on 25 Dec 04:10.');
    }

    public function testCancelSubmits(): void
    {
        $job = $this->liveJob();

        Livewire::test(ViewAgentJob::class, ['record' => $job->getRouteKey()])
            ->assertActionVisible('cancel')
            ->callAction('cancel')
            ->assertNotified(__('zimam.jobs.cancel.done'));

        $cancels = array_values(array_filter($this->agent->calls(), fn (array $c): bool => $c['command'] === 'job.cancel'));
        $this->assertSame([['job' => $job->agent_job_id]], array_column($cancels, 'params'));
    }

    /** The agent's refusal, such as dpkg running, reaches the user as it is. */
    public function testCancelRefusalShown(): void
    {
        $job = $this->liveJob();
        $message = "Job {$job->agent_job_id} is installing or removing packages.";
        $this->agent->respond('job.cancel', new AgentConflict($message));

        Livewire::test(ViewAgentJob::class, ['record' => $job->getRouteKey()])
            ->callAction('cancel')
            ->assertNotified($message);
    }

    public function testCancelHiddenWhenFinished(): void
    {
        foreach ([AgentJob::SUCCEEDED, AgentJob::FAILED, AgentJob::CANCELLED, AgentJob::WAITING] as $status) {
            $job = $this->job('php.install', $status, $status === AgentJob::WAITING ? null : self::ulid());
            Livewire::test(ViewAgentJob::class, ['record' => $job->getRouteKey()])->assertActionHidden('cancel');
        }
        $queued = $this->job('php.install', AgentJob::QUEUED, self::ulid());
        Livewire::test(ViewAgentJob::class, ['record' => $queued->getRouteKey()])->assertActionVisible('cancel');
    }

    /**
     * A job that waits after `busy` can be cancelled. It is only the
     * panel's so far, so nothing is asked of the agent, and its queued retry
     * finds it finished and submits nothing.
     */
    public function testWaitingJobCanBeCancelled(): void
    {
        $job = $this->job('php.install', AgentJob::WAITING, null);

        Livewire::test(ViewAgentJob::class, ['record' => $job->getRouteKey()])
            ->assertActionVisible('cancelWaiting')
            ->callAction('cancelWaiting')
            ->assertNotified(__('zimam.jobs.cancel.done'));

        $job->refresh();
        $this->assertSame(AgentJob::CANCELLED, $job->status);
        $this->assertSame(__('zimam.jobs.cancel.waiting_reason'), $job->error_message);
        $this->assertNotNull($job->finished_at);

        $calls = count($this->agent->calls());
        $retry = (new SubmitAgentJob($job, new PhpInstall('8.4')))->withFakeQueueInteractions();
        app()->call([$retry, 'handle']);
        $this->assertCount($calls, $this->agent->calls());
        $this->assertSame(AgentJob::CANCELLED, $job->refresh()->status);

        // Once the agent has the job, only the agent's Cancel applies.
        foreach ([AgentJob::QUEUED, AgentJob::RUNNING, AgentJob::SUCCEEDED, AgentJob::CANCELLED] as $status) {
            $other = $this->job('php.install', $status, self::ulid());
            Livewire::test(ViewAgentJob::class, ['record' => $other->getRouteKey()])->assertActionHidden('cancelWaiting');
        }
    }

    public function testCancelPausedWhileAgentUnreachable(): void
    {
        $job = $this->liveJob();
        $this->agent->respond('agent.version', new AgentUnavailable('connect: no such file'));

        Livewire::test(ViewAgentJob::class, ['record' => $job->getRouteKey()])->assertActionDisabled('cancel');
    }

    public function testSiteJobsTab(): void
    {
        $site = Site::create(['name' => 'shop', 'type' => 'static', 'status' => Site::ACTIVE]);
        $site->domains()->create(['hostname' => 'shop.example.com', 'is_primary' => true]);
        $other = Site::create(['name' => 'blog', 'type' => 'static', 'status' => Site::ACTIVE]);
        $mine = $this->job('site.provision', AgentJob::SUCCEEDED, null, $site);
        $theirs = $this->job('site.provision', AgentJob::SUCCEEDED, null, $other);
        $server = $this->job('php.install', AgentJob::SUCCEEDED);

        Livewire::test(SiteJobs::class, ['site' => $site])
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs, $server])
            // Every row would name the site whose page this is.
            ->assertTableColumnHidden('subject');
        Livewire::test(ListAgentJobs::class)->assertTableColumnVisible('subject');
        Livewire::test(ViewSite::class, ['record' => $site->getRouteKey()])
            ->assertSeeLivewire(SiteJobs::class);
    }
}
