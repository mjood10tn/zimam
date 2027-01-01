<?php

namespace Tests\Feature\Github;

use App\Filament\Pages\Github;
use App\Github\ManifestFlow;
use App\Models\GithubConnection;
use App\Models\User;
use App\Settings\PanelSettings;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;

/** The way out to GitHub with a manifest, and the way back with a code. */
final class CallbackTest extends GithubTestCase
{
    private const HOOK = 'PATCH /app/hook/config';

    private const INSTALLATIONS = 'GET /app/installations';

    /** Sent back to the page with this failure and a link to $link, after $calls calls to GitHub. */
    private function assertFailed(TestResponse $answer, string $failure, int $calls = 0, ?string $link = null): void
    {
        $answer->assertRedirect(Github::getUrl());
        [$said] = app(NotificationMailbox::class)->pull();
        $this->assertSame([__("zimam.github.failed.{$failure}", ['account' => 'acme']), $link], [$said['body'], $said['actions'][0]['url'] ?? null]);
        Http::assertSentCount($calls);
    }

    public function testTheManifestAsksForNoMoreThanItNeeds(): void
    {
        $personal = app(ManifestFlow::class)->start(null);
        $organization = app(ManifestFlow::class)->start('acme-inc');

        $this->assertMatchesRegularExpression('#^https://github\.com/settings/apps/new\?state=[0-9a-f]{64}$#', $personal['url']);
        $this->assertMatchesRegularExpression('#^https://github\.com/organizations/acme-inc/settings/apps/new\?state=[0-9a-f]{64}$#', $organization['url']);
        $manifest = json_decode($personal['manifest'], true);
        $this->assertMatchesRegularExpression('/^Zimam panel\.test [0-9a-f]{4}$/', $manifest['name']);
        unset($manifest['name']);
        $this->assertSame([
            'url' => 'https://panel.test',
            'hook_attributes' => ['url' => 'https://panel.test/hooks/github-app', 'active' => true],
            'redirect_url' => 'https://panel.test/github/callback',
            'setup_url' => 'https://panel.test/github/installed',
            'setup_on_update' => true,
            'public' => false,
            'request_oauth_on_install' => false,
            'default_permissions' => ['contents' => 'read', 'metadata' => 'read'],
            'default_events' => ['push'],
        ], $manifest);
    }

    public function testALongHostStillGivesANameGithubTakes(): void
    {
        $this->app->instance('request', Request::create('https://control-panel-01.an-example-company.test'));

        $name = json_decode(app(ManifestFlow::class)->start(null)['manifest'], true)['name'];

        $this->assertLessThanOrEqual(34, strlen($name));
        $this->assertMatchesRegularExpression('/^Zimam control-panel-01\.\S* [0-9a-f]{4}$/', $name);
    }

    #[TestWith(['http', null])]
    #[TestWith(['https', 'acme/../evil'])]
    #[TestWith(['https', "acme\n"])]
    public function testNothingStartsWithoutHttpsOrWithABadName(string $scheme, ?string $organization): void
    {
        $this->requestOver($scheme);

        try {
            app(ManifestFlow::class)->start($organization);
            $this->fail('It started.');
        } catch (LogicException) {
            $this->assertSame([], Cache::getStore()->all());
        }
    }

    public function testTheCodeBecomesAConnection(): void
    {
        $state = $this->attempt();
        $this->assertStringNotContainsString($state, json_encode([session()->all(), Cache::getStore()->all()]));
        $json = null;
        $this->github([self::conversion() => Http::response(self::conversionAnswer(), 201), self::HOOK => function () use (&$json) {
            $json = true;

            return Http::response(['content_type' => 'json']);
        }]);

        $answer = $this->comeBack($state)->assertRedirect('https://github.com/apps/zimam-new/installations/new');

        $this->assertStringContainsString('no-store', $answer->headers->get('Cache-Control'));
        $this->assertTrue($json);
        $connection = GithubConnection::sole();
        $this->assertSame(
            [5005, 'Iv23liNEW', 'zimam-new', 2002, 'acme', 'Organization', self::githubPrivateKey(), 'new-hook-secret', null],
            [$connection->app_id, $connection->client_id, $connection->slug, $connection->account_id, $connection->account_login, $connection->account_type, $connection->private_key, $connection->webhook_secret, $connection->installation_id],
        );
        $this->assertSame(GithubConnection::UNFINISHED, $connection->status());
        $this->assertStringNotContainsString('the-client-secret', json_encode([session()->all(), $connection->getAttributes()]));
    }

