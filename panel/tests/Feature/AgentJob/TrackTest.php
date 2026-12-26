<?php

namespace Tests\Feature\AgentJob;

use App\Actions\SubmitAgentCommand;
use App\Agent\AgentClient;
use App\Agent\AgentJobStatus;
use App\Agent\Commands\E2eSleep;
use App\Agent\Commands\ZimamRollback;
use App\Agent\Exceptions\AgentInternal;
use App\Agent\Exceptions\AgentNotFound;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\FakeAgentClient;
use App\Agent\JobOutcomes;
use App\Jobs\SubmitAgentJob;
use App\Jobs\TrackAgentJob;
use App\Models\AgentJob;
use App\Models\Deployment;
use App\Models\NotificationChannel;
use App\Models\NotificationState;
use App\Models\Site;
use App\Models\User;
use App\Notifications\PanelEvent;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** TrackAgentJob polls job.status and never holds a worker (design §7.4). */
final class TrackTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgentClient $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = new FakeAgentClient;
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
        Queue::fake();
    }

    public function testReleasesEvery3SecondsWhileRunning(): void
    {
        $this->agent->scriptJob('e2e.sleep', ['queued', 'running', 'running', 'succeeded']);
        $job = $this->submit();

        $this->track($job)->assertReleased(3);
        $this->assertSame(AgentJob::QUEUED, $job->refresh()->status);
        $this->assertNull($job->started_at);

        $this->track($job)->assertReleased(3);
        $this->assertSame(AgentJob::RUNNING, $job->refresh()->status);
        $this->assertNotNull($job->started_at);

        $this->track($job)->assertReleased(3);
        $this->track($job)->assertNotReleased();
        $this->assertSame(AgentJob::SUCCEEDED, $job->refresh()->status);
    }

    /** Measured from when the agent accepted the job, which may come after minutes of waiting. */
    public function testRetryUntilIsRuntimePlus10Minutes(): void
    {
        $this->freezeSecond();
        $job = $this->submit();
        $job->forceFill(['created_at' => now()->subMinutes(14)])->save();

        $this->assertEquals(now()->addSeconds(180)->addMinutes(10), (new TrackAgentJob($job))->retryUntil());
    }

    public function testNeverCallsFollow(): void
    {
        $this->agent->scriptJob('e2e.sleep', ['running', 'running', 'running', 'succeeded']);
        $job = $this->submit();

        for ($i = 0; $i < 10 && ! $job->refresh()->isFinished(); $i++) {
            $this->track($job);
        }

        $this->assertSame(AgentJob::SUCCEEDED, $job->status);
        $this->assertNotContains('follow', array_column($this->agent->calls(), 'method'));
    }

    public function testAppliesOutcome(): void
    {
        $applied = [];
        app(JobOutcomes::class)->register('e2e.sleep', function (AgentJob $job, AgentJobStatus $status) use (&$applied): void {
            $applied[] = [$job->id, $status->status, $job->status];
        });

        $this->agent->scriptJob('e2e.sleep', ['running', 'succeeded'], result: ['slept' => 5]);
        $ok = $this->submit('blog');
        $this->track($ok);
        $this->track($ok);

        $ok->refresh();
        $this->assertSame(AgentJob::SUCCEEDED, $ok->status);
        $this->assertSame(['slept' => 5], $ok->result);
        $this->assertNotNull($ok->started_at);
        $this->assertNotNull($ok->finished_at);
        $this->assertNull($ok->error_code);

        $this->agent->scriptJob('e2e.sleep', ['running', 'failed'], errorCode: 'internal', message: 'nginx -t failed');
        $failed = $this->submit('shop');
        $this->track($failed);
        $this->track($failed);

        $failed->refresh();
        $this->assertSame(AgentJob::FAILED, $failed->status);
        $this->assertSame('internal', $failed->error_code);
        $this->assertSame('nginx -t failed', $failed->error_message);
        $this->assertSame([[$ok->id, 'succeeded', 'succeeded'], [$failed->id, 'failed', 'failed']], $applied);
    }

    public function testUnavailableReleases(): void
    {
        $job = $this->submit();
        $this->agent->respond('job.status', new AgentUnavailable('connect: connection refused'));

        $this->track($job)->assertReleased(3);
        $this->assertSame(AgentJob::QUEUED, $job->refresh()->status);
    }

    /** The agent that an upgrade or rollback stops answers the status call it was serving with `internal`. */
    public function testInternalErrorDuringARollbackReleases(): void
    {
        $job = app(SubmitAgentCommand::class)->run(new ZimamRollback);
        $this->agent->respond('job.status', new AgentInternal('Internal error'));

        $this->track($job)->assertReleased(3);
        $this->assertSame(AgentJob::QUEUED, $job->refresh()->status);
    }

    public function testInternalErrorMarksOtherJobsFailed(): void
    {
        $job = $this->submit();
        $this->agent->respond('job.status', new AgentInternal('Internal error'));

        $this->track($job)->assertNotReleased();
        $this->assertSame(AgentJob::FAILED, $job->refresh()->status);
    }

    public function testUnknownJobMarksFailed(): void
    {
        $job = $this->submit();
        $this->agent->respond('job.status', new AgentNotFound("No job {$job->agent_job_id}"));

        $this->track($job)->assertNotReleased();

        $this->assertSame(AgentJob::FAILED, $job->refresh()->status);
        // `not_found` is a job's own answer, such as a deploy's for a branch that isn't there.
        $this->assertSame('untracked', $job->error_code);
    }

    /**
     * Each way in which the agent ends a site.repo or site.deploy job as
     * failed (internal/jobs/reconcile.go, run.go and submit.go,
     * internal/deploy/), and the codes that the panel gives.
     *
     * @return iterable<string, array{string, string, bool, 3?: array<string, string>}> code, message, whether nobody heard its end, result
     */
    public static function failures(): iterable
    {
        yield 'its unit is gone' => ['internal', 'unit gone', true];
        yield 'its unit failed' => ['internal', 'failed', true];
        yield 'the runner could not store the end' => ['internal', 'exit-code', true];
        yield 'killed at its time limit' => ['internal', 'timeout', true];
        yield 'killed for its memory' => ['internal', 'oom-kill', true];
        yield 'its unit never came' => ['internal', 'never started', false];
        yield 'its unit was refused' => ['internal', 'starting zimam-job-01JAAAAAAAAAAAAAAAAAAAAAAA: exit status 1', false];
        yield 'a program failed' => ['internal', '/usr/bin/bash exited with code 1', false];
        yield 'a program was killed' => ['internal', '/usr/bin/bash was killed by a signal', false];
        yield 'a step ran out of time' => ['internal', 'context deadline exceeded', false];
        yield 'a panic' => ['internal', 'panic: runtime error', false];
        yield 'after its release went live' => ['internal', 'release 20261201020000-aaaaaaa is live, but pruning old releases failed', false, ['release' => '20261201020000-aaaaaaa']];
        yield 'no such branch' => ['not_found', "Branch main isn't in octo/shop.", false];
        yield 'no such site' => ['not_found', "Site shop doesn't exist.", false];
        yield 'a commit of another branch' => ['validation_failed', "Commit aaaaaaa isn't on the branch main.", false];
        yield 'no repository' => ['conflict', 'Site shop has no repository to deploy from; connect one first.', false];
        yield 'an older commit' => ['conflict', "Commit aaaaaaa is older than the live release's commit bbbbbbb", false];
        yield 'the same release twice' => ['conflict', 'Release 20261201020000-aaaaaaa already exists', false];
        yield 'no public folder' => ['conflict', 'The release has no public/ folder.', false];
        yield 'the panel: no answer to the submit' => [AgentJob::LOST, 'x', true];
        yield 'the panel: no longer followed' => ['untracked', 'x', true];
    }

    /** @param  array<string, string>|null  $result */
    #[DataProvider('failures')]
    public function testWhichFailuresNobodyHeard(string $code, string $message, bool $unheard, ?array $result = null): void
    {
        $job = new AgentJob(['command' => 'site.deploy', 'status' => AgentJob::FAILED, 'error_code' => $code, 'error_message' => $message, 'result' => $result]);

        $this->assertSame($unheard, $job->unheard());
    }

    /** A failing outcome handler leaves the row unfinished, so the next try applies the whole outcome. */
    public function testFailedHandlerLeavesTheJobUnfinished(): void
    {
        app(JobOutcomes::class)->register('e2e.sleep', fn () => throw new RuntimeException('the site row is missing'));
        $this->agent->scriptJob('e2e.sleep', ['succeeded']);
        $job = $this->submit();

        try {
            $this->track($job);
            $this->fail('the handler error was swallowed');
        } catch (RuntimeException $e) {
            $this->assertSame('the site row is missing', $e->getMessage());
        }

        $this->assertSame(AgentJob::QUEUED, $job->refresh()->status);
        $this->assertNull($job->finished_at);
    }

    /** Past retryUntil the outcome is unknown; the row says so rather than staying "running". */
    public function testGivingUpMarksTheJobUntracked(): void
    {
        $this->agent->scriptJob('e2e.sleep', ['running']);
        $job = $this->submit();
        $this->track($job);

        (new TrackAgentJob($job))->failed(new MaxAttemptsExceededException('too many'));

        $job->refresh();
        $this->assertSame(AgentJob::FAILED, $job->status);
        $this->assertSame('untracked', $job->error_code);
        $this->assertSame(__('zimam.jobs.untracked'), $job->error_message);
        $this->assertNotNull($job->finished_at);
    }

    /** A request that waited for its job and TrackAgentJob may both hear how it ended. */
    public function testApplyingAnOutcomeTwiceChangesNothingMore(): void
    {
        Notification::fake();
        $channel = NotificationChannel::create(['type' => NotificationChannel::SLACK, 'name' => 'ops', 'enabled' => true, 'settings' => ['webhook_url' => 'https://hooks.slack.com/x'], 'events' => ['deploy', 'job_failed']]);
        $site = Site::create(['name' => 'shop', 'domain' => 'shop.example.com', 'type' => Site::PHP, 'php_version' => '8.5', 'status' => Site::ACTIVE]);
        $job = AgentJob::forceCreate(['agent_job_id' => '01JAAAAAAAAAAAAAAAAAAAAAAA', 'command' => 'site.deploy', 'status' => AgentJob::RUNNING, 'params' => [], 'related_type' => $site->getMorphClass(), 'related_id' => $site->id]);
        $deployment = $site->deployments()->create(['agent_job_id' => $job->id, 'trigger' => Deployment::MANUAL, 'status' => Deployment::RUNNING]);
        $stale = AgentJob::findOrFail($job->id);

        app(JobOutcomes::class)->apply($job, $this->outcome($job, ['release' => '20261201T020000Z', 'commit' => 'aaaaaaa']));
        $this->assertSame('20261201T020000Z', $deployment->refresh()->release);
        $before = [$job->refresh()->getAttributes(), $deployment->getAttributes()];
        $this->travel(5)->minutes();
        NotificationState::query()->delete(); // or its debounce would hide a second message
        $this->agent->respond('job.status', ['job' => $job->agent_job_id, 'command' => 'site.deploy', 'subject' => 'site:shop', 'status' => 'succeeded', 'result' => ['release' => 'late', 'commit' => 'bbbbbbb']]);
        $track = (new TrackAgentJob($stale))->withFakeQueueInteractions();
        app()->call([$track, 'handle']);
        app(JobOutcomes::class)->apply($stale, $this->outcome($stale, ['release' => 'late']));

        $this->assertSame($before, [$job->refresh()->getAttributes(), $deployment->refresh()->getAttributes()]);
        $this->assertSame(AgentJob::SUCCEEDED, $stale->status);
        Notification::assertSentToTimes($channel, PanelEvent::class, 1);
    }

    public function testALateRunningAnswerDoesNotReopenAJob(): void
    {
        $applied = 0;
        app(JobOutcomes::class)->register('e2e.sleep', function () use (&$applied): void {
            $applied++;
        });
        $job = $this->submit();
        $stale = AgentJob::findOrFail($job->id);
        app(JobOutcomes::class)->apply($job, $this->outcome($job));

        $stale->markRunning($this->outcome($stale, status: 'running'));

        $this->assertSame(AgentJob::SUCCEEDED, $job->refresh()->status);
        $this->assertSame(AgentJob::SUCCEEDED, $stale->status);
        $this->assertSame(1, $applied);
    }

    /** The outcome is stored first, so the try that finds the job ended is the one that still can tell. */
    public function testANoticeThatFailedIsSentByTheNextTry(): void
    {
        Notification::fake();
        $channel = NotificationChannel::create(['type' => NotificationChannel::SLACK, 'name' => 'ops', 'enabled' => true, 'settings' => ['webhook_url' => 'https://hooks.slack.com/x'], 'events' => ['job_failed']]);
        $this->agent->scriptJob('e2e.sleep', ['failed'], errorCode: 'internal', message: 'no luck');
        $job = $this->submit();
        $locked = true;
        NotificationState::saving(function () use (&$locked): void {
            if ($locked) {
                $locked = false;
                throw new RuntimeException('database is locked');
            }
        });

        rescue(fn () => $this->track($job), report: false);
        $this->assertSame(AgentJob::FAILED, $job->refresh()->status);
        Notification::assertNothingSent();

        $this->track($job);
        $this->track($job);

        Notification::assertSentToTimes($channel, PanelEvent::class, 1);
    }

    /** @return iterable<string, array{Closure(AgentJob): mixed}> */
    public static function lastTries(): iterable
    {
        yield 'followed for too long' => [fn (AgentJob $job) => (new TrackAgentJob($job))->failed(null)];
        yield 'busy for too long' => [fn (AgentJob $job) => (new SubmitAgentJob($job, new E2eSleep(5, 'blog')))->failed(null)];
    }

    /** No further try comes by itself after the last one. */
    #[DataProvider('lastTries')]
    public function testANoticeThatFailedAtTheLastTryIsSentToo(Closure $giveUp): void
    {
        Notification::fake();
        $channel = NotificationChannel::create(['type' => NotificationChannel::SLACK, 'name' => 'ops', 'enabled' => true, 'settings' => ['webhook_url' => 'https://hooks.slack.com/x'], 'events' => ['job_failed']]);
        $job = $this->submit();
        $job->forceFill(['created_at' => now()->subDay(), 'queued_at' => now()->subDay()])->save();
        Queue::fake();
        $locked = true;
        NotificationState::saving(function () use (&$locked): void {
            if ($locked) {
                $locked = false;
                throw new RuntimeException('database is locked');
            }
        });

        rescue(fn () => $giveUp($job), report: false);

        $this->assertSame(AgentJob::FAILED, $job->refresh()->status);
        Notification::assertNothingSent();
        $next = Queue::pushed(TrackAgentJob::class)->sole();
        // The time to follow the job is long over; the time to tell of it isn't.
        $this->assertTrue($next->retryUntil()->isFuture());
        $this->track($job);
        Notification::assertSentToTimes($channel, PanelEvent::class, 1);
    }

    /** The notice and the note of it are one: what is sent is never sent again, and what isn't noted isn't sent. */
    public function testANoticeThatCannotBeSentIsNotNotedAsSent(): void
    {
        $this->agent->scriptJob('e2e.sleep', ['failed'], errorCode: 'internal', message: 'no luck');
        $job = $this->submit();
        NotificationChannel::retrieved(fn () => throw new RuntimeException('database is locked'));
        NotificationChannel::create(['type' => NotificationChannel::SLACK, 'name' => 'ops', 'enabled' => true, 'settings' => ['webhook_url' => 'https://hooks.slack.com/x'], 'events' => ['job_failed']]);

        rescue(fn () => $this->track($job), report: false);

        $this->assertSame(0, NotificationState::count());
    }

    public function testALateFailureDoesNotEither(): void
    {
        Notification::fake();
        $applied = 0;
        app(JobOutcomes::class)->register('e2e.sleep', function () use (&$applied): void {
            $applied++;
        });
        $job = $this->submit();
        $stale = AgentJob::findOrFail($job->id);
        app(JobOutcomes::class)->apply($job, $this->outcome($job));

        app(JobOutcomes::class)->fail($stale, 'untracked', 'too late');

        $this->assertSame([AgentJob::SUCCEEDED, null], [$job->refresh()->status, $job->error_code]);
        $this->assertSame(AgentJob::SUCCEEDED, $stale->status);
        $this->assertSame(1, $applied);
        $this->assertSame(0, NotificationState::count());
    }

    /** @param array<string, mixed>|null $result */
    private function outcome(AgentJob $job, ?array $result = null, string $status = 'succeeded'): AgentJobStatus
    {
        return AgentJobStatus::fromArray(['job' => $job->agent_job_id, 'command' => $job->command, 'subject' => (string) $job->subject, 'status' => $status, 'result' => $result]);
    }

    private function submit(string $subject = 'blog'): AgentJob
    {
        return app(SubmitAgentCommand::class)->run(new E2eSleep(5, $subject));
    }

    private function track(AgentJob $job): TrackAgentJob
    {
        $track = (new TrackAgentJob($job->fresh()))->withFakeQueueInteractions();
        app()->call([$track, 'handle']);

        return $track;
    }
}
