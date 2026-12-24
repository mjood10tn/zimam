<?php

namespace Tests\Feature\Security;

use App\Agent\AgentClient;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\FakeAgentClient;
use App\Filament\Pages\Security;
use App\Filament\Pages\ServerSecurity;
use App\Jobs\TrackAgentJob;
use App\Models\AgentJob;
use App\Models\Certificate;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** security.check's findings, the Security screen and the daily run (§7.3, §9.7). */
final class SecurityChecksTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgentClient $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-11-03 09:00:00', 'UTC'));
        $this->agent = new FakeAgentClient;
        $this->app->instance(AgentClient::class, $this->agent);
        $user = User::factory()->create();
        $user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save();
        $this->actingAs($user);
    }

    private function site(string $name = 'shop', string $status = Site::ACTIVE): Site
    {
        $site = Site::create(['name' => $name, 'type' => Site::PHP, 'php_version' => '8.5', 'status' => $status]);
        $site->domains()->create(['hostname' => "{$name}.example.com", 'is_primary' => true]);
        $site->securitySettings()->create();

        return $site;
    }

    private function trackAll(): void
    {
        foreach (AgentJob::all() as $job) {
            for ($i = 0; $i < 10 && ! $job->refresh()->isFinished(); $i++) {
                $track = (new TrackAgentJob($job->fresh()))->withFakeQueueInteractions();
                app()->call([$track, 'handle']);
            }
        }
    }

    /** @param list<array{check: string, status: string, detail: string, expires_at: ?string}> $findings */
    private function scriptFindings(string $scope, ?string $name, array $findings): void
    {
        $this->agent->scriptJob('security.check', ['running', 'succeeded'], result: array_filter(['scope' => $scope, 'name' => $name, 'findings' => $findings], fn ($v) => $v !== null));
    }

    private function finding(string $check, string $status, string $detail = 'Detail.', ?string $expiresAt = null): array
    {
        return ['check' => $check, 'status' => $status, 'detail' => $detail, 'expires_at' => $expiresAt];
    }

    /** The latest result per (scope, site, check) is kept: a second run replaces the first. */
    public function testFindingsUpserted(): void
    {
        $site = $this->site();
        $this->scriptFindings('site', 'shop', [$this->finding('dotfiles_blocked', 'fail', 'A dotfile answered 200.'), $this->finding('https_redirect', 'pass')]);
        Artisan::call('zimam:run-security-checks', ['--site' => 'shop']);
        $this->trackAll();
        $this->assertSame(2, SecurityFinding::query()->count());

        $this->travel(1)->day();
        $this->scriptFindings('site', 'shop', [$this->finding('dotfiles_blocked', 'pass', 'A dotfile answered 403.'), $this->finding('https_redirect', 'pass')]);
        Artisan::call('zimam:run-security-checks', ['--site' => 'shop']);
        $this->trackAll();

        $this->assertSame(2, SecurityFinding::query()->count());
        $dotfiles = SecurityFinding::query()->where('check', 'dotfiles_blocked')->sole();
        $this->assertSame('pass', $dotfiles->status);
        $this->assertSame('A dotfile answered 403.', $dotfiles->detail);
        $this->assertTrue($dotfiles->site->is($site));
        $this->assertTrue($dotfiles->checked_at->eq(now()));

        // Server findings have no site, and are upserted the same way.
        foreach (['fail', 'warn'] as $status) {
            $this->scriptFindings('server', null, [$this->finding('firewall_active', $status)]);
            Artisan::call('zimam:run-security-checks', ['--server' => true]);
            $this->trackAll();
        }
        $server = SecurityFinding::query()->where('scope', 'server')->sole();
        $this->assertNull($server->site_id);
        $this->assertSame('warn', $server->status);
    }

    /** certificate_valid carries the expiry, which is how the panel learns about renewals (§10). */
    public function testExpiryUpdatedFromFinding(): void
    {
        $site = $this->site();
        $site->certificate()->create(['status' => Certificate::ISSUED, 'expires_at' => now()->addDays(5)]);
        $this->scriptFindings('site', 'shop', [$this->finding('certificate_valid', 'pass', 'Valid.', '2027-02-01T09:00:00Z')]);
        Artisan::call('zimam:run-security-checks', ['--site' => 'shop']);
        $this->trackAll();

        $this->assertSame('2027-02-01 09:00:00', $site->certificate()->sole()->expires_at->utc()->format('Y-m-d H:i:s'));
    }

    /** Run checks now submits the server's checks and every active site's. */
    public function testRunNowSubmitsAll(): void
    {
        $this->site('shop');
        $this->site('blog');
        $this->site('broken', Site::FAILED);

        Livewire::test(Security::class)->callAction('runChecks')->assertNotified(__('zimam.checks.submitted'));

        $submitted = array_values(array_column(array_filter($this->agent->calls(), fn (array $c): bool => $c['method'] === 'submit' && $c['command'] === 'security.check'), 'params'));
        $this->assertEqualsCanonicalizing([['scope' => 'server'], ['scope' => 'site', 'name' => 'blog'], ['scope' => 'site', 'name' => 'shop']], $submitted);
        $this->assertSame(3, AgentJob::query()->where('command', 'security.check')->count());
    }

    public function testScheduledAt0330(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'zimam:run-security-checks'));

        $this->assertCount(1, $events);
        $this->assertSame('30 3 * * *', $events->first()->expression);
    }

    /** Failing checks come first with what they found, then each site's row, then the server's passing checks. */
    public function testSecurityPageShowsFailing(): void
    {
        $site = $this->site();
        $site->certificate()->create(['status' => Certificate::ISSUED, 'expires_at' => now()->addDays(10)]);
        $site->securitySettings()->update(['force_https' => true, 'block_risky_functions' => true, 'password_protection' => true]);
        $this->store('https_redirect', 'pass', 'HTTP answers 301.', $site);
        $this->store('dotfiles_blocked', 'fail', 'A dotfile answered 200.', $site);
        $this->store('reboot_required', 'pass', 'No reboot is needed.');
        $this->store('ssh_password_login', 'warn', 'SSH accepts passwords.');
        $this->store('firewall_active', 'fail', 'UFW isn’t active.');

        $html = $this->get('/admin/security')->assertOk()->assertSeeInOrder([
            '<h1 class="zimam-opening-title">Security checks</h1>',
            'Two checks fail, one warns.',
            'Last checked 3 Nov 09:00.',
            'Run checks now',
            'Firewall active', 'Fail', 'UFW isn’t active.',
            'shop: Dotfiles blocked', 'Fail', 'A dotfile answered 200.',
            'SSH password login off', 'Warning', 'SSH accepts passwords.',
            'Sites',
            'shop', 'shop.example.com', 'HTTPS forced', 'expires 13 Nov 2026',
            'Risky PHP functions blocked, Password protection',
            '1 of 2 pass',
            'Server', '1 of 3 checks pass',
            'No reboot required', 'No reboot is needed.',
        ], false)->assertDontSee('HTTP answers 301.')->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertMatchesRegularExpression('/<details class="zimam-fold"(?![^>]*open)/', $html, 'the passing checks are folded');
    }

    public function testHeadlineCountsWhatDoesNotPass(): void
    {
        $this->get('/admin/security')->assertSee('Not checked yet.')->assertDontSee('Last checked');
        $this->store('firewall_active', 'pass');
        $this->get('/admin/security')->assertSee('Every check passes.')->assertSee('1 of 1 checks pass')->assertDontSeeHtml('zimam-warnings');
        $this->store('fail2ban_active', 'inconclusive');
        $this->get('/admin/security')->assertSee('One check was inconclusive.')->assertSeeInOrder(['fail2ban running', 'Inconclusive']);
        $this->store('ssh_root_login', 'warn');
        $this->get('/admin/security')->assertSee('One check warns on this server.');
        $this->store('ssh_password_login', 'fail');
        $this->get('/admin/security')->assertSee('One check fails, one warns.');
        SecurityFinding::query()->where('status', 'warn')->update(['status' => 'fail']);
        $this->get('/admin/security')->assertSee('Two checks fail on this server.');
    }

    /** A site nobody checked yet says so, and a domain as long as DNS allows stays whole in its title. */
    public function testSiteRows(): void
    {
        $this->site('blog');
        $long = implode('.', array_fill(0, 4, str_repeat('a', 61))).'.test';
        $shop = $this->site('shop');
        $shop->domains()->update(['hostname' => $long]);
        $this->store('certificate_valid', 'pass', 'x', $shop);
        $this->site('wiki')->securitySettings()->delete();

        $this->get('/admin/security')->assertOk()
            ->assertSeeInOrder(['blog', 'HTTP only', 'Security headers', 'Not checked', 'shop', '1 of 1 pass', 'wiki', 'No protections', 'Not checked'])
            ->assertSeeHtml('title="'.$long.'"')
            ->assertDontSee(">{$long}<", false);
    }

    /** While the agent is down the page says so once, under its headline, and keeps the stored findings. */
    public function testAgentDown(): void
    {
        $this->store('firewall_active', 'fail', 'UFW isn’t active.');
        $this->agent->respond('agent.version', new AgentUnavailable('connect: no such file'));

        $html = $this->get('/admin/security')->assertOk()
            ->assertSeeInOrder(['One check fails on this server.', __('zimam.agent.banner.heading'), 'UFW isn’t active.'])
            ->getContent();
        $this->assertSame(1, substr_count($html, __('zimam.agent.banner.heading')));
        Livewire::test(Security::class)->assertActionDisabled('runChecks');
    }

    private function store(string $check, string $status, string $detail = 'x', ?Site $site = null): void
    {
        SecurityFinding::query()->create(['scope' => $site === null ? 'server' : 'site', 'site_id' => $site?->id, 'check' => $check, 'status' => $status, 'detail' => $detail, 'checked_at' => now()]);
    }

    /** A failing SSH or firewall check links to the form that fixes it (R06-D10). */
    public function testCheckLinksToForm(): void
    {
        $now = now();
        $this->assertSame([], array_diff(SecurityFinding::FIXED_IN, ['firewall', 'ssh', 'fail2ban', 'cloudflare', 'updates']), 'the sections of Server security');
        foreach (['ssh_password_login' => 'warn', 'ssh_root_login' => 'pass', 'firewall_active' => 'fail', 'fail2ban_active' => 'warn', 'cloudflare_ranges_fresh' => 'warn', 'reboot_required' => 'warn'] as $check => $status) {
            SecurityFinding::create(['scope' => 'server', 'check' => $check, 'status' => $status, 'detail' => 'x', 'checked_at' => $now]);
        }

        $html = $this->get('/admin/security')->assertOk()->getContent();

        $this->assertStringContainsString(ServerSecurity::getUrl().'#ssh', $html);
        $this->assertStringContainsString(ServerSecurity::getUrl().'#firewall', $html);
        $this->assertStringContainsString(ServerSecurity::getUrl().'#fail2ban', $html);
        $this->assertStringContainsString(ServerSecurity::getUrl().'#cloudflare', $html);
        $this->assertStringContainsString(ServerSecurity::getUrl().'#updates', $html);
        $this->assertSame(1, substr_count($html, __('zimam.checks.fix.ssh')), 'only the failing SSH check links');
    }

    /** A check the agent no longer runs (Cloudflare mode turned off) leaves the screen. */
    public function testFindingsTheAgentDroppedAreRemoved(): void
    {
        SecurityFinding::create(['scope' => 'server', 'check' => 'cloudflare_ranges_fresh', 'status' => 'warn', 'detail' => 'old', 'checked_at' => now()]);
        $this->scriptFindings('server', null, [$this->finding('firewall_active', 'pass')]);
        Artisan::call('zimam:run-security-checks', ['--server' => true]);
        $this->trackAll();

        $this->assertSame(['firewall_active'], SecurityFinding::where('scope', 'server')->pluck('check')->all());
    }
}
