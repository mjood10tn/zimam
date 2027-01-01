<?php

namespace App\Github;

use App\Models\GithubConnection;
use App\Models\SiteRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use SensitiveParameter;

/**
 * The repositories and branches a connection can see. A name Zimam can't use
 * stays in the list, marked, so the owner doesn't wonder where it went.
 */
final class Repositories
{
    public const MAX_REPOSITORIES = 2000;

    public const MAX_BRANCHES = 1000;

    private const PER_PAGE = 100;

    private const CACHE_SECONDS = 300;

    /** For a whole list, however many pages: it is loaded while the owner's page waits. */
    private const LOAD_SECONDS = 25;

    public function __construct(private readonly GithubApi $api, private readonly InstallationToken $tokens) {}

    /**
     * Cached for 5 minutes per connection: names, ids and flags, never a token.
     *
     * @return list<array{id: int, name: string, private: bool, default_branch: string, usable: bool}>
     */
    public function list(GithubConnection $connection, bool $refresh = false): array
    {
        $list = $refresh ? null : $this->cached($connection);
        if ($list === null) {
            $deadline = self::deadline();
            $list = $this->tokens->withListingToken($connection, fn (#[SensitiveParameter] string $token): array => $this->pages(
                $token, '/installation/repositories', 'repositories', self::MAX_REPOSITORIES, $deadline, self::repository(...),
            ));
            Cache::put(self::key($connection), $list, self::CACHE_SECONDS);
        }

        return $list;
    }

    /**
     * The list as it is kept, or null when it isn't. Never asks GitHub.
     *
     * @return ?list<array{id: int, name: string, private: bool, default_branch: string, usable: bool}>
     */
    public function cached(GithubConnection $connection): ?array
    {
        return Cache::get(self::key($connection));
    }

    /** Makes the next list() ask GitHub. */
    public function forget(GithubConnection $connection): void
    {
        Cache::forget(self::key($connection));
    }

    /** With the installation: a reinstall may allow other repositories. */
    private static function key(GithubConnection $connection): string
    {
        return "github.repositories.{$connection->id}.{$connection->installation_id}";
    }

    /** How many repositories the owner allowed. Not cached, and without loading the list. */
    public function count(GithubConnection $connection): int
    {
        $answer = $this->tokens->withListingToken($connection, fn (#[SensitiveParameter] string $token): array => $this->api->send(
            'GET', '/installation/repositories', ['per_page' => 1], $token,
        ));
        $count = $answer['total_count'] ?? null;

        return is_int($count) ? $count : throw new GithubError(GithubErrorKind::Unexpected);
    }

    /**
     * Not cached. An empty list means the repository has no commits yet.
     *
     * @return list<array{name: string, usable: bool}>
     */
    public function branches(GithubConnection $connection, int $repositoryId): array
    {
        $deadline = self::deadline();
        $access = $this->tokens->create($connection, $repositoryId);
        try {
            // GitHub's name goes into the path: only one Zimam would use gets there.
            if (! SiteRepository::isValidRepository($access['repository'])) {
                throw new GithubError(GithubErrorKind::Invalid);
            }

            return $this->pages(
                $access['token'], "/repos/{$access['repository']}/branches", null, self::MAX_BRANCHES, $deadline, self::branch(...),
            );
        } finally {
            $this->tokens->revoke($access['token']);
        }
    }

    /**
     * One repository by its name, as GitHub has it now. Not cached. Null when
     * the connection can't see it. A public one can be seen without being
     * allowed: RepositoryAccess::allows() tells.
     *
     * @param  string  $name  one that SiteRepository::isValidRepository() takes: it goes into the path
     * @return ?array{id: int, name: string, private: bool, default_branch: string, usable: bool}
     *
     * @throws GithubError also Unexpected for a name that a renamed or moved one had before: redirects aren't followed
     */
    public function find(GithubConnection $connection, string $name): ?array
    {
        return $this->tokens->withListingToken($connection, function (#[SensitiveParameter] string $token) use ($name): ?array {
            try {
                $answer = $this->api->send('GET', "/repos/{$name}", bearer: $token);
            } catch (GithubError $e) {
                // Only here: a 404 for the token means that the installation is gone.
                return $e->kind === GithubErrorKind::NotFound ? null : throw $e;
            }

            return self::repository($answer) ?? throw new GithubError(GithubErrorKind::Unexpected);
        });
    }

    /**
     * Every page of a list, up to $max entries.
     *
     * @param  ?string  $field  where the answer holds the entries; null when it is the list
     * @param  callable(array<mixed>): ?array<string, mixed>  $map  null for an entry that isn't one
     * @return list<array<string, mixed>>
     */
    private function pages(#[SensitiveParameter] string $token, string $path, ?string $field, int $max, CarbonImmutable $deadline, callable $map): array
    {
        $all = [];
        for ($page = 1; count($all) < $max; $page++) {
            if (CarbonImmutable::now()->greaterThanOrEqualTo($deadline)) {
                throw new GithubError(GithubErrorKind::Unreachable);
            }
            $answer = $this->api->send('GET', $path, ['per_page' => self::PER_PAGE, 'page' => $page], $token);
            $entries = $field === null ? $answer : ($answer[$field] ?? null);
            if (! is_array($entries)) {
                throw new GithubError(GithubErrorKind::Unexpected);
            }
            foreach ($entries as $entry) {
                $all[] = (is_array($entry) ? $map($entry) : null) ?? throw new GithubError(GithubErrorKind::Unexpected);
            }
            if (count($entries) < self::PER_PAGE) {
                break;
            }
        }

        return array_slice($all, 0, $max);
    }

    private static function deadline(): CarbonImmutable
    {
        return CarbonImmutable::now()->addSeconds(self::LOAD_SECONDS);
    }

    /**
     * @param  array<mixed>  $r
     * @return ?array{id: int, name: string, private: bool, default_branch: string, usable: bool}
     */
    private static function repository(array $r): ?array
    {
        return is_int($r['id'] ?? null) && is_string($r['full_name'] ?? null) ? [
            'id' => $r['id'],
            'name' => $r['full_name'],
            'private' => (bool) ($r['private'] ?? true),
            'default_branch' => (string) ($r['default_branch'] ?? ''),
            'usable' => SiteRepository::isValidRepository($r['full_name']),
        ] : null;
    }

    /**
     * @param  array<mixed>  $b
     * @return ?array{name: string, usable: bool}
     */
    private static function branch(array $b): ?array
    {
        return is_string($b['name'] ?? null)
            ? ['name' => $b['name'], 'usable' => SiteRepository::isValidBranch($b['name'])]
            : null;
    }
}