    /** GitHub says who owns the app, whatever was chosen here. */
    public function testTheOwnerIsWhoeverGithubNames(): void
    {
        $this->github([self::conversion() => Http::response(self::conversionAnswer(['owner' => ['id' => 7, 'login' => 'octocat', 'type' => 'User']])), self::HOOK => Http::response([])]);

        $this->comeBack($this->attempt('acme'));

        $connection = GithubConnection::sole();
        $this->assertSame([7, 'octocat'], [$connection->account_id, $connection->account_login]);
        $this->assertSame('https://github.com/settings/apps/zimam-new', $connection->appUrl());
    }

    public function testAWebhookThatStaysAFormDoesNotLoseTheConnection(): void
    {
        $this->github([self::conversion() => Http::response(self::conversionAnswer()), self::HOOK => Http::response([], 404)]);

        $this->comeBack($this->attempt())->assertRedirect('https://github.com/apps/zimam-new/installations/new');

        $this->assertSame(1, GithubConnection::count());
    }

    public function testAStateWorksOnce(): void
    {
        $this->github([self::conversion() => Http::response([], 503)]);
        $state = $this->attempt();
        $attempt = Cache::get(self::attemptKey($state));

        $this->assertFailed($this->comeBack($state), 'exchange', calls: 1, link: 'https://github.com/organizations/acme/settings/apps');
        $this->assertFailed($this->comeBack($state), 'expired', calls: 1);

        // A second callback had read the attempt before the first one took it.
        Cache::put(self::attemptKey($state), $attempt, 3600);
        $this->assertFailed($this->comeBack($state), 'expired', calls: 1);
        $this->assertSame(0, GithubConnection::count());
    }

    public function testAStateExpires(): void
    {
        $this->github([]);
        $state = $this->attempt();
        $this->travel(61)->minutes();

        $this->assertFailed($this->comeBack($state), 'expired');
    }

    /** The same user, signed in elsewhere. The attempt stays for its own session. */
    public function testAStateFromAnotherSessionIsRefused(): void
    {
        $this->github([]);
        $state = $this->attempt();
        session()->setId(Str::random(40));

        $this->assertFailed($this->comeBack($state), 'expired');
        $this->assertTrue(Cache::has(self::attemptKey($state)));
    }

    /** A request beside the one that started the attempt saves the whole session as it was before. */
    public function testAnOldSessionSavedBackDoesNotLoseTheAttempt(): void
    {
        $this->github([self::conversion() => Http::response(self::conversionAnswer()), self::HOOK => Http::response([])]);
        $before = session()->all();
        $state = $this->attempt();
        session()->flush();
        session()->put($before);

        $this->comeBack($state)->assertRedirect('https://github.com/apps/zimam-new/installations/new');
    }

    /** The attempt is bound to the session's id, so no page may change it while the owner is on GitHub. */
    public function testOpeningPagesKeepsTheSessionsId(): void
    {
        $id = session()->getId();

        $answer = $this->withCookie(config('session.cookie'), $id)->get(Github::getUrl())->assertOk();

        $this->assertSame($id, $answer->getCookie(config('session.cookie'))->getValue());
    }

    public function testAStateOfAnotherUserIsRefused(): void
    {
        $this->github([]);
        $state = $this->attempt();
        $other = User::factory()->create();
        $other->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save();
        $this->actingAs($other);

        $this->assertFailed($this->comeBack($state), 'expired');
    }

