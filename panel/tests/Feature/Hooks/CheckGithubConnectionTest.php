<?php

namespace Tests\Feature\Hooks;

use App\Github\GithubError;
use App\Github\Repositories;
use App\Jobs\CheckGithubConnection;
use App\Models\GithubConnection;
use App\Models\SiteRepository;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\Support\GithubSites;

/** What the panel does after an event about an app's installation. The queue and its worker are real. */
final class CheckGithubConnectionTest extends HooksTestCase
{
    use GithubSites;

    private const INSTALLATIONS = 'GET /app/installations';

    private const TOKENS = 'POST /app/installations/3003/access_tokens';

    private GithubConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseQueue();
        $this->freezeSecond();
        Exceptions::fake();
        $this->connection = $this->githubConnection(['repository_selection' => 'selected']);
    }

    /** @param  array<string, mixed>  $with */
    private static function installations(array $with = []): mixed
    {
        return Http::response([$with + ['id' => 3003, 'account' => ['id' => 2002, 'login' => 'acme'], 'repository_selection' => 'selected', 'suspended_at' => null]]);
    }

    /** GitHub gives a token for each of these repositories, and refuses the others. */
    private static function allows(int ...$ids): Closure
    {
        return function (Request $request) use ($ids) {
            $id = $request->data()['repository_ids'][0];

            return in_array($id, $ids, true)
                ? Http::response(['token' => "ghs_{$id}", 'repositories' => [['id' => $id, 'full_name' => "acme/repository-{$id}"]]], 201)
                : Http::response(['message' => 'There is at least one repository that does not exist or is not accessible'], 422);
        };
    }

    private function queued(): int
    {
        return DB::table('jobs')->count();
    }

    public function testASuspendedAppIsNotAskedForTokens(): void
    {
        $this->onGithub($this->site());
        $this->github([self::INSTALLATIONS => self::installations(['suspended_at' => '2026-12-31T10:00:00Z'])]);

        CheckGithubConnection::dispatch($this->connection->id);
        $this->work();

        $this->assertSame(GithubConnection::SUSPENDED, $this->connection->refresh()->status());
        Http::assertSentCount(1);
        Exceptions::assertNothingReported();
    }

    public function testAnUninstalledAppIsLost(): void
    {
        $this->onGithub($this->site());
        $this->github([self::INSTALLATIONS => Http::response([])]);

        CheckGithubConnection::dispatch($this->connection->id);
        $this->work();

        $this->assertSame(GithubConnection::LOST, $this->connection->refresh()->status());
        Http::assertSentCount(1);
        Exceptions::assertNothingReported();
    }

    /** Each repository is asked about once, whatever becomes of the one before it. */
    public function testRepositoriesThatWentAndCameBackAreMarked(): void
    {
        $gone = $this->onGithub($this->site(), ['github_repository_id' => 4001]);
        $back = $this->onGithub($this->site(name: 'blog'), ['github_repository_id' => 4002, 'access_lost_at' => now()->subDay()]);
        $twin = $this->onGithub($this->site(name: 'docs'), ['github_repository_id' => 4002, 'access_lost_at' => now()->subDay()]);
        $stranger = $this->onGithub($this->site(name: 'other'), ['github_repository_id' => 4003, 'github_account_id' => 2003]);
        SiteRepository::createFor($this->site(name: 'unfinished'), 'acme/shop', 'main', SiteRepository::SOURCE_GITHUB_APP)->update(['github_account_id' => 2002]);
        Cache::put("github.repositories.{$this->connection->id}.3003", [['id' => 4001]], 300);
        $this->assertNotNull(app(Repositories::class)->cached($this->connection));
        $this->github([self::INSTALLATIONS => self::installations(), self::TOKENS => self::allows(4002), 'DELETE /installation/token' => Http::response('', 204)]);

        CheckGithubConnection::dispatch($this->connection->id);
        $this->work();

        $this->assertNotNull($gone->refresh()->access_lost_at);
        $this->assertSame([null, 'acme/repository-4002'], [$back->refresh()->access_lost_at, $back->repository]);
        $this->assertNull($twin->refresh()->access_lost_at);
        $this->assertNull($stranger->refresh()->access_lost_at);
        $this->assertSame(['ghs_4002'], $this->revoked());
        // The installations, two repositories, and one token given back.
        Http::assertSentCount(4);
        $this->assertNull(app(Repositories::class)->cached($this->connection));
        Exceptions::assertNothingReported();
    }

    public function testItGivesUpQuietlyWhenGithubStaysDown(): void
    {
        $this->github([self::INSTALLATIONS => Http::response('', 503)]);
        $start = now();
        CheckGithubConnection::dispatch($this->connection->id);

        $waited = [];
        while ($this->queued() > 0) {
            $this->work();
            $waited[] = (int) $start->diffInSeconds(now());
        }

        $this->assertSame([0, 30, 150, 750], $waited);
        Exceptions::assertReported(GithubError::class);
        Exceptions::assertReportedCount(1);
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(GithubConnection::CONNECTED, $this->connection->refresh()->status());
    }

    /** GitHub went down in the middle: the next try asks about every repository again. */
    public function testANewTryStartsOver(): void
    {
        $repository = $this->onGithub($this->site(), ['github_repository_id' => 4001]);
        $this->github([self::INSTALLATIONS => self::installations(), self::TOKENS => Http::response('', 429, ['retry-after' => '300'])]);
        CheckGithubConnection::dispatch($this->connection->id);
        $this->work();
        $this->assertNull($repository->refresh()->access_lost_at);
        // Not before the time that GitHub named.
        $this->assertSame(now()->addSeconds(301)->getTimestamp(), (int) DB::table('jobs')->value('available_at'));

        $this->github([self::INSTALLATIONS => self::installations(), self::TOKENS => self::allows()]);
        $this->work();

        $this->assertNotNull($repository->refresh()->access_lost_at);
        $this->assertSame(0, $this->queued());
    }

    public function testOneWaitsForManyEventsAndAlsoWhileGithubIsDown(): void
    {
        $events = function (): void {
            foreach (range(1, 3) as $ignored) {
                CheckGithubConnection::dispatch($this->connection->id);
            }
        };
        $events();
        $this->assertSame(1, $this->queued());
        CheckGithubConnection::dispatch($this->githubConnection(['app_id' => 1002, 'account_id' => 2003])->id);
        $this->assertSame(2, $this->queued());
        DB::table('jobs')->latest('id')->limit(1)->delete();

        // GitHub is down, so one waits to try again.
        $this->github([self::INSTALLATIONS => Http::response('', 503)]);
        $this->work();
        $events();
        $this->assertSame(1, $this->queued());

        // An event while one runs may be too late for it, so it gets another.
        $this->github([self::INSTALLATIONS => function () use ($events) {
            $events();

            return self::installations();
        }]);
        $this->work();
        $this->assertSame(1, $this->queued());
        $this->github([self::INSTALLATIONS => self::installations()]);
        $this->work();
        $this->assertSame(0, $this->queued());
    }

    public function testNothingHappensForAConnectionThatIsGone(): void
    {
        $this->github([]);
        CheckGithubConnection::dispatch($this->connection->id);
        $this->connection->delete();

        $this->work();

        Http::assertNothingSent();
        $this->assertSame([0, 0], [$this->queued(), DB::table('failed_jobs')->count()]);
        Exceptions::assertNothingReported();
    }
}
