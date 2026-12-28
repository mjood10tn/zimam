<?php

namespace Tests\Feature\Ai;

use App\Http\Middleware\Ai\LimitAiBody;
use App\Mcp\AiAccess;
use App\Mcp\OAuth\ReturnAddress;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Bridge\Client;
use Laravel\Passport\Bridge\ClientRepository;
use Laravel\Passport\Bridge\User;
use Laravel\Passport\ClientRepository as Clients;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Registering an AI app and getting its tokens: open to strangers, so mostly what they can't do (D3, D9). */
final class RegistrationTest extends AiTestCase
{
    private const CLAUDE = 'https://claude.ai/api/mcp/auth_callback';

    #[DataProvider('allowed')]
    public function testRegisters(string $address): void
    {
        $response = $this->register([$address])->assertCreated()
            ->assertJsonPath('client_name', 'Claude')
            ->assertJsonPath('redirect_uris', [$address])
            ->assertJsonPath('grant_types', ['authorization_code', 'refresh_token'])
            ->assertJsonPath('token_endpoint_auth_method', 'none')
            ->assertJsonMissingPath('client_secret');

        $client = app(Clients::class)->findActive($response->json('client_id'));
        $this->assertSame([$address], $client->redirect_uris);
        $this->assertFalse($client->confidential());
        // Nothing is stored before the owner approves, so there is no list a stranger can fill (D3).
        $this->assertDatabaseEmpty('oauth_clients');
    }

    /** @return list<array{string}> */
    public static function allowed(): array
    {
        return [
            [self::CLAUDE],
            ['https://app.example:8443/cb?tool=1'],
            ['https://app.example'],
            ['http://localhost:51123/callback'],
            ['http://localhost/callback'],
            ['http://127.0.0.1:9/cb'],
            ['http://[::1]:9/cb'],
        ];
    }

    #[DataProvider('refused')]
    public function testRefusesAReturnAddress(mixed $address): void
    {
        $this->register([$address])->assertBadRequest()->assertJsonPath('error', 'invalid_redirect_uri');
        // One bad address refuses the lot.
        $this->register([self::CLAUDE, $address])->assertBadRequest()->assertJsonPath('error', 'invalid_redirect_uri');
    }

    /** @return array<string, array{mixed}> */
    public static function refused(): array
    {
        return [
            'plain http' => ['http://evil.example/cb'],
            'a script' => ['javascript:alert(1)'],
            'an app scheme' => ['myapp://cb'],
            'a user name' => ['https://claude.ai@evil.example/cb'],
            'a user name and password' => ['https://claude.ai:443@evil.example/cb'],
            'a fragment' => ['https://claude.ai/cb#x'],
            'a Cyrillic a' => ['https://clаude.ai/cb'],
            'a backslash, which browsers read as a slash' => ['https://evil.example\\@claude.ai/cb'],
            'a backslash in the path' => ['https://claude.ai/\\evil.example'],
            'an encoded host' => ['https://claude.ai%2Fevil.example/cb'],
            'a line in the middle' => ["https://claude.ai/cb\r\nX: 1"],
            'a tab, which browsers drop' => ["https://claude\t.ai/cb"],
            'a space' => ['https://claude.ai/c b'],
            'a quote' => ['https://claude.ai/"onclick="x'],
            'no host' => ['https:///cb'],
            'no slashes' => ['https:claude.ai/cb'],
            'a host that starts like localhost' => ['http://localhost.evil.example/cb'],
            'localhost as a user name' => ['http://localhost:1@evil.example/cb'],
            'another loopback spelling' => ['http://127.1/cb'],
            'port 0' => ['https://claude.ai:0/cb'],
            'a port out of range' => ['http://127.0.0.1:65536/cb'],
            'an empty port' => ['https://claude.ai:/cb'],
            'over 255 characters' => ['https://claude.ai/'.str_repeat('a', 238)],
            'an empty one' => [''],
            'not a string' => [['https://claude.ai/cb']],
            'null' => [null],
        ];
    }

    public function testTakesOneToFiveAddresses(): void
    {
        $five = array_map(fn (int $i): string => self::CLAUDE.$i, range(1, 5));
        $this->register($five)->assertCreated();

        foreach ([[...$five, self::CLAUDE], [], null, self::CLAUDE] as $wrong) {
            $this->register($wrong)->assertBadRequest()->assertJsonPath('error', 'invalid_redirect_uri');
        }
    }

