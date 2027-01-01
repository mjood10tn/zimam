<?php

namespace App\Github;

use App\Models\GithubConnection;
use Closure;
use SensitiveParameter;

/**
 * Installation tokens: made for one use and revoked after it. They are opaque,
 * with no fixed length or form.
 */
final class InstallationToken
{
    public function __construct(private readonly GithubApi $api) {}

    /**
     * A token that reads the contents of one repository, and nothing else. The
     * answer proves the access and gives the repository's current name. The
     * agent revokes it after its fetch; the caller must when the agent never
     * got it.
     *
     * @return array{repository_id: int, repository: string, token: string}
     */
    public function create(GithubConnection $connection, int $repositoryId): array
    {
        $answer = $this->mint($connection, ['repository_ids' => [$repositoryId], 'permissions' => ['contents' => 'read']]);
        $repositories = $answer['repositories'] ?? null;
        $name = $repositories[0]['full_name'] ?? null;
        if (! is_array($repositories) || count($repositories) !== 1
            || ($repositories[0]['id'] ?? null) !== $repositoryId || ! is_string($name)) {
            $this->revoke($answer['token']);

            throw new GithubError(GithubErrorKind::Unexpected);
        }

        return ['repository_id' => $repositoryId, 'repository' => $name, 'token' => $answer['token']];
    }

    /**
     * Runs $use with a token for listing everything the owner allowed, and
     * revokes it afterwards, also when $use fails.
     *
     * @template T
     *
     * @param  Closure(string): T  $use  its parameter should be #[SensitiveParameter]
     * @return T
     */
    public function withListingToken(GithubConnection $connection, Closure $use): mixed
    {
        $token = $this->mint($connection, ['permissions' => ['contents' => 'read', 'metadata' => 'read']])['token'];
        try {
            return $use($token);
        } finally {
            $this->revoke($token);
        }
    }

    /**
     * Never throws, so it can't hide what happened before it. A token that
     * couldn't be revoked expires within the hour.
     */
    public function revoke(#[SensitiveParameter] string $token): bool
    {
        try {
            $this->api->send('DELETE', '/installation/token', bearer: $token);

            return true;
        } catch (GithubError $e) {
            report($e);

            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{token: string}&array<mixed>
     */
    private function mint(GithubConnection $connection, array $body): array
    {
        if ($connection->installation_id === null) {
            throw new GithubError(GithubErrorKind::NotFound);
        }
        $installation = "/app/installations/{$connection->installation_id}";
        try {
            $answer = $this->api->asApp($connection, 'POST', "{$installation}/access_tokens", $body);
        } catch (GithubError $e) {
            throw $e->kind === GithubErrorKind::Forbidden && $this->isSuspended($connection, $installation)
                ? new GithubError(GithubErrorKind::Suspended)
                : $e;
        }
        if (! is_string($answer['token'] ?? null) || $answer['token'] === '') {
            throw new GithubError(GithubErrorKind::Unexpected);
        }

        return $answer;
    }

    /** A 403 has no code for a suspended installation, so ask the installation itself. */
    private function isSuspended(GithubConnection $connection, string $installation): bool
    {
        try {
            return isset($this->api->asApp($connection, 'GET', $installation)['suspended_at']);
        } catch (GithubError) {
            return false;
        }
    }
}
