<?php

namespace Tests\Feature\Access;

use App\Actions\IssueSetupLink;
use App\Settings\PanelSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The optional panel IP allowlist guards every route, the setup page included (§7.2). */
final class AllowlistTest extends TestCase
{
    use RefreshDatabase;

    public function testBlocksSetupAndPanelFromOtherIp(): void
    {
        $setup = app(IssueSetupLink::class)();
        app(PanelSettings::class)->setPanelIpAllowlist(['203.0.113.0/24', '2001:db8::/32']);

        foreach (['/admin/login', parse_url($setup, PHP_URL_PATH), '/'] as $path) {
            $this->fromIp('198.51.100.7')->get($path)->assertForbidden();
            $this->fromIp('2001:db9::1')->get($path)->assertForbidden();
        }
    }

    public function testAllowsListedCidr(): void
    {
        app(PanelSettings::class)->setPanelIpAllowlist(['203.0.113.0/24', '2001:db8::/32']);

        $this->fromIp('203.0.113.9')->get('/admin/login')->assertOk();
        $this->fromIp('2001:db8::5')->get('/admin/login')->assertOk();
    }

    /** No proxy is trusted: the TCP peer is the client, whatever the headers claim (global rule 13). */
    public function testIgnoresForwardedFor(): void
    {
        app(PanelSettings::class)->setPanelIpAllowlist(['203.0.113.0/24']);

        $this->fromIp('198.51.100.7')
            ->withHeaders(['X-Forwarded-For' => '203.0.113.9', 'X-Real-IP' => '203.0.113.9', 'Forwarded' => 'for=203.0.113.9'])
            ->get('/admin/login')
            ->assertForbidden();
    }

    public function testEmptyAllowsAll(): void
    {
        $this->fromIp('198.51.100.7')->get('/admin/login')->assertOk();
    }

    /** The upgrade health check asks /up from the server itself, whatever the allowlist says. */
    public function testLoopbackMayReadUpPastAllowlist(): void
    {
        app(PanelSettings::class)->setPanelIpAllowlist(['203.0.113.0/24']);

        $this->fromIp('127.0.0.1')->get('/up')->assertOk();
        $this->fromIp('127.0.0.5')->get('/up')->assertOk();
        $this->fromIp('::1')->get('/up')->assertOk();
    }

    public function testUpStaysBlockedFromOtherIps(): void
    {
        app(PanelSettings::class)->setPanelIpAllowlist(['203.0.113.0/24']);

        $this->fromIp('198.51.100.7')->get('/up')->assertForbidden();
    }

    /** The exemption is GET /up from loopback and nothing else. */
    public function testLoopbackExemptionIsNarrow(): void
    {
        app(PanelSettings::class)->setPanelIpAllowlist(['203.0.113.0/24']);

        foreach (['/login', '/admin/login', '/up/x'] as $path) {
            $this->fromIp('127.0.0.1')->get($path)->assertForbidden();
        }
        $this->fromIp('127.0.0.1')->post('/up')->assertForbidden();
        $this->fromIp('127.0.0.1')->call('HEAD', '/up')->assertForbidden();
    }

    /** Only the TCP peer counts: a remote client can't name itself loopback. */
    public function testForwardedHeadersCannotFakeLoopbackForUp(): void
    {
        app(PanelSettings::class)->setPanelIpAllowlist(['203.0.113.0/24']);

        $this->fromIp('198.51.100.7')
            ->withHeaders(['X-Forwarded-For' => '127.0.0.1', 'X-Real-IP' => '127.0.0.1', 'Forwarded' => 'for=127.0.0.1'])
            ->get('/up')
            ->assertForbidden();
    }

    /** @return list<array{string, string}> */
    public static function aiPaths(): array
    {
        return [
            ['POST', '/mcp'],
            ['GET', '/.well-known/oauth-protected-resource'],
            ['GET', '/.well-known/oauth-protected-resource/mcp'],
            ['GET', '/.well-known/oauth-authorization-server'],
            ['POST', '/oauth/register'],
            ['POST', '/oauth/token'],
        ];
    }

    /** AI apps call from their provider's addresses, not the owner's (D3). */
    #[DataProvider('aiPaths')]
    public function testAiPathsSkipTheAllowlist(string $method, string $path): void
    {
        app(PanelSettings::class)->setPanelIpAllowlist(['203.0.113.0/24']);

        foreach ([true, false] as $on) {
            app(PanelSettings::class)->setAiAccess($on);
            $status = $this->fromIp('198.51.100.7')->call($method, 'https://localhost'.$path)->status();
            $this->assertNotSame(403, $status);
        }
    }

    /** The approval page is for the owner's browser. */
    public function testAuthorizeKeepsTheAllowlist(): void
    {
        app(PanelSettings::class)->setPanelIpAllowlist(['203.0.113.0/24']);
        app(PanelSettings::class)->setAiAccess(true);

        foreach (['GET', 'POST', 'DELETE'] as $method) {
            $this->fromIp('198.51.100.7')->call($method, 'https://localhost/oauth/authorize')->assertForbidden();
        }
        $this->assertNotSame(403, $this->fromIp('203.0.113.9')->get('https://localhost/oauth/authorize')->status());
    }

    /** The exempt paths are exact. */
    public function testNearbyPathsKeepTheAllowlist(): void
    {
        app(PanelSettings::class)->setPanelIpAllowlist(['203.0.113.0/24']);
        app(PanelSettings::class)->setAiAccess(true);

        foreach (['/mcp/x', '/MCP', '/oauth/token/x', '/oauth/register2', '/oauth', '/.well-known/oauth-protected-resource/x', '/.well-known/x', '/oauth/token/../authorize', '/oauth/token%2F..%2Fauthorize'] as $path) {
            foreach (['GET', 'POST'] as $method) {
                $this->fromIp('198.51.100.7')->call($method, 'https://localhost'.$path)->assertForbidden();
            }
        }
    }

    /** Requests from $ip: what REMOTE_ADDR, the TCP peer, says. */
    private function fromIp(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }
}