    public function testTheNameIsShortPlainText(): void
    {
        $name = " Cl\u{202E}a\u{3164}\u{2800}ude\n\u{0007}".str_repeat('é', 5000);
        $id = $this->register([self::CLAUDE], $name)->assertCreated()->json('client_id');

        $this->assertSame('Cl a ude '.str_repeat('é', 55), app(Clients::class)->findActive($id)->name);
    }

    public function testANameCantPileUpMarks(): void
    {
        // Each mark draws lower than the one before, over the host and the warnings on the approval page.
        $this->register([self::CLAUDE], 'Claude'.str_repeat("\u{0333}", 58))->assertCreated()
            ->assertJsonPath('client_name', "Claude\u{0333}\u{0333}");
    }

    #[DataProvider('namesWithMarks')]
    public function testAnOrdinaryNameKeepsItsMarks(string $name): void
    {
        $this->register([self::CLAUDE], $name)->assertCreated()->assertJsonPath('client_name', $name);
    }

    /** @return array<string, array{string}> */
    public static function namesWithMarks(): array
    {
        return [
            'Arabic' => ["\u{0645}\u{064F}\u{062D}\u{064E}\u{0645}\u{0651}\u{064E}\u{062F}"],
            'Hindi' => ['हिन्दी सहायक'],
            'Thai' => ['ผู้ช่วยที่ดี'],
            'Vietnamese, letter and marks apart' => ["Tie\u{0302}\u{0301}ng Vie\u{0323}\u{0302}t"],
        ];
    }

    #[DataProvider('namesThatSayNothing')]
    public function testANameThatSaysNothingBecomesTheHost(mixed $name): void
    {
        $this->register([self::CLAUDE], $name)->assertCreated()->assertJsonPath('client_name', 'claude.ai');
    }

    /** @return list<array{mixed}> */
    public static function namesThatSayNothing(): array
    {
        return [
            [null], [''], ["\u{202E}\u{200B} "], [['Claude']], [5],
            // Letters, symbols and marks that draw nothing.
            ["\u{3164}"], ["\u{2800}\u{115F}\u{1160}\u{FFA0}"], ["\u{034F}\u{17B4}\u{180B}\u{FE0F}\u{1D159}\u{E0100}"],
        ];
    }

    public function testANameMayBeZero(): void
    {
        $this->register([self::CLAUDE], '0')->assertCreated()->assertJsonPath('client_name', '0');
    }

    /** The id goes into the authorize link, and Nginx takes at most 8 KB for a request line. */
    public function testTheLongestIdFitsARequestLine(): void
    {
        $address = str_pad('https://claude.ai/', 255, 'a');
        $id = $this->register(array_fill(0, 5, $address), str_repeat("\u{1F600}", 64))->assertCreated()->json('client_id');

        $this->assertLessThan(4096, strlen($id));
    }

    public function testTenRegistrationsAnHourPerAddress(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            // One /64 is one caller, whichever of its addresses it uses.
            $this->withServerVariables(['REMOTE_ADDR' => "2001:db8:1:2::{$i}"])->register([self::CLAUDE])->assertCreated();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2:ffff::1'])->register([self::CLAUDE])
            ->assertTooManyRequests()->assertHeader('Retry-After');
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:3::1'])->register([self::CLAUDE])->assertCreated();
        $this->travel(61)->minutes();
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::1'])->register([self::CLAUDE])->assertCreated();
    }

