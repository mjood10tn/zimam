<?php

namespace Tests\Feature\Github;

use App\Github\GithubError;
use App\Github\GithubErrorKind;
use App\Github\InstallationToken;
use App\Github\Repositories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\GithubFixtures;
use Tests\TestCase;

final class RepositoriesTest extends TestCase
{
    use GithubFixtures;
    use RefreshDatabase;

    /** About the length GitHub's tokens have; nothing may depend on it. */
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->token = 'ghs_'.str_repeat('a.B-9_', 86);
    }

    /** @return array<string, mixed> */
    private static function repository(int $id, string $name = 'acme/shop'): array
    {
        return ['id' => $id, 'full_name' => $name, 'private' => true, 'default_branch' => 'main', 'description' => 'kept out'];
    }

    /** @param array<string, mixed> $answer */
    private function tokenAnswer(array $answer = []): mixed
    {
        return Http::response($answer + ['token' => $this->token, 'expires_at' => '2026-12-31T13:00:00Z', 'repositories' => [self::repository(7)]], 201);
    }

    private function sent(string $method, string $suffix): int
    {
        return Http::recorded(fn (Request $r) => $r->method() === $method && str_contains($r->url(), $suffix))->count();
    }

    public function testDeployTokenIsNarrowedAndGivesTheCurrentName(): void
    {
        Http::fake(['*/access_tokens' => $this->tokenAnswer()]);

        $access = app(InstallationToken::class)->create($this->githubConnection(), 7);

        $this->assertSame(['repository_id' => 7, 'repository' => 'acme/shop', 'token' => $this->token], $access);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/app/installations/3003/access_tokens'
            && $r->data() === ['repository_ids' => [7], 'permissions' => ['contents' => 'read']]);
        Http::assertSentCount(1);
    }

    public function testDeployTokenForAnythingElseIsRevokedAndRefused(): void
    {
        $connection = $this->githubConnection();
        $wrong = [[self::repository(8)], [self::repository(7), self::repository(8)], [], null];
        Http::fake([
            '*/access_tokens' => Http::sequence(array_map(fn ($r) => $this->tokenAnswer(['repositories' => $r]), $wrong)),
            '*/installation/token' => Http::response('', 204),
        ]);

        foreach ($wrong as $ignored) {
            $error = $this->failure(fn () => app(InstallationToken::class)->create($connection, 7));
            $this->assertSame(GithubErrorKind::Unexpected, $error->kind);
        }
        $this->assertSame(count($wrong), $this->sent('DELETE', '/installation/token'));
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->hasHeader('Authorization', "Bearer {$this->token}"));
    }

    public function testNotInstalledAsksNothing(): void
    {
        $this->expectExceptionObject(new GithubError(GithubErrorKind::NotFound));

        app(InstallationToken::class)->create($this->githubConnection(['installation_id' => null]), 7);
    }

    public function testListPagesCapsAndCachesWithoutTheToken(): void
    {
        $connection = $this->githubConnection();
        Http::fake([
            '*/access_tokens' => $this->tokenAnswer(),
            '*/installation/token' => Http::response('', 204),
            '*/installation/repositories*' => function (Request $r) {
                parse_str(parse_url($r->url(), PHP_URL_QUERY), $query);
                $first = ((int) $query['page'] - 1) * 100;

                return Http::response(['total_count' => 9999, 'repositories' => array_map(
                    fn (int $i) => self::repository($i, $i === 0 ? 'acme/shop.git' : "acme/r{$i}"),
                    range($first, $first + 99),
                )]);
            },
        ]);

        $list = app(Repositories::class)->list($connection);

        $this->assertCount(Repositories::MAX_REPOSITORIES, $list);
        $this->assertSame(['id' => 0, 'name' => 'acme/shop.git', 'private' => true, 'default_branch' => 'main', 'usable' => false], $list[0]);
        $this->assertTrue($list[1]['usable']);
        $this->assertSame(20, $this->sent('GET', 'per_page=100'));
        $this->assertSame(1, $this->sent('DELETE', '/installation/token'));
        $this->assertStringNotContainsString($this->token, serialize(Cache::get("github.repositories.{$connection->id}.3003")));

        // Cached, then reloaded on request, then expired.
        $this->assertSame($list, app(Repositories::class)->list($connection));
        $this->assertSame(1, $this->sent('POST', '/access_tokens'));
        app(Repositories::class)->list($connection, refresh: true);
        $this->assertSame(2, $this->sent('POST', '/access_tokens'));
        $this->travel(301)->seconds();
        app(Repositories::class)->list($connection);
        $this->assertSame(3, $this->sent('POST', '/access_tokens'));
    }

    public function testAFailedRevokeHidesNeitherTheResultNorTheError(): void
    {
        Exceptions::fake();
        $connection = $this->githubConnection();
        Http::fake([
            '*/access_tokens' => $this->tokenAnswer(),
            '*/installation/token' => Http::response([], 500),
            '*/installation/repositories*' => Http::sequence()
                ->push(['repositories' => [self::repository(7)]])
                ->push([], 404),
        ]);

        $this->assertCount(1, app(Repositories::class)->list($connection));
        $error = $this->failure(fn () => app(Repositories::class)->list($connection, refresh: true));
        $this->assertSame(GithubErrorKind::NotFound, $error->kind);
        // The failed reload left the old list.
        $this->assertCount(1, app(Repositories::class)->list($connection));
        $this->assertSame(2, $this->sent('DELETE', '/installation/token'));
        Exceptions::assertReported(fn (GithubError $e) => $e->kind === GithubErrorKind::Unreachable);
    }

    public function testTheLogNeverHoldsTheToken(): void
    {
        ini_set('zend.exception_ignore_args', '0');
        $log = storage_path('logs/github-test.log');
        @unlink($log);
        config(['logging.default' => 'single', 'logging.channels.single.path' => $log]);
        Http::fake(['*' => Http::response([], 500)]);

        app(InstallationToken::class)->revoke($this->token);

        $written = file_get_contents($log);
        unlink($log);
        $this->assertStringContainsString('GitHub request failed', $written);
        $this->assertStringNotContainsString(substr($this->token, 0, 12), $written);
    }

    #[TestWith([403, ['suspended_at' => '2026-12-01T00:00:00Z'], 200, GithubErrorKind::Suspended])]
    #[TestWith([403, ['suspended_at' => null], 200, GithubErrorKind::Forbidden])]
    #[TestWith([403, [], 500, GithubErrorKind::Forbidden])]
    public function testARefusedTokenAsksWhetherTheInstallationIsSuspended(int $refusal, array $installation, int $status, GithubErrorKind $kind): void
    {
        Http::fake([
            '*/access_tokens' => Http::response(['message' => 'This installation has been suspended'], $refusal),
            '*/app/installations/3003' => Http::response($installation, $status),
        ]);
        $connection = $this->githubConnection();

        $error = $this->failure(fn () => app(InstallationToken::class)->create($connection, 7));

        $this->assertSame($kind, $error->kind);
        $this->assertSame(1, $this->sent('GET', '/app/installations/3003'));
    }

    public function testARateLimitedTokenAsksNothingMore(): void
    {
        Http::fake(['*/access_tokens' => Http::response([], 403, ['retry-after' => '5'])]);
        $connection = $this->githubConnection();

        $this->assertSame(GithubErrorKind::RateLimited, $this->failure(fn () => app(InstallationToken::class)->create($connection, 7))->kind);
        Http::assertSentCount(1);
    }

    #[TestWith(['list', '/installation/repositories'])]
    #[TestWith(['branches', '/repos/acme/shop/branches'])]
    public function testALoadStopsAfter25Seconds(string $load, string $path): void
    {
        $this->freezeTime();
        $connection = $this->githubConnection();
        Http::fake([
            '*/access_tokens' => $this->tokenAnswer(),
            '*/installation/token' => Http::response('', 204),
            "*{$path}*" => function () use ($load) {
                $this->travel(10)->seconds();
                $page = array_fill(0, 100, $load === 'list' ? self::repository(7) : ['name' => 'x']);

                return Http::response($load === 'list' ? ['repositories' => $page] : $page);
            },
        ]);

        $error = $this->failure(fn () => $load === 'list'
            ? app(Repositories::class)->list($connection)
            : app(Repositories::class)->branches($connection, 7));

        $this->assertSame(GithubErrorKind::Unreachable, $error->kind);
        $this->assertSame(3, $this->sent('GET', $path));
        $this->assertSame(1, $this->sent('DELETE', '/installation/token'));
        $this->assertNull(Cache::get("github.repositories.{$connection->id}.3003"));
    }

    public function testBranches(): void
    {
        Http::fake([
            '*/access_tokens' => $this->tokenAnswer(),
            '*/installation/token' => Http::response('', 204),
            '*/repos/acme/shop/branches*' => Http::sequence()
                ->push(array_map(fn (int $i) => ['name' => "b{$i}"], range(1, 100)))
                ->push([['name' => '-bad']]),
        ]);

        $branches = app(Repositories::class)->branches($this->githubConnection(), 7);

        $this->assertCount(101, $branches);
        $this->assertSame(['name' => 'b1', 'usable' => true], $branches[0]);
        $this->assertSame(['name' => '-bad', 'usable' => false], $branches[100]);
        $this->assertSame(1, $this->sent('DELETE', '/installation/token'));
    }

    public function testBranchListIsBounded(): void
    {
        Http::fake([
            '*/access_tokens' => $this->tokenAnswer(),
            '*/installation/token' => Http::response('', 204),
            '*/repos/acme/shop/branches*' => Http::response(array_fill(0, 100, ['name' => 'x'])),
        ]);

        $this->assertCount(Repositories::MAX_BRANCHES, app(Repositories::class)->branches($this->githubConnection(), 7));
        $this->assertSame(10, $this->sent('GET', '/branches'));
    }

    public function testAnUnusableRepositoryNameNeverReachesThePath(): void
    {
        Http::fake([
            '*/access_tokens' => $this->tokenAnswer(['repositories' => [self::repository(7, 'acme/..')]]),
            '*/installation/token' => Http::response('', 204),
        ]);

        $connection = $this->githubConnection();
        $error = $this->failure(fn () => app(Repositories::class)->branches($connection, 7));
        $this->assertSame(GithubErrorKind::Invalid, $error->kind);
        $this->assertSame(1, $this->sent('DELETE', '/installation/token'));
    }
}