    #[TestWith([''])]
    #[TestWith(['?code=x'])]
    #[TestWith(['?code[]=x&state[]=y'])]
    public function testAnAddressWithoutWhatGithubSendsIsRefused(string $query): void
    {
        $this->github([]);

        $this->assertFailed($this->get("https://panel.test/github/callback{$query}"), 'expired');
    }

    public function testTwoTabsFinishTheirOwnAttempts(): void
    {
        $first = $this->attempt('acme');
        $second = $this->attempt(null);
        $this->github([
            self::conversion('one') => Http::response(self::conversionAnswer()),
            self::conversion('two') => Http::response(self::conversionAnswer(['id' => 6006, 'slug' => 'zimam-two', 'owner' => ['id' => 7, 'login' => 'octocat', 'type' => 'User']])),
            self::HOOK => Http::response([]),
        ]);

        $this->comeBack($second, 'two')->assertRedirect('https://github.com/apps/zimam-two/installations/new');
        $this->comeBack($first, 'one')->assertRedirect('https://github.com/apps/zimam-new/installations/new');

        $this->assertSame(['acme', 'octocat'], GithubConnection::orderBy('account_login')->pluck('account_login')->all());
    }

    #[TestWith(['pem', null])]
    #[TestWith(['owner', ['login' => 'acme', 'type' => 'User']])]
    public function testAnAnswerWithSomethingMissingStoresNothing(string $field, mixed $value): void
    {
        $this->github([self::conversion() => Http::response([$field => $value] + self::conversionAnswer())]);

        $this->assertFailed($this->comeBack($this->attempt(null)), 'exchange', calls: 1, link: 'https://github.com/settings/apps');
        $this->assertSame(0, GithubConnection::count());
    }

    /** The old connection stays, also when its installation wasn't known here yet. */
    #[TestWith([3003, 2])]
    #[TestWith([null, 3])]
    public function testASecondAppForAConnectedAccountIsRefused(?int $known, int $calls): void
    {
        $old = $this->githubConnection(['installation_id' => $known]);
        $this->github([self::conversion() => Http::response(self::conversionAnswer()), self::INSTALLATIONS => Http::response([self::installation()]), self::HOOK => Http::response([])]);

        $this->assertFailed($this->comeBack($this->attempt()), 'connected', calls: $calls, link: 'https://github.com/organizations/acme/settings/apps/zimam-new');

        $this->assertSame([$old->id, 1001, 3003], array_values(GithubConnection::sole()->only('id', 'app_id', 'installation_id')));
    }

    /** GitHub doesn't say whether the app is installed, or doesn't take the setting that comes first when it is. */
    #[TestWith([3003, 503, 200, 2])]
    #[TestWith([null, 429, 200, 2])]
    #[TestWith([null, 200, 503, 3])]
    public function testAConnectionGithubSaysNothingAboutIsNotReplaced(?int $known, int $list, int $hook, int $calls): void
    {
        $old = $this->githubConnection(['installation_id' => $known]);
        $this->github([self::conversion() => Http::response(self::conversionAnswer()), self::INSTALLATIONS => Http::response([self::installation()], $list), self::HOOK => Http::response([], $hook)]);

        $this->assertFailed($this->comeBack($this->attempt()), 'unanswered', calls: $calls, link: 'https://github.com/organizations/acme/settings/apps/zimam-new');

        $this->assertSame([$old->id, 1001, $known], array_values(GithubConnection::sole()->only('id', 'app_id', 'installation_id')));
    }

