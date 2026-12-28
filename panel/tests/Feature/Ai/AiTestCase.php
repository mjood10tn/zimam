<?php

namespace Tests\Feature\Ai;

use App\Mcp\Access;
use App\Mcp\OAuth\SigningKeys;
use App\Mcp\Row;
use App\Models\AiConnection;
use App\Models\AiRequest;
use App\Settings\PanelSettings;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Bridge\AccessToken;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\Bridge\Client;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\CryptKey;
use Tests\Feature\Deployments\DeploymentsTestCase;

/** What this release's tests share: AI access on, a panel on HTTPS, and a connected tool. */
abstract class AiTestCase extends DeploymentsTestCase
{
    /** @var array<string, string> one key pair per test process: making a 4096-bit key takes a while */
    private static array $keys = [];

    private string $storage;

    private ?AiConnection $everything = null;

    protected function setUp(): void
    {
        parent::setUp();
        // Its own storage folder, so no key lands in the checkout.
        $this->storage = sys_get_temp_dir().'/zimam-ai-'.Str::random(12);
        File::makeDirectory($this->storage.'/framework/views', 0700, true);
        $this->app->useStoragePath($this->storage);
        $this->putKeys();
        config(['app.url' => 'https://panel.test']);
        $this->requestOver('https');
        app(PanelSettings::class)->setAiAccess(true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    /** Every request from here on goes to panel.test over $scheme, and route() agrees. */
    protected function requestOver(string $scheme): void
    {
        URL::forceRootUrl("{$scheme}://panel.test");
        URL::forceScheme($scheme);
        $this->app->instance('request', Request::create("{$scheme}://panel.test"));
    }

    /** @param array<string, string> $permissions */
    protected function connection(array $permissions = []): AiConnection
    {
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/api/mcp/auth_callback'], confidential: false);

        return AiConnection::create([
            'oauth_client_id' => $client->getKey(),
            'user_id' => $this->user->id,
            'name' => 'Claude',
            'return_host' => 'claude.ai',
            'permissions' => $permissions,
            'approved_at' => now(),
        ]);
    }

    /** A tool with every box ticked, the same one each time. */
    protected function everything(): AiConnection
    {
        return $this->everything ??= $this->connection(array_column(array_map(
            fn (Row $row): array => [$row->value, ($row->hasWrite() ? Access::Write : Access::Read)->value],
            Row::cases(),
        ), 1, 0));
    }

    /**
     * An access token as /oauth/token gives it to the tool.
     *
     * @param  list<string>  $scopes
     */
    protected function token(AiConnection $c, array $scopes = ['mcp:use'], string $expires = '+1 hour'): string
    {
        $token = new AccessToken((string) $c->user_id, array_map(fn (string $scope): Scope => new Scope($scope), $scopes), new Client($c->oauth_client_id, $c->name, []));
        $token->setIdentifier(Str::random(40));
        // By the real clock, as Passport checks it: a test's travels don't reach there.
        $token->setExpiryDateTime(new DateTimeImmutable($expires));
        $token->setPrivateKey(new CryptKey('file://'.Passport::keyPath('oauth-private.key'), null, false));
        app(AccessTokenRepository::class)->persistNewAccessToken($token);

        return $token->toString();
    }

    /**
     * Posts to /mcp as an AI app does: with a token and no session. The owner
     * is signed out for it, and nothing it leaves in the app reaches the next
     * request, as on a server, where each request starts afresh.
     *
     * @param  array<mixed>|string  $body
     * @param  array<string, string>  $headers
     */
    protected function mcp(array|string $body, ?string $token, array $headers = []): TestResponse
    {
        $owner = auth('web')->user();
        auth()->forgetGuards();
        $this->app->forgetScopedInstances();
        $headers += ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream']
            + ($token === null ? [] : ['Authorization' => "Bearer {$token}"]);
        try {
            return $this->call('POST', '/mcp', server: $this->transformHeadersToServerVars($headers), content: is_string($body) ? $body : json_encode($body));
        } finally {
            auth()->forgetGuards();
            auth()->setDefaultDriver('web');
            $this->app->forgetScopedInstances();
            if ($owner !== null) {
                $this->actingAs($owner);
            }
        }
    }

    /** @param array<string, mixed> $params */
    protected function rpc(string $method, array $params, ?string $token): TestResponse
    {
        return $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + ($params === [] ? [] : ['params' => $params]), $token);
    }

    /**
     * Calls a tool, as the one with every box ticked unless $as names another.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function callTool(string $tool, array $arguments = [], ?AiConnection $as = null): TestResponse
    {
        return $this->rpc('tools/call', ['name' => $tool] + ($arguments === [] ? [] : ['arguments' => $arguments]), $this->token($as ?? $this->everything()));
    }

    /** @return list<string> the tools that $c is offered */
    protected function toolNames(AiConnection $c): array
    {
        return array_column($this->rpc('tools/list', [], $this->token($c))->assertOk()->json('result.tools'), 'name');
    }

    /**
     * Calls a tool that needs approval, and gives the request it opened.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function ask(string $tool, array $arguments = [], ?AiConnection $as = null): AiRequest
    {
        $answer = $this->callTool($tool, $arguments, $as)->assertOk();
        $this->assertFalse((bool) $answer->json('result.isError'), (string) $answer->json('result.content.0.text'));
        $this->assertSame('waiting_for_approval', $answer->json('result.structuredContent.status'));

        return AiRequest::where('public_id', $answer->json('result.structuredContent.request'))->sole();
    }

    /** A call the tool itself refused: its text, for the AI to read. */
    protected function toolError(TestResponse $answer): string
    {
        $answer->assertOk()->assertJsonPath('result.isError', true);

        return $answer->json('result.content.0.text');
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        // Passport remembers a client it looked up, and a test's requests share one process.
        Once::flush();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function putKeys(): void
    {
        $names = ['oauth-private.key', 'oauth-public.key'];
        if (self::$keys === []) {
            SigningKeys::ensure();
            foreach ($names as $name) {
                self::$keys[$name] = file_get_contents(storage_path($name));
            }

            return;
        }
        foreach (self::$keys as $name => $key) {
            file_put_contents(storage_path($name), $key);
            chmod(storage_path($name), 0600);
        }
    }
}
