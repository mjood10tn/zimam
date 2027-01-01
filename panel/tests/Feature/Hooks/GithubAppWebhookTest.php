<?php

namespace Tests\Feature\Hooks;

use App\Actions\ConnectRepository;
use App\Github\ManifestFlow;
use App\Http\Controllers\Hooks\HookGate;
use App\Jobs\CheckGithubConnection;
use App\Jobs\SubmitAgentJob;
use App\Models\AgentJob;
use App\Models\Deployment;
use App\Models\GithubConnection;
use App\Models\Site;
use App\Models\SiteRepository;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\GithubSites;

/** POST /hooks/github-app: one GitHub App's events, for every site of its account. */
final class GithubAppWebhookTest extends HooksTestCase
{
    use GithubSites;

    private GithubConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->githubConnection();
        // GitHub is never asked while it waits for the answer.
        Http::preventStrayRequests();
    }

    private function autoDeploying(string $name = 'shop', array $with = []): Site
    {
        $site = $this->site(name: $name);
        $this->onGithub($site, $with + ['auto_deploy' => true]);

        return $site;
    }

    /** An event as GitHub sends it for the app, signed with its secret unless $headers says otherwise. */
    private function event(string $event, array|string $payload, array $headers = [], string $ip = '127.0.0.1'): TestResponse
    {
        $body = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_SLASHES);

        return $this->postRaw('/'.ManifestFlow::HOOK_PATH, $body, $headers + [
            'Content-Type' => 'application/json',
            'X-GitHub-Event' => $event,
            'X-GitHub-Delivery' => (string) str()->uuid(),
            'X-GitHub-Hook-Installation-Target-ID' => '1001',
            'X-GitHub-Hook-Installation-Target-Type' => 'integration',
            'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'hook-secret-value'),
        ], $ip);
    }

    /** @return array<string, mixed> */
    private function appPush(array $extra = [], string $commit = self::COMMIT): array
    {
        return $this->push(commit: $commit, extra: $extra + ['repository' => ['id' => self::REPOSITORY_ID, 'full_name' => 'acme/shop'], 'installation' => ['id' => 3003]]);
    }

    private function assertSays(string $key, int $status, TestResponse $response): void
    {
        $response->assertStatus($status)->assertExactJson(['message' => __("zimam.hooks.{$key}")]);
    }

    /** @return list<string> the names of the sites that were deployed, in order */
    private function deployed(): array
    {
        return Deployment::with('site')->orderBy('id')->get()->map(fn (Deployment $deployment): string => $deployment->site->name)->all();
    }

    public function testAPushDeploysEverySiteOfItsRepositoryAndBranch(): void
    {
        $this->autoDeploying('shop');
        $this->autoDeploying('blog');
        $this->autoDeploying('staging', ['branch' => 'develop']);
        $this->autoDeploying('upper', ['branch' => 'Main']);
        $this->autoDeploying('manual', ['auto_deploy' => false]);
        $this->autoDeploying('other', ['github_repository_id' => 4005]);
        $this->autoDeploying('stranger', ['github_account_id' => 2003]);
        // The ids of an earlier source stay in the row.
        $this->autoDeploying('keyed', ['source' => SiteRepository::SOURCE_DEPLOY_KEY]);

        // The repository was renamed on GitHub: its id is the same.
        $this->assertSays('every_site', 202, $this->event('push', $this->appPush(['repository' => ['id' => self::REPOSITORY_ID, 'full_name' => 'acme/new-name']])));

        $this->assertSame(['shop', 'blog'], $this->deployed());
        foreach (Deployment::all() as $deployment) {
            $this->assertSame([Deployment::WEBHOOK, self::COMMIT, Deployment::WAITING], [$deployment->trigger, $deployment->commit, $deployment->status]);
        }
        // The queue asks GitHub and sends them.
        Http::assertNothingSent();
        $this->assertSame([], $this->deploys());
    }

    /** @param  array<string, string>  $headers */
    #[TestWith([['X-Hub-Signature-256' => 'sha256=0000000000000000000000000000000000000000000000000000000000000000']])]
    #[TestWith([['X-Hub-Signature-256' => '']])]
    #[TestWith([['X-GitHub-Hook-Installation-Target-ID' => '1002']])]
    #[TestWith([['X-GitHub-Hook-Installation-Target-ID' => '']])]
    #[TestWith([['X-GitHub-Hook-Installation-Target-ID' => '01001']])]
    #[TestWith([['X-GitHub-Hook-Installation-Target-ID' => '1001 or 1=1']])]
    #[TestWith([['X-GitHub-Hook-Installation-Target-ID' => '99999999999999999999999999999999999999']])]
    public function testAnUnknownAppAndABadSignatureLookTheSame(array $headers): void
    {
        $this->autoDeploying();
        $refused = (string) $this->event('push', '{}', ['X-GitHub-Hook-Installation-Target-ID' => '7', 'X-Hub-Signature-256' => 'x'])->assertNotFound()->getContent();

        foreach ([$this->appPush(), '{not json'] as $payload) {
            foreach (['push', 'ping', 'installation'] as $event) {
                $this->assertSame($refused, $this->event($event, $payload, $headers)->assertNotFound()->getContent());
            }
        }

        $this->assertNoJob();
        $this->assertSame(0, WebhookDelivery::count());
        Queue::assertNothingPushed();
    }

    public function testTheSignatureIsOverTheRawBody(): void
    {
        $this->autoDeploying();
        $spaced = json_encode($this->appPush(), JSON_PRETTY_PRINT);
        $signature = ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $spaced, 'hook-secret-value')];

        $this->event('push', $this->appPush(), $signature)->assertNotFound();
        $this->event('push', $spaced, $signature)->assertStatus(202);

        $this->assertSame(['shop'], $this->deployed());
    }

    /** Failures count per address and app, made up or not, and never hold back GitHub from the same address. */
    public function testFailuresAreThrottledAndDontHoldBackGithub(): void
    {
        $this->autoDeploying();
        $wrong = ['X-Hub-Signature-256' => 'x'];
        foreach (['1001', '1002', 'not a number'] as $app) {
            $headers = $wrong + ['X-GitHub-Hook-Installation-Target-ID' => $app];
            for ($i = 0; $i < HookGate::FAILURES_PER_MINUTE; $i++) {
                $this->event('push', '{}', $headers, '140.82.115.1')->assertNotFound();
            }
            $this->event('push', '{}', $headers, '140.82.115.1')->assertStatus(429);
        }

        $this->event('push', $this->appPush(), ip: '140.82.115.1')->assertStatus(202);
        $this->assertSame(['shop'], $this->deployed());
    }

    /** @param  array<string, mixed>  $payload */
    #[TestWith(['ignored_installation', ['installation' => ['id' => 3004]]])]
    #[TestWith(['ignored_installation', ['installation' => null]])]
    #[TestWith(['ignored_deleted', ['deleted' => true, 'after' => '0000000000000000000000000000000000000000']])]
    #[TestWith(['ignored_no_site', ['ref' => 'refs/heads/develop']])]
    #[TestWith(['ignored_no_site', ['ref' => 'refs/tags/main']])]
    #[TestWith(['ignored_no_site', ['repository' => ['id' => 4005, 'full_name' => 'acme/shop']]])]
    public function testAPushThatIsNotForASiteStartsNothing(string $says, array $payload): void
    {
        $this->autoDeploying();

        $this->assertSays($says, 202, $this->event('push', $this->appPush($payload)));

        $this->assertNoJob();
    }

    /** Without an installation there is no id to match, not even a missing one. */
    public function testAPushToAnAppThatIsNotInstalledStartsNothing(): void
    {
        $this->autoDeploying();
        $this->connection->update(['installation_id' => null]);

        $this->assertSays('ignored_installation', 202, $this->event('push', $this->appPush(['installation' => null])));

        $this->assertNoJob();
    }

    public function testOtherSignedRequestsAreAnswered(): void
    {
        $this->autoDeploying();

        $this->assertSays('pong', 200, $this->event('ping', ['zen' => 'z']));
        $this->assertSays('ignored_event', 202, $this->event('issues', ['action' => 'opened']));
        $this->assertSays('json_only', 415, $this->event('push', $this->appPush(), ['Content-Type' => 'application/x-www-form-urlencoded']));
        $this->assertSays('malformed', 400, $this->event('push', '{not json'));
        $this->assertSays('malformed', 400, $this->event('push', $this->appPush(commit: 'main')));
        $this->assertSays('malformed', 400, $this->event('push', $this->appPush(['repository' => ['id' => (string) self::REPOSITORY_ID]])));

        $this->assertNoJob();
    }

    public function testARepeatedDeliveryStartsNothingTwice(): void
    {
        $this->autoDeploying('shop');
        $this->autoDeploying('blog');
        $id = ['X-GitHub-Delivery' => 'd-1'];

        // The last one is a replay: the id is a header that the signature doesn't cover.
        foreach ([$id, $id, ['X-GitHub-Delivery' => 'd-2']] as $headers) {
            $this->assertSays('every_site', 202, $this->event('push', $this->appPush(), $headers));
        }

        $this->assertSame(['shop', 'blog'], $this->deployed());
    }

    /**
     * GitHub reports one push twice while a moved site still has its own
     * webhook: to it and to the app. Before, during and after the move one of
     * them deploys it, and the other doesn't.
     */
    public function testOnePushDeploysOnceWhileASiteMovesFromItsKey(): void
    {
        $site = $this->site();
        $secret = $this->connected($site, ['auto_deploy' => true])->webhook_secret;
        $report = fn (string $commit): array => [
            $this->deliver('shop', $secret, 'push', $this->push(commit: $commit))->assertStatus(202)->json('message'),
            $this->event('push', $this->appPush(commit: $commit))->assertStatus(202)->json('message'),
        ];
        $says = fn (string $own, string $app): array => [__("zimam.hooks.{$own}"), __("zimam.hooks.{$app}")];

        $this->assertSame($says('deploying', 'ignored_no_site'), $report(str_repeat('a', 40)));
        $this->trackToTheEnd(AgentJob::sole());

        $this->tokens();
        $switch = app(ConnectRepository::class)->fromGithub($site->refresh(), 2002, self::REPOSITORY_ID, 'acme/shop', 'main', switch: true)['job'];
        $this->assertSame($says('waiting', 'ignored_no_site'), $report(str_repeat('b', 40)));
        $this->trackToTheEnd($switch);
        $this->assertCount(2, Deployment::all());
        Queue::pushed(SubmitAgentJob::class)->each(fn (SubmitAgentJob $job) => app()->call([$job->withFakeQueueInteractions(), 'handle']));
        $this->assertSame(str_repeat('b', 40), $this->deploys()[1]['commit']);
        $this->trackToTheEnd(AgentJob::latest('id')->first());

        $this->assertSame($says('ignored_github', 'every_site'), $report(str_repeat('c', 40)));
        $this->assertCount(3, Deployment::all());
    }

    public function testASiteOverItsLimitDoesNotStopTheOthersAndIsRedelivered(): void
    {
        $shop = $this->autoDeploying('shop');
        for ($i = 0; $i < HookGate::PER_SITE_PER_MINUTE; $i++) {
            app(HookGate::class)->throttle($shop->repository);
        }
        $this->autoDeploying('blog');

        $this->assertSays('some_limited', 429, $this->event('push', $this->appPush(), ['X-GitHub-Delivery' => 'd-1']));
        $this->assertSame(['blog'], $this->deployed());

        $this->travel(61)->seconds();
        $this->assertSays('every_site', 202, $this->event('push', $this->appPush(), ['X-GitHub-Delivery' => 'd-1']));
        $this->assertSame(['blog', 'shop'], $this->deployed());
    }

    /** One site's error is reported and the next has its turn; 503 is said before another site's 429. */
    public function testASiteThatFailsDoesNotStopTheOthersAndIsRedelivered(): void
    {
        $shop = $this->autoDeploying('shop');
        $blog = $this->autoDeploying('blog');
        for ($i = 0; $i < HookGate::PER_SITE_PER_MINUTE; $i++) {
            app(HookGate::class)->throttle($blog->repository);
        }
        $this->autoDeploying('docs');
        $broken = true;
        AgentJob::creating(function (AgentJob $job) use (&$broken, $shop): void {
            if ($broken && $job->related_id === $shop->id) {
                throw new RuntimeException('database is locked');
            }
        });

        $this->assertSays('some_unavailable', 503, $this->event('push', $this->appPush(), ['X-GitHub-Delivery' => 'd-1']));
        $this->assertSame(['docs'], $this->deployed());

        $broken = false;
        $this->travel(61)->seconds();
        $this->assertSays('every_site', 202, $this->event('push', $this->appPush(), ['X-GitHub-Delivery' => 'd-1']));
        $this->assertSame(['docs', 'shop', 'blog'], $this->deployed());
    }

    /** An account's other repositories use up only the connection's own limit, not a site's. */
    public function testAConnectionHasAHigherLimitOfItsOwn(): void
    {
        $this->autoDeploying();
        $elsewhere = $this->appPush(['repository' => ['id' => 4005]]);
        for ($i = 0; $i <= HookGate::AUTHENTICATED_PER_MINUTE; $i++) {
            $this->event('push', $elsewhere)->assertStatus(202);
        }
        $this->event('push', $this->appPush())->assertStatus(202);
        $this->assertSame(['shop'], $this->deployed());

        for ($i += 1; $i < HookGate::CONNECTION_PER_MINUTE; $i++) {
            app(HookGate::class)->authenticated($this->connection);
        }
        $this->event('push', $elsewhere)->assertStatus(429);
        $this->event('ping', ['zen' => 'z'])->assertStatus(429);
        // Another account's app has its own.
        $this->githubConnection(['app_id' => 1002, 'account_id' => 2003]);
        $this->event('ping', ['zen' => 'z'], ['X-GitHub-Hook-Installation-Target-ID' => '1002'])->assertOk();
    }

    /** Its content isn't read, so neither its form nor an installation the panel doesn't know matters. */
    #[TestWith(['installation', '{"action":"created","installation":{"id":3999}}', 'application/json'])]
    #[TestWith(['installation_repositories', 'payload=%7B%7D', 'application/x-www-form-urlencoded'])]
    public function testAChangeToTheInstallationIsReadFromGithubLater(string $event, string $body, string $type): void
    {
        $this->assertSays('checking', 202, $this->event($event, $body, ['Content-Type' => $type]));

        Queue::assertPushed(CheckGithubConnection::class, fn (CheckGithubConnection $job): bool => $job->connectionId === $this->connection->id);
        Http::assertNothingSent();
        $this->assertSame(3003, $this->connection->refresh()->installation_id);
    }

    public function testItHasNoSession(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())->first(fn ($route): bool => $route->uri() === ManifestFlow::HOOK_PATH);

        $this->assertSame(['POST'], $route->methods());
        $this->assertNotContains('web', $route->gatherMiddleware());
        $this->assertSame([], $this->event('ping', ['zen' => 'z'])->assertOk()->headers->getCookies());
    }
}
