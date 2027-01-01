<?php

namespace App\Github;

use App\Agent\Exceptions\AgentConflict;
use App\Models\GithubConnection;
use App\Models\SiteRepository;
use App\Support\DisplayTime;
use SensitiveParameter;
use Throwable;

/**
 * A token for one repository of a connected account, for a deploy, to prove
 * the access before a site is connected, or to see whether a repository can
 * still be read. What GitHub answers also keeps the
 * rows of the sites that use the repository right: its current name, and
 * whether it can still be read.
 */
final class RepositoryAccess
{
    public function __construct(private readonly InstallationToken $tokens) {}

    /**
     * @param  string  $shown  the repository's name as Zimam knows it, for the messages
     * @return array{repository_id: int, repository: string, token: string}
     *
     * @throws GithubError when waiting can help
     * @throws AgentConflict when GitHub or Zimam refuses, with the reason for the owner
     */
    public function token(int $accountId, int $repositoryId, string $shown): array
    {
        $connection = GithubConnection::firstWhere('account_id', $accountId);
        if ($connection === null) {
            throw new AgentConflict(self::disconnected($shown));
        }
        $rows = $connection->repositories()->where('github_repository_id', $repositoryId);
        try {
            $access = $this->tokens->create($connection, $repositoryId);
        } catch (GithubError $e) {
            if ($e->kind === GithubErrorKind::Invalid) {
                (clone $rows)->whereNull('access_lost_at')->update(['access_lost_at' => now()]);
            }

            throw $e->mayRetry() ? $e : new AgentConflict(self::refusal($e, $connection->account_login, $shown));
        }
        try {
            if (! SiteRepository::isValidRepository($access['repository'])) {
                throw new AgentConflict(__('zimam.github.access.unusable', ['repository' => $access['repository']]));
            }
            $rows->update(['repository' => $access['repository'], 'access_lost_at' => null]);
        } catch (Throwable $e) {
            $this->revoke($access['token']);

            throw $e;
        }

        return $access;
    }

    /**
     * Whether the connection may read the repository with this id. Asked with
     * a token of its own: a public one can be seen without being allowed.
     *
     * @throws GithubError when GitHub refuses the connection itself, or doesn't answer
     */
    public function allows(GithubConnection $connection, int $repositoryId): bool
    {
        try {
            $this->revoke($this->tokens->create($connection, $repositoryId)['token']);
        } catch (GithubError $e) {
            return $e->kind === GithubErrorKind::Invalid ? false : throw $e;
        }

        return true;
    }

    public function revoke(#[SensitiveParameter] string $token): void
    {
        $this->tokens->revoke($token);
    }

    /** Why GitHub said no, for the owner. */
    public static function refusal(GithubError $error, string $account, string $repository): string
    {
        return __('zimam.github.access.'.match ($error->kind) {
            GithubErrorKind::NotFound => 'lost',
            GithubErrorKind::Suspended => 'suspended',
            GithubErrorKind::Unauthorized => 'refused',
            GithubErrorKind::Invalid => 'gone',
            default => 'unexpected',
        }, ['account' => $account, 'repository' => $repository]);
    }

    /** Why an account's list of repositories can't be read, or null when GitHub only didn't answer as it should. */
    public static function listProblem(GithubError $error, string $account): ?string
    {
        return match ($error->kind) {
            GithubErrorKind::RateLimited => self::waiting($error),
            GithubErrorKind::NotFound, GithubErrorKind::Suspended, GithubErrorKind::Unauthorized => self::refusal($error, $account, ''),
            default => null,
        };
    }

    /** Why the next deploy of a site on GitHub would fail, as far as the panel knows without asking GitHub, or null. */
    public static function problem(SiteRepository $repository, ?GithubConnection $connection): ?string
    {
        if (! $repository->usesGithub() || ! $repository->isConnected()) {
            return null;
        }
        if ($connection === null) {
            return self::disconnected($repository->repository);
        }
        $key = match (true) {
            ! $connection->isInstalled() => 'lost',
            $connection->suspended_at !== null => 'suspended',
            $repository->access_lost_at !== null => 'gone',
            default => null,
        };

        return $key === null ? null : __("zimam.github.access.{$key}", ['account' => $connection->account_login, 'repository' => $repository->repository]);
    }

    /** Without its connection, only the repository's name still says the account. */
    private static function disconnected(string $repository): string
    {
        return __('zimam.github.access.disconnected', ['account' => SiteRepository::owner($repository)]);
    }

    /** Why a site can't be connected right now, while GitHub doesn't answer or asks for time. */
    public static function notNow(GithubError $error): string
    {
        return $error->kind === GithubErrorKind::RateLimited ? self::waiting($error) : __('zimam.github.access.unreachable');
    }

    /** What a deploy waits for, while GitHub doesn't answer or asks for time. */
    public static function waiting(GithubError $error): string
    {
        return $error->kind === GithubErrorKind::RateLimited
            ? __('zimam.github.access.wait', ['time' => DisplayTime::format($error->retryAt, 'H:i')])
            : __('zimam.github.access.waiting');
    }
}
