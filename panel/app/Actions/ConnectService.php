<?php

namespace App\Actions;

use App\Agent\AgentClient;
use App\Agent\AgentDeadline;
use App\Agent\AgentJobStatus;
use App\Agent\AuditRepeats;
use App\Agent\Commands\CacheUser;
use App\Agent\Commands\DbUser;
use App\Agent\Commands\JobCancel;
use App\Agent\Commands\ServiceUserCommand;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\JobOutcomes;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\Site;
use App\Models\SiteCredential;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Throwable;

/**
 * Gives a site its MySQL or Valkey connection in one go (v1.1.0, D7): a new
 * password for the site's user, then the site's .env with it. The password
 * is only in this call: no one sees it, and nothing stores it. So the call
 * waits for the password's job, for a limited time, and says plainly when
 * the site may be left with a password that no longer works.
 */
final class ConnectService
{
    /** All of it, the tool's own check, waiting and retrying included: an AI app gives up on a slow answer. */
    public const SECONDS = 15;

    /**
     * What has to be left when the password is sent: five for its job, then
     * the five that end() keeps for stopping it and for the .env. With less, a
     * slow server would be left with a password that the site doesn't get.
     */
    private const NEEDED = 10;

    /** Until when, of those, the password's job may go on by itself. */
    private const WAIT = 10;

    private const EVERY_MS = 500;

    public function __construct(
        private readonly AgentClient $agent,
        private readonly AgentDeadline $deadline,
        private readonly SubmitAgentCommand $submit,
        private readonly WriteCredentialsToEnv $env,
        private readonly JobOutcomes $outcomes,
        private readonly AuditRepeats $audit,
    ) {}

    /**
     * @param  string  $kind  SiteCredential::MYSQL or VALKEY
     * @param  Database|null  $database  the one the site gets as DB_DATABASE; only for MySQL
     * @return AgentJob the job that writes the .env
     *
     * @throws AgentConflict with what happened, and what to do about it
     */
    public function run(Site $site, string $kind, ?Database $database = null): AgentJob
    {
        if (! in_array($kind, [SiteCredential::MYSQL, SiteCredential::VALKEY], true) || ($database === null) === ($kind === SiteCredential::MYSQL)) {
            throw new InvalidArgumentException('MySQL needs a database, Valkey takes none.');
        }

        return $this->deadline->within(self::SECONDS, fn (): AgentJob => $this->connect($site, $kind, $database));
    }

    /** The .env keys it sets. @return list<string> */
    public static function keys(string $kind): array
    {
        return array_keys($kind === SiteCredential::MYSQL
            ? WriteCredentialsToEnv::mysqlValues('', '', '')
            : WriteCredentialsToEnv::valkeyValues('', ''));
    }

    /** What the owner and the AI read once the .env's job is on its way: the new password is in force by then. */
    public static function afterwards(AgentJob $job): string
    {
        return __('zimam.ai.connect_service.'.(in_array($job->status, [AgentJob::FAILED, AgentJob::CANCELLED], true) ? 'cut_off' : 'next'));
    }

