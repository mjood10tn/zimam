<?php

namespace Tests\Feature\Ai;

use App\Http\Middleware\Ai\LimitAiBody;
use App\Mcp\OAuth\BadTokens;
use App\Settings\PanelSettings;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;

/** The AI addresses: there only with AI access on and over HTTPS, and what the public ones say (D3). */
final class AddressesTest extends AiTestCase
{
    /** @return list<array{string, string}> */
    public static function addresses(): array
    {
        return [
            ['POST', '/mcp'],
            ['GET', '/.well-known/oauth-protected-resource'],
            ['GET', '/.well-known/oauth-protected-resource/mcp'],
            ['GET', '/.well-known/oauth-authorization-server'],
            ['POST', '/oauth/register'],
            ['POST', '/oauth/token'],
            ['GET', '/oauth/authorize'],
        ];
    }

    #[DataProvider('addresses')]
    public function testOffMeans404(string $method, string $path): void
    {
        app(PanelSettings::class)->setAiAccess(false);

        // Any method, so not even a 405 tells a stranger that the address exists.
        foreach (Router::$verbs as $verb) {
            $this->call($verb, $path)->assertNotFound();
        }
        // The router decodes the path, so a check on its raw form could be passed by.
        $this->call($method, str_replace('o', '%6F', $path))->assertNotFound();
    }

    /** The 404 itself is the one any made-up path gets, in both forms. */
    #[DataProvider('addresses')]
    public function testOffLooksLikeNoAddress(string $method, string $path): void
    {
        app(PanelSettings::class)->setAiAccess(false);

        $this->assertSame($this->call($method, '/nothing')->headers->get('Content-Type'), $this->call($method, $path)->headers->get('Content-Type'));
        $json = ['HTTP_ACCEPT' => 'application/json'];
        $this->assertSame(
            str_replace('nothing', ltrim($path, '/'), $this->call($method, '/nothing', server: $json)->json('message')),
            $this->call($method, $path, server: $json)->json('message'),
        );
    }

    public function testOffHidesAllOfMcp(): void
    {
        app(PanelSettings::class)->setAiAccess(false);

        $this->get('/mcp')->assertNotFound();
        $this->delete('/mcp')->assertNotFound();
        $this->postJson('/mcp', [], ['Origin' => 'https://evil.example'])->assertNotFound();
        $this->postJson('/mcp', [], ['MCP-Protocol-Version' => 'nonsense'])->assertNotFound();
    }

    public function testPlainHttpMeans404(): void
    {
        $this->requestOver('http');

        foreach (self::addresses() as [$method, $path]) {
            $this->call($method, $path)->assertNotFound();
        }
    }

    public function testAnotherMethodIsRefused(): void
    {
        $this->get('/oauth/token')->assertMethodNotAllowed()->assertHeader('Allow', 'POST');
        $this->get('/oauth/register')->assertMethodNotAllowed();
        $this->post('/.well-known/oauth-authorization-server')->assertMethodNotAllowed();
    }

    /** An AI app reads JSON, whatever it said it accepts. The approval page is for a browser. */
    public function testErrorsAreJson(): void
    {
        $this->get('/oauth/token')->assertMethodNotAllowed()->assertHeader('Content-Type', 'application/json');
        $this->call('POST', '/oauth/token', server: ['CONTENT_LENGTH' => LimitAiBody::MAX_BYTES + 1])
            ->assertStatus(413)->assertHeader('Content-Type', 'application/json');
        for ($i = 0; $i <= BadTokens::PER_MINUTE; $i++) {
            $last = $this->post('/oauth/token');
        }
        $last->assertTooManyRequests()->assertHeader('Content-Type', 'application/json');

        $this->put('/oauth/authorize')->assertMethodNotAllowed()->assertHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function testMetadata(): void
    {
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->assertExactJson([
            'issuer' => 'https://panel.test',
            'authorization_endpoint' => 'https://panel.test/oauth/authorize',
            'token_endpoint' => 'https://panel.test/oauth/token',
            'registration_endpoint' => 'https://panel.test/oauth/register',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => ['mcp:use'],
        ]);
        foreach (['', '/mcp'] as $path) {
            $this->getJson('/.well-known/oauth-protected-resource'.$path)->assertOk()->assertExactJson([
                'resource' => 'https://panel.test/mcp',
                'authorization_servers' => ['https://panel.test'],
                'scopes_supported' => ['mcp:use'],
            ]);
        }
    }

    /** laravel/mcp builds the 401 header's address from this route, with the request's path as its parameter. */
    public function testTheNestedMetadataRouteTakesOnlyMcp(): void
    {
        $this->assertSame(
            'https://panel.test/.well-known/oauth-protected-resource/mcp',
            route('mcp.oauth.protected-resource.nested', ['path' => 'mcp']),
        );
        $this->get('/.well-known/oauth-protected-resource/x')->assertNotFound();
        $this->get('/.well-known/oauth-protected-resource/mcp/x')->assertNotFound();
    }
}
