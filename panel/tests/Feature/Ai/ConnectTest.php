<?php

namespace Tests\Feature\Ai;

use App\Mcp\AiAccess;
use App\Models\AiConnection;
use App\Models\AiRequest;
use App\Settings\PanelSettings;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository as Clients;
use PHPUnit\Framework\Attributes\DataProvider;

/** The page where the owner decides what a connecting AI tool may do (D1, D3). */
final class ConnectTest extends AiTestCase
{
    private const CLAUDE = 'https://claude.ai/api/mcp/auth_callback';

    private const EVIL = 'https://evil.example/cb';

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    /** What the tool keeps to prove that the code is its own (PKCE). */
    private string $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user->forceFill(['app_authentication_secret' => self::SECRET])->save();
        $this->verifier = Str::random(64);
    }

    public function testTheWholeSignIn(): void
    {
        $id = $this->register([self::CLAUDE]);
        $this->open($id)->assertOk()->assertSee('claude.ai');

        $back = $this->connect(['sites' => ['write' => '1'], 'logs' => ['read' => '1']])->assertRedirect();
        $this->assertStringStartsWith(self::CLAUDE.'?', $back->headers->get('Location'));
        $answer = $this->answer($back);
        $this->assertSame('the state', $answer['state']);

        $token = $this->exchange($id, $answer['code'])->assertOk()
            ->assertJsonStructure(['access_token', 'refresh_token']);
        // By the real clock: a second can pass between the two readings of it.
        $this->assertEqualsWithDelta(3600, $token->json('expires_in'), 5);
        $tool = AiConnection::sole();
        $this->assertSame(['claude.ai', 'Claude', $this->user->id], [$tool->return_host, $tool->name, $tool->user_id]);
        $this->assertSame(['logs' => 'read', 'sites' => 'write'], $tool->permissions);
        $this->assertNotNull($tool->approved_at);
        $this->assertNull($tool->disconnected_at);
    }

    public function testSignedOutGoesToLoginAndComesBack(): void
    {
        $address = $this->address($this->register([self::CLAUDE]));
        auth()->logout();

        $this->get($address)->assertRedirect('https://panel.test/admin/login');
        $intended = session('url.intended');
        parse_str(parse_url($address, PHP_URL_QUERY), $asked);
        parse_str(parse_url($intended, PHP_URL_QUERY), $kept);
        $this->assertStringStartsWith('https://panel.test/oauth/authorize?', $intended);
        $this->assertEquals($asked, $kept);
        $this->assertNull(session('authToken'));

        $this->actingAs($this->user)->get($intended)->assertOk()->assertSee(__('zimam.ai.connect.only_if_you'));
    }

    public function testAlwaysAsksAgain(): void
    {
        $id = $this->register([self::CLAUDE]);
        $this->open($id);
        $this->exchange($id, $this->answer($this->connect(['jobs' => ['read' => '1']]))['code'])->assertOk();

        foreach ([[], ['prompt' => 'none'], ['prompt' => 'login']] as $extra) {
            $this->open($id, $extra)->assertOk()->assertSee(__('zimam.ai.connect.only_if_you'));
            // prompt=login would sign the owner out of the panel, and any link can say it.
            $this->assertAuthenticatedAs($this->user);
        }
    }

    public function testOnlyS256(): void
    {
        $id = $this->register([self::CLAUDE]);

        foreach (['plain', 's256', null, ''] as $method) {
            $this->open($id, ['code_challenge_method' => $method])->assertBadRequest()->assertDontSee('auth_token');
        }
        $this->open($id, ['code_challenge' => null, 'code_challenge_method' => null])->assertBadRequest();
        $this->open($id, ['code_challenge' => null])->assertBadRequest();
        $this->assertNull(session('authToken'));
    }

    /** Whatever a link says, the owner gets a page that says so: never a failure, JSON or a trip to the link's own address. */
    #[DataProvider('badLinks')]
    public function testABadLinkIsAnErrorPage(array $extra): void
    {
        $this->open($this->register([self::CLAUDE, 'http://127.0.0.1:9/cb']), $extra)
            ->assertBadRequest()
            ->assertHeader('Content-Type', 'text/html; charset=utf-8')
            ->assertSee(__('zimam.ai.connect.refused'))
            ->assertDontSee('auth_token');
        $this->assertNull(session('authToken'));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function badLinks(): array
    {
        return [
            // Passport sends this one to the return address with an error, so a link could send the owner anywhere.
            'a scope there is not' => [['scope' => 'everything']],
            'no response type' => [['response_type' => null]],
            'a token instead of a code' => [['response_type' => 'token']],
            'an address that is not registered' => [['redirect_uri' => self::EVIL]],
            'an address in two pieces' => [['redirect_uri' => [self::CLAUDE]]],
            'another spelling of this computer' => [['redirect_uri' => 'http://127.0.0.1:9@evil.example/cb']],
            'this computer in capitals' => [['redirect_uri' => 'HTTP://127.0.0.1:9/cb#x']],
            'no address, with two registered' => [['redirect_uri' => null]],
            'a challenge that is not one' => [['code_challenge' => 'x']],
            'a challenge in two pieces' => [['code_challenge' => ['x']]],
            'a state in two pieces' => [['state' => ['x']]],
            'a client in two pieces' => [['client_id' => ['x']]],
            'no client' => [['client_id' => null]],
            // The session is stored as JSON, which has no place for this byte.
            'a state that is not text' => [['state' => "\xFF"]],
        ];
    }

    public function testThePageOffersTheBoxButtons(): void
    {
        $page = $this->open($this->register([self::CLAUDE]));

        $page->assertSeeInOrder([__('zimam.ai.connect.read_only'), __('zimam.ai.connect.full_access'), __('zimam.ai.connect.clear'), __('zimam.ai.connect.table')]);
        // One tool on this page: the buttons go by their words.
        $page->assertDontSee('aria-label="'.__('zimam.ai.connect.full_access'), false);
    }

    public function testWrongPasswordKeepsTheBoxes(): void
    {
        $id = $this->register([self::CLAUDE]);
        $this->open($id);
        $boxes = ['sites' => ['read' => '1', 'write' => '1'], 'env' => ['read' => '1']];

        $back = $this->connect($boxes, 'not the password');

        $this->assertSame(['password' => [__('zimam.confirm_password.wrong')]], session('errors')['default']['messages']);
        $this->assertSame($boxes, session()->getOldInput('permissions'));
        $this->assertDatabaseEmpty('ai_connections');
        $this->assertDatabaseEmpty('oauth_clients');
        $this->assertDatabaseEmpty('oauth_auth_codes');
        $page = $this->get($back->headers->get('Location'))->assertOk()->assertSee(__('zimam.confirm_password.wrong'));
        $this->assertSame(['sites' => 'write', 'env' => 'read'], $this->ticked($page));
        // The page that came back works.
        $this->connect($boxes)->assertRedirectContains('https://claude.ai/');
    }

    public function testNoBoxesStaysNoBoxes(): void
    {
        $this->open($this->register([self::CLAUDE]));

        $back = $this->connect([], 'not the password');

        $this->assertSame([], $this->ticked($this->get($back->headers->get('Location'))));
        $this->connect([])->assertRedirectContains('https://claude.ai/');
        $this->assertSame([], AiConnection::sole()->permissions);
    }

    /** Another tool's link opened between a wrong password and the page coming back. */
    public function testOneToolsBoxesNeverShowOnAnothersPage(): void
    {
        $this->open($this->register([self::CLAUDE]));
        $this->connect(['env' => ['write' => '1']], 'not the password');

        $boxes = $this->ticked($this->open($this->register([self::EVIL]), ['redirect_uri' => self::EVIL]));

        $this->assertArrayNotHasKey('env', $boxes);
        $this->assertCount(16, $boxes);
    }

    public function testTheRightPasswordWaitsAfterFiveWrongOnes(): void
    {
        $this->open($this->register([self::CLAUDE]));
        for ($i = 0; $i < 5; $i++) {
            $this->get($this->connect([], 'not the password')->headers->get('Location'));
        }

        $this->connect([])->assertSessionHasErrors('password');
        $this->assertDatabaseEmpty('ai_connections');
    }

    public function testTwoOpenPagesDontMix(): void
    {
        $a = $this->register([self::CLAUDE], 'Tool A');
        $b = $this->register([self::EVIL], 'Tool B');
        $this->open($a);
        $tokenA = session('authToken');
        $this->open($b, ['redirect_uri' => self::EVIL]);
        $before = session()->only(['authToken', 'authRequest']);

        // Connect and Cancel on A: neither may act on B, nor end it.
        foreach (['POST', 'DELETE'] as $method) {
            $this->call($method, '/oauth/authorize', ['auth_token' => $tokenA, 'password' => self::PASSWORD, 'permissions' => ['env' => ['write' => '1']]])
                ->assertStatus(409)->assertSee(__('zimam.ai.connect.out_of_date'));
            $this->assertSame($before, session()->only(['authToken', 'authRequest']));
            $this->assertFalse(session()->hasOldInput());
        }
        $this->assertDatabaseEmpty('ai_connections');

        $this->connect(['jobs' => ['read' => '1']])->assertRedirectContains(self::EVIL);
        $this->assertSame(['Tool B', ['jobs' => 'read']], [AiConnection::sole()->name, AiConnection::sole()->permissions]);
    }

    /** One page, one code: a second press of Connect or the back button makes no other. */
    public function testAPageWorksOnce(): void
    {
        $this->open($this->register([self::CLAUDE]));
        $token = session('authToken');
        $this->connect([])->assertRedirect();

        foreach ([$token, '', null, ['x']] as $sent) {
            $this->post('/oauth/authorize', ['auth_token' => $sent, 'password' => self::PASSWORD])->assertStatus(409);
        }
        $this->assertDatabaseCount('oauth_auth_codes', 1);
    }

    public function testThePasswordIsNeverFlashed(): void
    {
        $this->open($this->register([self::CLAUDE]));

        $back = $this->connect(['jobs' => ['read' => '1']], 'a wrong pass phrase');

        $this->assertStringNotContainsString('a wrong pass phrase', serialize(session()->all()));
        $this->get($back->headers->get('Location'))->assertOk()->assertDontSee('a wrong pass phrase');
        $this->connect([]);
        $this->assertStringNotContainsString(self::PASSWORD, serialize(session()->all()));
    }

    public function testTheHostIsTheOneThisRequestNames(): void
    {
        $id = $this->register([self::CLAUDE, self::EVIL]);

        $this->assertSame('evil.example', $this->host($this->open($id, ['redirect_uri' => self::EVIL])->assertSee(__('zimam.ai.connect.unknown_host'))));
        $this->connect([])->assertRedirectContains(self::EVIL);
        $this->assertSame('evil.example', AiConnection::sole()->return_host);

        $this->assertSame('claude.ai', $this->host($this->open($id)));
        $this->connect([])->assertRedirectContains('https://claude.ai/');
        $this->assertSame('claude.ai', AiConnection::sole()->return_host);

        // No address named: the only registered one.
        $only = $this->register([self::EVIL]);
        $this->assertSame('evil.example', $this->host($this->open($only, ['redirect_uri' => null])));
        $this->connect([])->assertRedirectContains(self::EVIL);
        $this->assertSame(['claude.ai', 'evil.example'], AiConnection::orderBy('id')->pluck('return_host')->all());
    }

    public function testItAlwaysAsksWhoStartedThis(): void
    {
        foreach ([self::CLAUDE, self::EVIL, 'http://localhost:51123/callback'] as $address) {
            $this->open($this->register([$address]), ['redirect_uri' => $address])->assertOk()->assertSee(__('zimam.ai.connect.only_if_you'));
        }
    }

    public function testAnUnknownHostWarns(): void
    {
        $this->open($this->register([self::EVIL]), ['redirect_uri' => self::EVIL])->assertSee(__('zimam.ai.connect.unknown_host'));
        $this->open($this->register([self::CLAUDE]))->assertDontSee(__('zimam.ai.connect.unknown_host'));
    }

    public function testAHostileNameIsShortPlainText(): void
    {
        $name = '<b>Claude</b>'."\u{202E}".str_repeat('x', 5000);

        $page = $this->open($this->register([self::EVIL], $name), ['redirect_uri' => self::EVIL])->assertOk()
            ->assertDontSee('<b>Claude</b>', false)->assertDontSee("\u{202E}", false);

        $shown = html_entity_decode($this->element($page, 'data-ai-name'));
        $this->assertStringStartsWith('<b>Claude</b> x', $shown);
        $this->assertLessThanOrEqual(64, mb_strlen($shown));
        $this->assertSame('evil.example', $this->host($page));
        $this->connect([]);
        $this->assertSame($shown, AiConnection::sole()->name);
    }

    public function testTwentyToolsAtMost(): void
    {
        $first = $this->register([self::CLAUDE]);
        $this->open($first);
        $this->connect([]);
        for ($i = 2; $i <= 20; $i++) {
            $this->connection();
        }

        $this->open($this->register([self::CLAUDE]));
        $back = $this->connect(['jobs' => ['write' => '1']])->assertRedirectContains('https://panel.test/oauth/authorize?');
        $page = $this->get($back->headers->get('Location'))->assertOk()->assertSee(__('zimam.ai.connect.too_many', ['max' => 20]));
        $this->assertSame(['jobs' => 'write'], $this->ticked($page));
        // The password was right, so its field isn't marked wrong and doesn't take the focus.
        $page->assertDontSee('aria-invalid', false)->assertDontSee('password-error', false)->assertDontSee('autofocus', false);
        $this->assertDatabaseCount('ai_connections', 20);
        $this->assertDatabaseCount('oauth_clients', 20);
        $this->assertDatabaseCount('oauth_auth_codes', 1);

        // One of the 20 can connect again, and a tool that was disconnected leaves its place.
        $this->open($first);
        $this->connect([])->assertRedirectContains('https://claude.ai/');
        app(AiAccess::class)->disconnect(AiConnection::latest('id')->first());
        $this->open($this->register([self::CLAUDE]));
        $this->connect([])->assertRedirectContains('https://claude.ai/');
    }

    public function testAnOldRefreshTokenIsRefusedAndTheNewOneWorks(): void
    {
        $id = $this->register([self::CLAUDE]);
        $tokens = [];
        foreach ([1, 2] as $time) {
            $this->open($id);
            $tokens[$time] = $this->exchange($id, $this->answer($this->connect([]))['code'])->assertOk()->json('refresh_token');
        }
        $refresh = fn (string $token): TestResponse => $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $id, 'refresh_token' => $token]);

        $refresh($tokens[1])->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $refresh($tokens[2])->assertOk();
        $this->assertDatabaseCount('ai_connections', 1);
    }

    /** A code from before is an earlier sign-in too. */
    public function testConnectingAgainEndsAnUnusedCode(): void
    {
        $id = $this->register([self::CLAUDE]);
        $this->open($id);
        $old = $this->answer($this->connect([]))['code'];
        $this->open($id);
        $new = $this->answer($this->connect([]))['code'];

        $this->exchange($id, $old)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->exchange($id, $new)->assertOk();
    }

    public function testNothingIsStoredBeforeConnect(): void
    {
        $id = $this->register([self::CLAUDE]);
        $this->open($id);

        $answer = $this->answer($this->delete('/oauth/authorize', ['auth_token' => session('authToken')])->assertRedirectContains('https://claude.ai/'));

        $this->assertSame(['access_denied', 'the state'], [$answer['error'], $answer['state']]);
        $this->assertArrayNotHasKey('code', $answer);
        $this->assertDatabaseEmpty('oauth_clients');
        $this->assertDatabaseEmpty('ai_connections');

        $this->open($id);
        $this->connect([]);
        $this->assertDatabaseCount('oauth_clients', 1);
        $this->assertDatabaseCount('ai_connections', 1);
    }

    public function testAnOldOrMadeUpIdIsRefused(): void
    {
        $id = $this->register([self::CLAUDE]);
        $this->open($id);
        $this->travel(25)->hours();

        // The page was open all that time.
        $this->connect([])->assertStatus(409);
        foreach ([$id, 'passport_sc_x', 'nobody', (string) Str::uuid()] as $wrong) {
            $this->open($wrong)->assertBadRequest()->assertSee(__('zimam.ai.connect.refused'))->assertDontSee('auth_token');
        }
        $this->assertDatabaseEmpty('oauth_clients');
        $this->assertDatabaseEmpty('ai_connections');
    }

    public function testAFirstConnectFromANewPort(): void
    {
        $id = $this->register(['http://localhost:51123/callback']);
        $asked = 'http://localhost:60000/callback';
        $this->assertSame('localhost', $this->host($this->open($id, ['redirect_uri' => $asked])->assertOk()->assertDontSee(__('zimam.ai.connect.unknown_host'))));

        $answer = $this->answer($this->connect(['jobs' => ['read' => '1']])->assertRedirectContains($asked.'?'));

        $this->assertArrayHasKey('code', $answer);
        // As Claude Code does: the exchange names the same new port.
        $this->exchange($id, $answer['code'], 'http://localhost:51123/callback')->assertBadRequest();
        $this->exchange($id, $answer['code'], $asked)->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
        // And again from yet another one, now that it is stored.
        $asked = 'http://localhost:60001/callback';
        $this->open($id, ['redirect_uri' => $asked]);
        $this->exchange($id, $this->answer($this->connect([])->assertRedirectContains($asked.'?'))['code'], $asked)->assertOk();
        // The new ports are not kept.
        $this->assertSame(['http://localhost:51123/callback'], app(Clients::class)->findActive($id)->redirect_uris);
    }

    public function testConnectingAgainStartsFromTodaysBoxes(): void
    {
        $id = $this->register([self::CLAUDE]);
        $this->open($id);
        $this->connect(['jobs' => ['read' => '1']]);
        $tool = AiConnection::sole();
        $tool->update(['name' => 'My Claude', 'permissions' => ['sites' => 'write', 'jobs' => 'read']]);
        $request = $tool->requests()->create(['tool' => 'delete_site', 'arguments' => [], 'status' => AiRequest::OPEN, 'expires_at' => now()->addHour()]);

        $this->assertSame(['jobs' => 'read', 'sites' => 'write'], $this->ticked($this->open($id)));
        $this->connect(['jobs' => ['read' => '1'], 'sites' => ['read' => '1']]);

        $this->assertSame(['jobs' => 'read', 'sites' => 'read'], $tool->refresh()->permissions);
        $this->assertSame(AiRequest::ENDED, $request->fresh()->status);
        // The owner named it.
        $this->assertSame('My Claude', $tool->name);
    }

    public function testAFirstConnectStartsFromTheDefaults(): void
    {
        $boxes = $this->ticked($this->open($this->register([self::CLAUDE])));

        $this->assertCount(16, $boxes);
        $this->assertSame(['read'], array_values(array_unique($boxes)));
        $this->assertArrayNotHasKey('env', $boxes);
        $this->assertArrayNotHasKey('github_repositories', $boxes);
    }

    /** Disconnected in another tab while its page was open: Connect must not bring it back. */
    public function testADisconnectedToolStaysDisconnected(): void
    {
        $id = $this->register([self::CLAUDE]);
        $this->open($id);
        $this->connect([]);
        $this->open($id);
        app(AiAccess::class)->disconnect(AiConnection::sole());

        $this->connect(['sites' => ['write' => '1']])->assertStatus(409);
        $this->open($id)->assertBadRequest();

        $this->assertNotNull(AiConnection::sole()->disconnected_at);
        $this->assertSame([], AiConnection::sole()->permissions);
        $this->assertDatabaseMissing('oauth_auth_codes', ['revoked' => false]);
    }

    public function testTheFormNeedsTheSameSignIn(): void
    {
        $this->open($this->register([self::CLAUDE]));
        $form = ['auth_token' => session('authToken'), 'password' => self::PASSWORD, 'permissions' => ['jobs' => ['read' => '1']]];

        $this->user->forceFill(['app_authentication_secret' => null])->save();
        $this->post('/oauth/authorize', $form)->assertRedirectContains('/admin/multi-factor-authentication/set-up');
        $this->delete('/oauth/authorize', $form)->assertRedirectContains('/admin/multi-factor-authentication/set-up');
        $this->user->forceFill(['app_authentication_secret' => self::SECRET])->save();
        auth()->forgetUser();
        session()->forget(auth()->getName());
        $this->post('/oauth/authorize', $form)->assertRedirect('https://panel.test/admin/login');
        $this->delete('/oauth/authorize', $form)->assertRedirect('https://panel.test/admin/login');

        $this->assertDatabaseEmpty('oauth_auth_codes');
        $this->assertDatabaseEmpty('ai_connections');
    }

    public function testAnotherSiteCantSendOrFrameTheForm(): void
    {
        $page = $this->open($this->register([self::CLAUDE]))
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        // Both forms, Connect and Cancel.
        $this->assertSame(2, preg_match_all('~name="_token"[^>]*>\s*(?:<input[^>]*name="_method"[^>]*>\s*)?<input[^>]*name="auth_token"~', $page->getContent()));
        // Laravel skips the check in tests.
        $this->app->detectEnvironment(fn (): string => 'production');

        foreach (['POST', 'DELETE'] as $method) {
            $this->call($method, '/oauth/authorize', ['auth_token' => session('authToken'), 'password' => self::PASSWORD])->assertStatus(419);
        }
        $this->assertDatabaseEmpty('ai_connections');
        $this->connect([], extra: ['_token' => csrf_token()])->assertRedirectContains('https://claude.ai/');
    }

    public function testOffOrPlainHttpHidesTheForm(): void
    {
        $this->open($this->register([self::CLAUDE]))->assertOk();
        $form = ['auth_token' => session('authToken'), 'password' => self::PASSWORD];
        $this->assertNotNull($form['auth_token']);

        $this->requestOver('http');
        $this->post('/oauth/authorize', $form)->assertNotFound();
        $this->delete('/oauth/authorize', $form)->assertNotFound();

        $this->requestOver('https');
        app(AiAccess::class)->turnOff();
        $this->post('/oauth/authorize', $form)->assertNotFound();
        $this->delete('/oauth/authorize', $form)->assertNotFound();
        $this->assertDatabaseEmpty('ai_connections');
    }

    public function testTurnedOffWhileConnectRunsConnectsNothing(): void
    {
        $this->open($this->register([self::CLAUDE]))->assertOk();
        // After the middleware let the form through, and before anything is stored.
        Event::listen(TransactionBeginning::class, fn () => app(PanelSettings::class)->setAiAccess(false));

        $this->connect(['sites' => ['write' => '1']])->assertNotFound();
        $this->assertDatabaseEmpty('ai_connections');
        $this->assertDatabaseEmpty('oauth_clients');
        $this->assertDatabaseEmpty('oauth_auth_codes');
    }

    /** A real table with a named box in every place that has one. */
    public function testEveryBoxHasItsName(): void
    {
        $page = $this->open($this->register([self::CLAUDE]))->getContent();

        $this->assertSame(18, preg_match_all('/<th scope="row"/', $page));
        $this->assertSame(18 + 15, preg_match_all('/<input\s[^>]*name="permissions\[[a-z_]+\]\[(?:read|write)\]"/', $page));
        $this->assertStringNotContainsString('permissions[logs][write]', $page);
        $this->assertStringContainsString('Write: Sites and PHP version', $page);
        $this->assertStringContainsString(e(__('zimam.ai.connect.github_warning')), $page);
    }

    public function testWithoutTheGithubConnectionThereIsNoBoxForIt(): void
    {
        config(['zimam.github.available' => false]);
        $id = $this->register([self::CLAUDE]);

        $page = $this->open($id)->getContent();

        $this->assertSame(17, preg_match_all('/<th scope="row"/', $page));
        $this->assertStringNotContainsString('github_repositories', $page);
        $this->assertStringNotContainsString(e(__('zimam.ai.connect.github_warning')), $page);
        // Sent by hand, it isn't stored.
        $this->connect(['github_repositories' => ['read' => '1'], 'jobs' => ['read' => '1']])->assertRedirect();
        $this->assertSame(['jobs' => 'read'], AiConnection::sole()->permissions);
    }

    private function register(array $addresses, string $name = 'Claude'): string
    {
        // Another address each time: ten registrations an hour is not what these tests are about.
        static $caller = 0;
        $caller++;
        $id = $this->withServerVariables(['REMOTE_ADDR' => "10.0.{$caller}.1"])
            ->postJson('/oauth/register', ['client_name' => $name, 'redirect_uris' => $addresses])->assertCreated()->json('client_id');
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

        return $id;
    }

    /** What the tool opens in the owner's browser. A null in $extra leaves that part out. */
    private function address(string $clientId, array $extra = []): string
    {
        return '/oauth/authorize?'.http_build_query(array_filter([...[
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::CLAUDE,
            'scope' => 'mcp:use',
            'state' => 'the state',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], ...$extra], fn (mixed $value): bool => $value !== null));
    }

    private function open(string $clientId, array $extra = []): TestResponse
    {
        return $this->get($this->address($clientId, $extra));
    }

    private function connect(array $boxes, string $password = self::PASSWORD, array $extra = []): TestResponse
    {
        return $this->post('/oauth/authorize', ['auth_token' => session('authToken'), 'password' => $password, 'permissions' => $boxes, ...$extra]);
    }

    /** @return array<string, string> what the tool reads from the address it gets back */
    private function answer(TestResponse $response): array
    {
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $answer);

        return $answer;
    }

    private function exchange(string $clientId, string $code, string $address = self::CLAUDE): TestResponse
    {
        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $clientId, 'redirect_uri' => $address,
            'code' => $code, 'code_verifier' => $this->verifier,
        ]);
    }

    /** @return array<string, string> the boxes the page shows ticked, as Permissions stores them */
    private function ticked(TestResponse $page): array
    {
        $boxes = [];
        preg_match_all('/<input\s[^>]*name="permissions\[([a-z_]+)\]\[(read|write)\]"[^>]*>/', $page->getContent(), $inputs, PREG_SET_ORDER);
        $this->assertNotEmpty($inputs);
        foreach ($inputs as [$input, $row, $access]) {
            if (preg_match('/\schecked[\s=>]/', $input) === 1) {
                $boxes[$row] = $access;
            }
        }

        return $boxes;
    }

    private function host(TestResponse $page): string
    {
        return $this->element($page, 'data-ai-host');
    }

    /** The text of the one element that carries $attribute, which holds nothing else. */
    private function element(TestResponse $page, string $attribute): string
    {
        $this->assertSame(1, preg_match_all('/<(\w+)[^>]*\s'.$attribute.'[^>]*>([^<]*)<\/\1>/', $page->getContent(), $found));

        return trim($found[2][0]);
    }
}