    private function connect(Site $site, string $kind, ?Database $database): AgentJob
    {
        // Before the password, while a refusal has changed nothing. The tools have just asked the same, but
        // this class has to be safe by itself, and NEEDED keeps the time it takes away from the password.
        try {
            $this->env->check($site, self::keys($kind));
        } catch (AgentException $e) {
            throw $this->unchanged($this->reason($e));
        }
        if ($this->deadline->left() < self::NEEDED) {
            throw $this->unchanged(__('zimam.ai.connect_service.slow'));
        }

        $hadUser = $site->credentials()->where('kind', $kind)->exists();
        $password = ServiceUserCommand::generatePassword();
        try {
            $job = $this->submit->run(
                $kind === SiteCredential::MYSQL ? new DbUser($site->name, $password) : new CacheUser($site->name, $password),
                $site,
                waitWhenBusy: false, // the queue would hold the password
            );
        } catch (Throwable $e) {
            // A refusal in the agent's words changed nothing. After anything else the agent may have the job.
            throw $e instanceof AgentException && ! $e->outcomeUnknown()
                ? $this->unchanged($this->reason($e))
                : $this->failed('password', $hadUser, $this->reason($e));
        }

        $status = $this->end($job);
        if ($status !== null) {
            // TrackAgentJob hears the same later: an error here must not keep the new password from the site.
            rescue(fn () => $this->outcomes->apply($job, $status));
        }
        if ($status?->status !== AgentJob::SUCCEEDED) {
            // The agent can fail after it set the password (db_user.go, cache_user.go), and its answer doesn't tell.
            throw $this->failed('password', $hadUser, match ($status?->status) {
                null => __('zimam.ai.connect_service.unknown'),
                AgentJob::CANCELLED => __('zimam.ai.connect_service.stopped'),
                default => $status->message,
            });
        }

        $values = $kind === SiteCredential::MYSQL
            ? WriteCredentialsToEnv::mysqlValues($site->name, $database->name, $password)
            : WriteCredentialsToEnv::valkeyValues($site->name, $password);

        return $this->audit->during(function () use ($site, $values, $hadUser): AgentJob {
            while (true) {
                try {
                    return $this->env->write($site, $values);
                } catch (Throwable $e) {
                    // Another try needs its pause and a second for the agent's answer.
                    if (! $e instanceof AgentBusy || $this->deadline->left() < 1 + self::EVERY_MS / 1000) {
                        throw $this->failed($this->wasRefused($e) ? 'env' : 'env_unknown', $hadUser, $this->reason($e));
                    }
                }
                Sleep::for(self::EVERY_MS)->milliseconds();
            }
        });
    }

    /** Whether the .env is surely as it was: the write was refused, or never sent because the read before it got no answer. */
    private function wasRefused(Throwable $e): bool
    {
        return $e instanceof AgentUnavailable || $e instanceof AgentException && ! $e->outcomeUnknown();
    }

    /**
     * How the password's job ended, or null when it didn't in the time there
     * is. One that takes too long is stopped: job.cancel answers once its
     * processes have ended, so it can't set the password later.
     */
    private function end(AgentJob $job): ?AgentJobStatus
    {
        $status = $this->deadline->within($this->deadline->left() - (self::SECONDS - self::WAIT), function () use ($job): ?AgentJobStatus {
            while (! ($status = $this->status($job))?->isFinished() && $this->deadline->left() >= 1 + self::EVERY_MS / 1000) {
                Sleep::for(self::EVERY_MS)->milliseconds();
            }

            return $status;
        });
        if ($status?->isFinished()) {
            return $status;
        }
        try {
            // A second for the state after it, and one for the .env: the job may have succeeded meanwhile.
            $this->deadline->within($this->deadline->left() - 2, fn () => $this->agent->call(new JobCancel($job->agent_job_id)));
        } catch (AgentException) {
            // Conflict means that it ended by itself. Whatever it was, the job's state says how things are.
        }
        $status = $this->deadline->within($this->deadline->left() - 1, fn (): ?AgentJobStatus => $this->status($job));

        return $status?->isFinished() ? $status : null;
    }

    /** Null when the agent doesn't say: asked again, it may. */
    private function status(AgentJob $job): ?AgentJobStatus
    {
        try {
            return $this->agent->status($job->agent_job_id);
        } catch (AgentException) {
            return null;
        }
    }

    private function unchanged(string $reason): AgentConflict
    {
        return new AgentConflict(__('zimam.ai.connect_service.unchanged', ['reason' => $reason]));
    }

    /**
     * @param  string  $step  "password" when it isn't known whether the new one is in force, "env" when it is and the site doesn't have it, "env_unknown" when the site may have it
     * @param  bool  $hadUser  without one the site had no connection that could break
     */
    private function failed(string $step, bool $hadUser, string $reason): AgentConflict
    {
        return new AgentConflict(implode(' ', [
            __("zimam.ai.connect_service.{$step}"),
            __('zimam.ai.connect_service.'.($hadUser ? 'cut_off' : 'again')),
            __('zimam.ai.connect_service.reason', ['reason' => $reason]),
        ]));
    }

    /** What an AI and the owner may read of it. What nobody expected is reported. */
    private function reason(Throwable $e): string
    {
        if ($e instanceof Halt || $e instanceof AgentUnavailable) {
            return __('zimam.ai.connect_service.no_answer');
        }
        if ($e instanceof AgentException) {
            return $e->getMessage();
        }
        report($e);

        return __('zimam.ai.error');
    }
}