    public function testABodyOver256KiB(): void
    {
        $name = str_repeat('a', LimitAiBody::MAX_BYTES);
        $this->register([self::CLAUDE], $name)->assertStatus(413);
        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $name])->assertStatus(413);
        // The declared length alone is enough: PHP leaves a multipart body out of php://input.
        $this->call('POST', '/oauth/token', server: ['CONTENT_LENGTH' => LimitAiBody::MAX_BYTES + 1])->assertStatus(413);
    }

    #[DataProvider('otherGrants')]
    public function testOnlyTwoGrants(mixed $grant): void
    {
        $this->post('/oauth/token', ['grant_type' => $grant])->assertBadRequest()->assertJsonPath('error', 'unsupported_grant_type');
        $this->postJson('/oauth/token', ['grant_type' => $grant])->assertBadRequest()->assertJsonPath('error', 'unsupported_grant_type');
        // A good one in the query changes nothing: only the body counts.
        $this->postJson('/oauth/token?grant_type=refresh_token', ['grant_type' => $grant])->assertBadRequest()->assertJsonPath('error', 'unsupported_grant_type');
    }

    /** @return list<array{mixed}> */
    public static function otherGrants(): array
    {
        return [
            ['client_credentials'], ['password'], ['implicit'], ['personal_access'],
            ['urn:ietf:params:oauth:grant-type:device_code'], ['Refresh_token'], [['refresh_token']], [null], [true],
        ];
    }

    public function testACodeAndARefreshTokenGiveTokens(): void
    {
        $tokens = $this->post('/oauth/token', $this->codeRequest())->assertOk()
            ->assertJsonStructure(['access_token', 'refresh_token'])
            ->assertJsonPath('expires_in', 3600)
            ->json();
        $refresh = ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $tokens['refresh_token']];

        $this->post('/oauth/token', $refresh)->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
        $this->post('/oauth/token', $refresh)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
    }

    /**
     * D3: a tool left unused keeps its way back for 90 days. The library reads
     * the real clock, which a test's travels don't reach, so each token's end
     * is moved back instead.
     */
    public function testARefreshTokenLastsNinetyDays(): void
    {
        $crypt = new class
        {
            use CryptTrait;

            /** @return array<string, mixed> */
            public function read(string $token): array
            {
                return json_decode($this->decrypt($token), true);
            }

            public function daysOld(string $token, int $days): string
            {
                $data = $this->read($token);
                $data['expire_time'] -= $days * 86400;

                return $this->encrypt(json_encode($data));
            }
        };
        $crypt->setEncryptionKey(Passport::tokenEncryptionKey(app('encrypter')));
        $refresh = fn (string $token): TestResponse => $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $token]);
        $lasts = fn (string $token) => $this->assertEqualsWithDelta(time() + 90 * 86400, $crypt->read($token)['expire_time'], 60);
        $first = $this->post('/oauth/token', $this->codeRequest())->assertOk()->json('refresh_token');
        $lasts($first);

        $refresh($crypt->daysOld($first, 91))->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $lasts($refresh($crypt->daysOld($first, 89))->assertOk()->json('refresh_token'));
    }

    /**
     * Reading a code or a refresh token takes 100,000 rounds of key
     * derivation, so only a client the owner approved gets that far.
     */
    public function testAClientTheOwnerDidNotApproveIsRefusedBeforeItsCodeIsRead(): void
    {
        $revoked = $this->connection();
        app(AiAccess::class)->disconnect($revoked);
        $code = 'def50200'.str_repeat('ab', 200);

        foreach ([$this->register([self::CLAUDE])->json('client_id'), $revoked->oauth_client_id, 'nobody'] as $id) {
            foreach (['authorization_code' => 'code', 'refresh_token' => 'refresh_token'] as $grant => $field) {
                $body = ['grant_type' => $grant, $field => $code];
                $this->post('/oauth/token', ['client_id' => $id] + $body)->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
                $this->post('/oauth/token', $body, ['Authorization' => 'Basic '.base64_encode($id.':x')])->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
            }
        }
    }

    public function testSixtyBadTokensAMinutePerAddress(): void
    {
        $code = $this->codeRequest();
        $bad = ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => 'x'];
        for ($i = 1; $i <= 60; $i++) {
            // A grant we don't take counts like a token that isn't good.
            $this->post('/oauth/token', $i % 2 ? $bad : [])->assertBadRequest();
        }

        $this->post('/oauth/token', $bad)->assertTooManyRequests()->assertHeader('Retry-After');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->post('/oauth/token', $bad)->assertBadRequest();
        // Many tools share their provider's addresses, so a stranger there must not hold back the owner's.
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->post('/oauth/token', $code)->assertOk();
        $this->travel(61)->seconds();
        $this->post('/oauth/token', $bad)->assertBadRequest();
    }

    /** A stranger can send anything here, so nothing of it may fail or fill the panel's log. */
    #[DataProvider('hostileRequests')]
    public function testAHostileRequestIsRefusedAndNotLogged(string $path, string $type, string $body, array $server = []): void
    {
        Exceptions::fake();
        $this->connection();

        $status = $this->call('POST', $path, server: ['CONTENT_TYPE' => $type] + $server, content: $body)->getStatusCode();

        $this->assertContains($status, [400, 401]);
        Exceptions::assertNothingReported();
        $this->assertDatabaseCount('oauth_clients', 1);
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3?: array<string, string>}> */
    public static function hostileRequests(): array
    {
        $json = 'application/json';
        $form = 'application/x-www-form-urlencoded';
        $token = fn (string $id): string => json_encode(['grant_type' => 'authorization_code', 'client_id' => $id, 'code' => 'x', 'code_verifier' => 'x']);

        return [
            'broken JSON to register' => ['/oauth/register', $json, '{'],
            'a number to register' => ['/oauth/register', $json, '5'],
            'invalid UTF-8 to register' => ['/oauth/register', $form, "client_name=\xFF&redirect_uris[]=https://claude.ai/\xFF"],
            'nested addresses' => ['/oauth/register', $json, '{"redirect_uris":{"a":{"b":["https://claude.ai/cb"]}}}'],
            'no body' => ['/oauth/token', $json, ''],
            'broken JSON' => ['/oauth/token', $json, '{'],
            'a number' => ['/oauth/token', $json, '5'],
            'an unknown client' => ['/oauth/token', $json, $token('nobody')],
            'a made-up registration' => ['/oauth/token', $json, $token('passport_sc_x')],
            'an array as the client' => ['/oauth/token', $json, '{"grant_type":"refresh_token","client_id":["x"],"refresh_token":"x"}'],
            'invalid UTF-8' => ['/oauth/token', $form, "grant_type=refresh_token&client_id=\xFF&refresh_token=\xFF"],
            'invalid UTF-8 in the query' => ["/oauth/token?\xFF=\xFF", $json, $token('nobody'), ['QUERY_STRING' => "\xFF=\xFF"]],
            'an address in the query' => ['/oauth/token?//x:99999999/@#', $json, $token('nobody'), ['QUERY_STRING' => '//x:99999999/@#']],
            'a broken Basic header' => ['/oauth/token', $json, $token('nobody'), ['HTTP_AUTHORIZATION' => 'Basic !']],
            'an unknown Basic client' => ['/oauth/token', $form, 'grant_type=refresh_token', ['HTTP_AUTHORIZATION' => 'Basic '.base64_encode("\xFF:\xFF")]],
        ];
    }

    /** Nginx picks the panel by name alone, and this port breaks the request Passport reads. */
    public function testAHostWithAnImpossiblePortIsRefusedAndNotLogged(): void
    {
        Exceptions::fake();
        $request = Request::create('https://panel.test/oauth/token', 'POST', ['grant_type' => 'refresh_token']);
        $request->headers->set('Host', 'panel.test:99999');

        $this->assertSame(400, app(Kernel::class)->handle($request)->getStatusCode());
        Exceptions::assertNothingReported();
    }

    /** An upload PHP refused: Passport's reading of the request includes the files. */
    public function testAnUploadIsRefusedAndNotLogged(): void
    {
        Exceptions::fake();
        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_NO_FILE] as $error) {
            $file = new UploadedFile('', 'x', null, $error, true);
            $this->call('POST', '/oauth/token', ['grant_type' => 'refresh_token'], files: ['a' => ['b' => $file]])->assertBadRequest();
        }
        Exceptions::assertNothingReported();
    }

    /** Passport's guard reports the library's exception for each bad token. */
    public function testABadAccessTokenIsNotLogged(): void
    {
        Exceptions::fake();
        $this->app->instance('request', Request::create('https://panel.test/mcp', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer x.y.z']));

        $this->assertNull(auth('ai')->user());
        Exceptions::assertNothingReported();
    }

    public function testReturnAddressHosts(): void
    {
        $this->assertSame('claude.ai', ReturnAddress::host(self::CLAUDE));
        $this->assertSame('app.example', ReturnAddress::host('https://App.Example:8443/cb'));
        $this->assertSame('[::1]', ReturnAddress::host('http://[::1]:9/cb'));
        $this->assertSame('', ReturnAddress::host('https://claude.ai@evil.example/cb'));
        // Laravel trims what a request sends, so this one can't be tried over HTTP.
        $this->assertSame('', ReturnAddress::host("https://claude.ai/cb\n"));

        foreach (['claude.ai', 'chatgpt.com', 'localhost', '127.0.0.1', '[::1]'] as $host) {
            $this->assertTrue(ReturnAddress::isKnown($host), $host);
        }
        foreach (['evil.example', 'x.claude.ai', 'claude.ai.evil.example', 'xn--clude-3ve.ai', ''] as $host) {
            $this->assertFalse(ReturnAddress::isKnown($host), $host);
        }
    }

    /** Claude Code listens on a new port each time, and league allows that only for 127.0.0.1 and [::1]. */
    public function testALocalhostPortMayChange(): void
    {
        $registered = ['http://localhost:51123/callback', self::CLAUDE];

        $this->assertSame([...$registered, 'http://localhost:60000/callback'], $this->entityFor($registered, 'http://localhost:60000/callback')->getRedirectUri());
        $this->assertSame(['http://localhost/callback', 'http://localhost:9/callback'], $this->entityFor(['http://localhost/callback'], 'http://localhost:9/callback')->getRedirectUri());
    }

    #[DataProvider('addressesThatAddNothing')]
    public function testAnythingElseAddsNothing(mixed $asked): void
    {
        $registered = ['http://localhost:51123/callback', self::CLAUDE];

        $this->assertSame($registered, $this->entityFor($registered, $asked)->getRedirectUri());
    }

    /** @return list<array{mixed}> */
    public static function addressesThatAddNothing(): array
    {
        return [
            [null], [['http://localhost:60000/callback']],
            ['http://localhost:60000/other'], ['http://localhost:60000/callback/'], ['http://localhost:60000/callback?x=1'],
            ['http://localhost:60000/callback#x'], ["http://localhost:60000/callback\n"], ['http://localhost:60000'],
            ['http://localhost:0/callback'], ['http://localhost:99999/callback'],
            ['http://localhost:60000@evil.example/callback'], ['http://localhost.evil.example:60000/callback'],
            ['http://127.0.0.1:60000/callback'], ['http://evil.example:60000/callback'],
            ['https://localhost:60000/callback'], ['https://claude.ai:60000/api/mcp/auth_callback'],
        ];
    }

    public function testOnlyTheQueryNamesALocalhostPort(): void
    {
        $registered = ['http://localhost:51123/callback'];
        $id = app(Clients::class)->createAuthorizationCodeGrantClient('Claude Code', $registered, confidential: false)->getKey();
        $this->app->instance('request', Request::create('https://panel.test/oauth/authorize', 'POST', ['redirect_uri' => 'http://localhost:60000/callback']));

        $this->assertSame($registered, app(ClientRepository::class)->getClientEntity($id)->getRedirectUri());
        $this->assertNull(app(ClientRepository::class)->getClientEntity('nobody'));
    }

    /** What Passport's sign-in sees for a client registered with $registered, when the request asks for $asked. */
    private function entityFor(array $registered, mixed $asked): Client
    {
        $id = app(Clients::class)->createAuthorizationCodeGrantClient('Claude Code', $registered, confidential: false)->getKey();
        $this->app->instance('request', Request::create('https://panel.test/oauth/authorize', 'GET', ['redirect_uri' => $asked]));
        $client = app(ClientRepository::class)->getClientEntity($id);

        // The session's request holds it, and Passport unserializes that with only its own classes allowed.
        $this->assertSame(Client::class, $client::class);
        $this->assertSame([$id, 'Claude Code', false], [$client->getIdentifier(), $client->getName(), $client->isConfidential()]);
        $this->assertTrue($client->supportsGrantType('refresh_token'));

        return $client;
    }

    private string $clientId;

    /** What a tool sends for its first tokens, after an approval made straight on the OAuth server. */
    private function codeRequest(?string $clientId = null): array
    {
        $this->clientId = $clientId ?? $this->connection()->oauth_client_id;
        $verifier = Str::random(64);
        $this->app->instance('request', Request::create('https://panel.test/oauth/authorize', 'GET', [
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => self::CLAUDE,
            'scope' => 'mcp:use',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]));
        $server = app(AuthorizationServer::class);
        $asked = $server->validateAuthorizationRequest(app(ServerRequestInterface::class));
        $asked->setUser(new User((string) $this->user->id));
        $asked->setAuthorizationApproved(true);
        $location = $server->completeAuthorizationRequest($asked, app(ResponseInterface::class))->getHeaderLine('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return [
            'grant_type' => 'authorization_code',
            'client_id' => $this->clientId,
            'redirect_uri' => self::CLAUDE,
            'code' => $query['code'],
            'code_verifier' => $verifier,
        ];
    }

    private function register(mixed $addresses, mixed $name = 'Claude'): TestResponse
    {
        return $this->postJson('/oauth/register', ['client_name' => $name, 'redirect_uris' => $addresses]);
    }
}
