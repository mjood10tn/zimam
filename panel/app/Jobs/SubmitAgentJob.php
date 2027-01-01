<?php

namespace App\Jobs;

use App\Actions\SendAgentCommand;
use App\Agent\AgentClient;
use App\Agent\AgentCommand;
use App\Agent\Commands\JobCancel;
use App\Agent\Commands\SiteDeploy;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\JobOutcomes;
use App\Github\GithubError;
use App\Github\RepositoryAccess;
use App\Mcp\SiteSetup;
use App\Models\AgentJob;
use App\Models\Site;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Throwable;

/**
 * Retries a submit that met `busy`, for up to 15 minutes (D8), or 35 for a
 * deploy. A deploy that GitHub holds up waits the same way. The payload holds
 * the full command, secrets included, so the queue stores it encrypted; never
 * a GitHub token, which each try gets anew. A job that was cancelled or
 * superseded while it waited is dropped.
 */
final class SubmitAgentJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** Seconds before each retry: the first follows the busy answer, the last repeats. */
    public const BACKOFF = [5, 10, 20, 40, 60];

    public const GIVE_UP_MINUTES = 15;

    /**
     * A deploy may run 30 minutes (the agent's limit for site.deploy), and
     * the server runs two jobs at a time, so a push can wait behind one
     * whole deploy and still be deployed.
     */
    public const DEPLOY_GIVE_UP_MINUTES = 35;

    /** An unexpected error fails the job instead of retrying it at once until retryUntil. */
    public int $maxExceptions = 3;

    /** GitHub and the agent may each use up their time in one try. Below the queue's retry_after, or a second try would start beside it. */
    public int $timeout = 85;

    public function __construct(public AgentJob $agentJob, public AgentCommand $command) {}

    public function handle(AgentClient $agent): void
    {
        // Cancelled, or replaced by a newer deploy, while it waited.
        if ($this->agentJob->refresh()->isFinished()) {
            // Or an earlier try ended it, and could not tell the owner.
            app(JobOutcomes::class)->tell($this->agentJob);

            return;
        }
        try {
            $accepted = app(SendAgentCommand::class)->run($this->command, $this->agentJob);
        } catch (GithubError $e) {
            $this->agentJob->waitFor(RepositoryAccess::waiting($e));
            $this->release($this->wait($this->attempts(), $e->retryAt));

            return;
        } catch (AgentBusy|AgentUnavailable $e) {
            $this->mayHaveArrived($e);
            $this->agentJob->waitFor(null);
            $this->release($this->wait($this->attempts()));

            return;
        } catch (AgentException $e) {
            $this->mayHaveArrived($e);
            // Something changed while it waited, and the agent now refuses it.
            app(JobOutcomes::class)->fail($this->agentJob, $e->outcomeUnknown() ? AgentJob::LOST : $e->agentCode(), $e->getMessage());

            return;
        }

        // It ended while GitHub was asked, so it wasn't sent.
        if ($accepted === null) {
            return;
        }

        // It ended in the panel between the check above and the agent's
        // answer: the agent's job would run with nothing following it.
        if ($this->agentJob->refresh()->isFinished()) {
            try {
                $agent->call(new JobCancel($accepted->id));
            } catch (AgentException $e) {
                report($e);
            }

            return;
        }

        $this->agentJob->markQueued($accepted->id);
        TrackAgentJob::dispatch($this->agentJob);
    }

    /**
     * A deploy that the agent may have after all can run and go live without
     * the panel hearing of it (v1.1.0, D7). The time stays on the job, however
     * the panel ends it, so SiteCode counts its code as run. Only the time is
     * written, without an event: this copy may be older than the job's end, and
     * its status would go to the deployment's row.
     */
    private function mayHaveArrived(AgentException $e): void
    {
        if ($e->outcomeUnknown() && $this->command instanceof SiteDeploy && $this->agentJob->related instanceof Site) {
            SiteSetup::end($this->agentJob->related);
            AgentJob::whereKey($this->agentJob->id)->whereNull('started_at')->update(['started_at' => now()]);
        }
    }

    /** Seconds before the next try. When GitHub named a time, not before it, but never past the end of the tries. */
    public function wait(int $tries, ?CarbonImmutable $until = null): int
    {
        $backoff = self::BACKOFF[min($tries, count(self::BACKOFF) - 1)];
        if ($until === null) {
            return $backoff;
        }
        $seconds = fn (DateTimeInterface $at): int => (int) ceil(now()->diffInSeconds($at)) + 1;

        return max($backoff, min($seconds($until), $seconds($this->retryUntil())));
    }

    public function retryUntil(): DateTimeInterface
    {
        return $this->agentJob->created_at->copy()->addMinutes($this->giveUpMinutes());
    }

    public function giveUpMinutes(): int
    {
        return $this->command instanceof SiteDeploy ? self::DEPLOY_GIVE_UP_MINUTES : self::GIVE_UP_MINUTES;
    }

    /** Running out of time means the subject stayed busy; any other end keeps its own reason. */
    public function failed(?Throwable $e): void
    {
        if ($this->agentJob->refresh()->isFinished()) {
            return;
        }
        if ($e === null || $e instanceof MaxAttemptsExceededException) {
            [$code, $reason] = match (true) {
                $this->agentJob->error_code !== AgentJob::GITHUB => ['busy', 'zimam.jobs.busy'],
                // An earlier try may have reached the agent: mayHaveArrived().
                $this->agentJob->started_at !== null => [AgentJob::GITHUB, 'zimam.github.access.unanswered_sent'],
                default => [AgentJob::GITHUB, 'zimam.github.access.unanswered'],
            };
            app(JobOutcomes::class)->giveUp($this->agentJob, $code, __($reason, ['minutes' => $this->giveUpMinutes()]));
        } else {
            app(JobOutcomes::class)->giveUp($this->agentJob, 'internal', $e->getMessage());
        }
    }
}
