<?php

namespace App\Jobs;

use App\Agent\AgentClient;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\JobOutcomes;
use App\Models\AgentJob;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Polls job.status every 3 seconds until the job ends (§7.4). */
final class TrackAgentJob implements ShouldQueue
{
    use Queueable;

    /** A bug in an outcome handler fails the job instead of retrying it every 3 s until retryUntil. */
    public int $maxExceptions = 3;

    /** Jobs that restart the agent and the panel while they run (R07-D7, D9). */
    public const RESTARTING = ['zimam.upgrade', 'zimam.rollback'];

    public function __construct(public AgentJob $agentJob) {}

    public function handle(AgentClient $agent, JobOutcomes $outcomes): void
    {
        if ($this->agentJob->isFinished()) {
            // Ended before this try: whoever stored the outcome may have failed right after, at telling the owner.
            $outcomes->tell($this->agentJob);

            return;
        }
        try {
            $status = $agent->status($this->agentJob->agent_job_id);
        } catch (AgentUnavailable) {
            $this->release(3);

            return;
        } catch (AgentException $e) {
            // An upgrade restarts the agent: a reply cut short without an
            // error code, or `internal` from the agent as it stops, is the
            // restart, not the job's end (Task 1's spike).
            if (in_array($e->agentCode(), [null, 'internal'], true) && in_array($this->agentJob->command, self::RESTARTING, true)) {
                $this->release(3);

                return;
            }
            // not_found: the agent no longer knows the job. Any other code is
            // about this question, not the job's own end, which nobody heard.
            $outcomes->fail($this->agentJob, $e->agentCode() === 'not_found' ? 'not_found' : 'untracked', $e->getMessage());

            return;
        }

        if (! $status->isFinished()) {
            $this->agentJob->markRunning($status);
            $this->release(3);

            return;
        }

        // Never follow(): a long job must not hold a queue worker (§7.4).
        $outcomes->apply($this->agentJob, $status);
    }

    /** From when the agent accepted the job, not when it first met `busy`. One that has ended only needs telling. */
    public function retryUntil(): DateTimeInterface
    {
        if ($this->agentJob->isFinished()) {
            return now()->addMinutes(10);
        }

        return ($this->agentJob->queued_at ?? $this->agentJob->created_at)
            ->copy()
            ->addSeconds($this->agentJob->runtime_max_seconds ?? 0)
            ->addMinutes(10);
    }

    public function backoff(): int
    {
        return 3;
    }

    public function failed(?Throwable $e): void
    {
        if (! $this->agentJob->refresh()->isFinished()) {
            app(JobOutcomes::class)->giveUp($this->agentJob, 'untracked', __('zimam.jobs.untracked'));
        }
    }
}
