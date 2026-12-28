<?php

namespace App\Agent;

use App\Actions\Notify;
use App\Jobs\TrackAgentJob;
use App\Mcp\SiteSetup;
use App\Models\AgentJob;
use App\Models\Site;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What each command's outcome changes in the panel (§7.4). Every outcome
 * updates the agent_jobs row; a handler registered for the command then
 * updates the related records: sites, PHP versions, certificates, findings
 * (Tasks 25–36).
 */
final class JobOutcomes
{
    /** @var array<string, Closure(AgentJob, AgentJobStatus): void> */
    private array $handlers = [];

    /** @param Closure(AgentJob $job, AgentJobStatus $status): void $handler */
    public function register(string $command, Closure $handler): void
    {
        $this->handlers[$command] = $handler;
    }

    public function apply(AgentJob $job, AgentJobStatus $status): void
    {
        $ended = DB::transaction(function () use ($job, $status): bool {
            if (! $this->end($job, $status->status)) {
                return false;
            }
            $job->markFinished($status);
            $this->endSetup($job);
            $this->handle($job, $status);

            return true;
        });
        if ($ended) {
            $this->tell($job);
        }
    }

    /**
     * The panel gave up on the job (busy for too long, or no longer
     * tracked), or the agent refused it while it waited. It ends failed,
     * and the related records hear so as from a failed outcome, so a site
     * never stays provisioning. One that the agent had is `untracked` whatever
     * the reason: nobody heard how it ended.
     */
    public function fail(AgentJob $job, string $errorCode, string $message): void
    {
        $errorCode = $job->agent_job_id === null ? $errorCode : 'untracked';
        $ended = DB::transaction(function () use ($job, $errorCode, $message): bool {
            if (! $this->end($job, AgentJob::FAILED)) {
                return false;
            }
            $job->markFailed($errorCode, $message);
            $this->endSetup($job);
            $this->handle($job, AgentJobStatus::fromArray([
                'job' => (string) $job->agent_job_id,
                'command' => $job->command,
                'subject' => (string) $job->subject,
                'status' => AgentJob::FAILED,
                'error_code' => $errorCode,
                'message' => $message,
            ]));

            return true;
        });
        if ($ended) {
            $this->tell($job);
        }
    }

    /**
     * fail() for a queue job's last try. The end of the job may be stored and
     * telling the owner still fail, and no try comes after this one, so
     * TrackAgentJob gets one: it only tells of a job that has ended.
     */
    public function giveUp(AgentJob $job, string $errorCode, string $message): void
    {
        try {
            $this->fail($job, $errorCode, $message);
        } catch (Throwable $e) {
            if (! $job->refresh()->isFinished()) {
                throw $e;
            }
            report($e);
            TrackAgentJob::dispatch($job);
        }
    }

    /**
     * Tells the owner of a job that has ended, once: a second call finds the
     * note that Notify keeps of it. The note and the notices are stored
     * together or not at all, so after an error the next call sends them.
     */
    public function tell(AgentJob $job): void
    {
        DB::transaction(fn () => app(Notify::class)->job($job));
    }

    /**
     * Ends a job that still waits after `busy`, before the agent has it:
     * the owner's Cancel, or a newer deploy of the same site taking its
     * place. Its queued retry sees the row finished and stops. The related
     * records hear so as from a cancelled outcome. False when the job
     * isn't waiting any more: the agent has it, and only the agent can
     * stop it.
     */
    public function cancelWaiting(AgentJob $job, string $reason, string $message): bool
    {
        return DB::transaction(function () use ($job, $reason, $message): bool {
            if ($job->refresh()->status !== AgentJob::WAITING) {
                return false;
            }
            $job->markCancelled($reason, $message);
            $this->handle($job, AgentJobStatus::fromArray([
                'job' => '',
                'command' => $job->command,
                'subject' => (string) $job->subject,
                'status' => AgentJob::CANCELLED,
                'message' => $message,
            ]));

            return true;
        });
    }

    /**
     * Whether this is the first to end the job. A request that waited for
     * its job and TrackAgentJob may both hear the outcome, and a job ends
     * once. The write comes before any read, so SQLite takes its lock first.
     */
    private function end(AgentJob $job, string $status): bool
    {
        if (AgentJob::unfinished($job)->update(['status' => $status]) === 0) {
            $job->refresh();

            return false;
        }

        return true;
    }

    /**
     * The server may have the new repository, or a release may be live, and
     * nobody heard: no AI tool sets the site up any more (v1.1.0, D7).
     */
    private function endSetup(AgentJob $job): void
    {
        if (in_array($job->command, ['site.repo', 'site.deploy'], true) && $job->unheard() && $job->related instanceof Site) {
            SiteSetup::end($job->related);
        }
    }

    private function handle(AgentJob $job, AgentJobStatus $status): void
    {
        if (isset($this->handlers[$job->command])) {
            ($this->handlers[$job->command])($job, $status);
        }
    }
}
