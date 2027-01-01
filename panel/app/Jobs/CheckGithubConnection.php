<?php

namespace App\Jobs;

use App\Actions\RefreshGithubConnection;
use App\Agent\Exceptions\AgentConflict;
use App\Github\GithubError;
use App\Github\Repositories;
use App\Github\RepositoryAccess;
use App\Models\GithubConnection;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads from GitHub how a connection stands, after GitHub said that something
 * about its installation changed: whether the app is installed, and whether
 * the sites' repositories can still be read.
 *
 * One waits at most for each connection, a new try after GitHub was silent
 * included: whichever runs next reads what every event before it was about.
 * Once one runs, the next event queues another, since it may be too late for
 * this one. That is why a new try is a new job and not a release.
 */
final class CheckGithubConnection implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** Seconds before each new try while GitHub doesn't answer. After the last one it gives up. */
    public const BACKOFF = [30, 120, 600];

    /** The longest wait when GitHub names a time: its rate limits are per hour. */
    private const MAX_WAIT_SECONDS = 3600;

    /** After this long no further repository is asked about, so the last one, three calls of 10 seconds, still ends in time. */
    private const LAST_START_SECONDS = 50;

    public int $tries = 1;

    /** Below the queue's retry_after, as SubmitAgentJob's. */
    public int $timeout = 85;

    /** Only for a job that got lost: it must not keep others out for good. */
    public int $uniqueFor = self::MAX_WAIT_SECONDS;

    /** @param  int  $unanswered  the tries before this one that GitHub didn't answer */
    public function __construct(public int $connectionId, public int $unanswered = 0) {}

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(RefreshGithubConnection $refresh, Repositories $repositories, RepositoryAccess $access): void
    {
        $connection = GithubConnection::find($this->connectionId);
        if ($connection === null) {
            return;
        }
        $until = now()->addSeconds(self::LAST_START_SECONDS);
        $repositories->forget($connection);
        try {
            $refresh->run($connection);
            if ($connection->status() === GithubConnection::CONNECTED) {
                $this->checkRepositories($connection, $access, $until);
            }
        } catch (GithubError $e) {
            if (! $e->mayRetry() || ! isset(self::BACKOFF[$this->unanswered])) {
                // The state stays as it was. The GitHub page asks again, and a deploy finds out by itself.
                report($e);

                return;
            }
            $named = $e->retryAt === null ? 0 : (int) ceil(now()->diffInSeconds($e->retryAt)) + 1;
            self::dispatch($this->connectionId, $this->unanswered + 1)
                ->delay(max(self::BACKOFF[$this->unanswered], min($named, self::MAX_WAIT_SECONDS)));
        }
    }

    private function checkRepositories(GithubConnection $connection, RepositoryAccess $access, DateTimeInterface $until): void
    {
        $names = $connection->repositories()->whereNotNull('github_repository_id')->pluck('repository', 'github_repository_id');
        foreach ($names as $id => $name) {
            // shortcut: an account whose sites use more repositories than fit in the time keeps the old state for the rest, which their next deploy corrects. Go on in another job if that ever matters.
            if (now()->greaterThan($until)) {
                return;
            }
            try {
                // It stores on the sites' rows what GitHub says.
                $access->revoke($access->token($connection->account_id, $id, $name)['token']);
            } catch (AgentConflict) {
                // Refused, which is stored too. The next repository may be fine.
            }
        }
    }
}