    /** It may work: a wrong clock is refused too. Whether GitHub refuses the key or it can't be read here, the old connection stays. */
    #[TestWith([true, 2])]
    #[TestWith([false, 1])]
    public function testAConnectionWithARefusedKeyIsNotReplaced(bool $readable, int $calls): void
    {
        $old = $this->githubConnection(['installation_id' => null]);
        if (! $readable) {
            DB::table('github_connections')->update(['private_key' => 'not encrypted']);
        }
        $this->github([self::conversion() => Http::response(self::conversionAnswer()), self::INSTALLATIONS => Http::response([], 401)]);

        $this->assertFailed($this->comeBack($this->attempt()), 'refused', calls: $calls, link: 'https://github.com/organizations/acme/settings/apps/zimam-new');

        $this->assertSame([$old->id], GithubConnection::pluck('id')->all());
    }

    public function testAConnectionThatIsGoneOnGithubIsReplaced(): void
    {
        $this->githubConnection();
        $this->github([self::conversion() => Http::response(self::conversionAnswer()), self::INSTALLATIONS => Http::response([]), self::HOOK => Http::response([])]);

        $this->comeBack($this->attempt())->assertRedirect('https://github.com/apps/zimam-new/installations/new');

        $this->assertSame(5005, GithubConnection::sole()->app_id);
    }

    /** The log, the session, the cache, the answer: the code and the state are in none of them. */
    #[TestWith([200])]
    #[TestWith([503])]
    public function testTheCodeIsKeptNowhere(int $status): void
    {
        $logged = [];
        Log::listen(function ($message) use (&$logged): void {
            $logged[] = $message->message.' '.($message->context['exception'] ?? '');
        });
        $this->github([self::conversion() => Http::response(self::conversionAnswer(), $status), self::HOOK => Http::response([])]);
        $state = $this->attempt();

        $answer = $this->comeBack($state)->assertRedirect();

        $this->assertCount($status === 200 ? 0 : 1, $logged);
        $said = json_encode(app(NotificationMailbox::class)->pull());
        $all = implode("\n", [...$logged, $said, json_encode([session()->all(), Cache::getStore()->all()]), (string) $answer->headers, $answer->getContent()]);
        $this->assertStringContainsString('github', $all);
        $this->assertStringNotContainsString(self::CODE, $all);
        $this->assertStringNotContainsString($state, $all);
    }

    public function testSignedOutTheCodeIsNotKeptEither(): void
    {
        $this->github([]);
        $state = $this->attempt();
        auth()->logout();

        $this->comeBack($state)->assertRedirect('https://panel.test/admin/login');

        $this->assertSame('https://panel.test/github/callback', session('url.intended'));
        $this->assertStringNotContainsString(self::CODE, json_encode(session()->all()));
        $this->assertSame(0, GithubConnection::count());
    }

    #[TestWith(['callback'])]
    #[TestWith(['installed'])]
    public function testTheWayBackIsGuardedLikeThePanel(string $path): void
    {
        $this->github([]);
        $address = "https://panel.test/github/{$path}?code=".self::CODE.'&state='.$this->attempt();

        app(PanelSettings::class)->setPanelIpAllowlist(['203.0.113.7']);
        $this->get($address)->assertForbidden()->assertDontSee(self::CODE);
        app(PanelSettings::class)->setPanelIpAllowlist([]);

        $this->user->forceFill(['app_authentication_secret' => null])->save();
        $this->get($address)->assertRedirect(route('filament.admin.auth.multi-factor-authentication.set-up-required'));
        $this->assertStringNotContainsString(self::CODE, json_encode(session()->all()));
        $this->assertSame(0, GithubConnection::count());
    }

    /** The owner arrives from github.com, and a strict cookie would stay behind. */
    public function testTheSessionCookieComesAlongFromGithub(): void
    {
        $this->assertSame('lax', config('session.same_site'));
    }

    public function testComingBackFromTheInstallationReadsNothingFromTheAddress(): void
    {
        $this->github([]);
        $connection = $this->githubConnection(['installation_id' => null]);

        $this->get('https://panel.test/github/installed?installation_id=666&setup_action=install')->assertRedirect(Github::getUrl());

        $this->assertNull($connection->refresh()->installation_id);
    }
}
