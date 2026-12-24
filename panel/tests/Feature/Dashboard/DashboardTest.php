<?php

namespace Tests\Feature\Dashboard;

use App\Agent\FakeAgentClient;
use App\Filament\Pages\Logs;
use App\Filament\Pages\Monitoring;
use App\Filament\Pages\PhpVersions;
use App\Filament\Resources\SiteResource;
use App\Models\Site;
use Tests\Support\MetricSamples;

/**
 * The dashboard reads like a bulletin (docs/design/dashboard-brief.md):
 * a headline counting the warnings in force, one sentence naming them,
 * the issued time, then the warnings and the server summary (§7.3, §7.5).
 */
final class DashboardTest extends DashboardTestCase
{
    use MetricSamples;

    public function testShowsStatus(): void
    {
        $this->useAgent(FakeAgentClient::demo());

        $this->get('/admin')->assertOk()->assertSeeInOrder([
            'Issued 03:41:20 · Next 03:41:30',
            'Server',
            'Agent', 'zimam-agent 0.1.0, protocol 1',
            'Nginx', '1.28.3',
            'PHP', '8.3, 8.4 (default), 8.5 (panel)',
            'Panel domain', 'panel.example.com',
            'Certificates', 'Let’s Encrypt',
            'Reboot', 'Required',
            'Updates', '12 pending, 3 for security, checked 03:16',
        ]);

        $status = $this->statusWith([
            'nginx_version' => '',
            'php' => ['installed' => [['version' => '8.5', 'fpm_active' => true], ['version' => '8.3', 'fpm_active' => true]], 'default' => '8.5', 'panel' => '8.5', 'available' => []],
            'acme_directory' => 'https://acme-staging-v02.api.letsencrypt.org/directory',
            'reboot_required' => false,
            'updates' => ['total' => null, 'security' => null, 'checked_at' => null],
        ]);
        $this->agent->respond('system.status', $status);
        $this->travel(11)->seconds();

        $this->get('/admin')->assertOk()->assertSeeInOrder([
            'Nginx', 'Version unknown',
            'PHP', '8.3, 8.5 (default, panel)',
            'Certificates', 'Let’s Encrypt staging',
            'Reboot', 'Not required',
            'Updates', 'Not checked yet',
        ]);
    }

    /** The last good status stays, with its time, while the agent is down (§12). */
    public function testShowsCachedStatusWhenAgentDown(): void
    {
        $this->useAgent(FakeAgentClient::demo());
        $this->get('/admin')->assertOk()->assertSee('Two warnings in force.');

        $this->travel(3)->minutes();
        $this->agentDown();

        $this->get('/admin')->assertOk()
            ->assertSee('Agent unreachable.')
            ->assertSee('Last report at 03:41:20: reboot required. 3 security updates pending.')
            ->assertSee('Waiting for the agent')
            ->assertSee('As last reported at 03:41:20.')
            ->assertSee('1.28.3')
            ->assertSee('12 pending, 3 for security')
            ->assertDontSee('Issued 03:44');
        $this->assertSame(1, $this->statusCalls(), 'asked a dead agent for its status');

        $this->flushCache();
        $this->get('/admin')->assertOk()
            ->assertSee('Agent unreachable.')
            ->assertSee('No report from the agent yet.')
            ->assertDontSee('1.28.3');
    }

    public function testWarnings(): void
    {
        $this->get('/admin')->assertOk()
            ->assertSee('No warnings.')
            ->assertSee('Nothing needs your attention.')
            ->assertSee('None pending, checked 03:31')
            ->assertDontSee('Reboot required')
            ->assertDontSee('in force');

        $this->agent->respond('system.status', $this->statusWith(['reboot_required' => true]));
        $this->travel(11)->seconds();
        $this->get('/admin')->assertOk()
            ->assertSee('One warning in force.')
            ->assertSee('Reboot required.');

        $this->useAgent(FakeAgentClient::demo());
        $this->travel(11)->seconds();
        $this->get('/admin')->assertOk()
            ->assertSee('Two warnings in force.')
            ->assertSee('Reboot required. 3 security updates pending.')
            ->assertSeeInOrder(['Reboot required', 'Warning', '3 security updates pending', 'Warning', 'checked 03:16']);

        $this->agentDown();
        $this->get('/admin')->assertOk()
            ->assertSee('Agent unreachable.')
            ->assertSee(__('zimam.agent.banner.heading'));
    }

    /** The bulletin's headline is the page's one heading; Filament's "Dashboard" heading is gone. */
    public function testHeadlineIsThePageHeading(): void
    {
        $html = $this->get('/admin')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertMatchesRegularExpression('/<h1 class="zimam-headline">\s*No warnings\.\s*<\/h1>/', $html);
    }

    /** A stale value keeps its time, struck through, in the age column (DESIGN.md). */
    public function testStaleServerFactsStrikeTheirTime(): void
    {
        $this->get('/admin')->assertOk()->assertDontSee('<s>03:41:20</s>', false);

        $this->agentDown();

        $this->get('/admin')->assertOk()
            ->assertSee('<s>Issued 03:41:20</s>', false)
            ->assertSee('<span class="zimam-age"><s>03:41:20</s></span>', false);
    }

    /** A page left open refreshes every widget, so none looks fresher than the bulletin. */
    public function testEveryWidgetRefreshesEvery10Seconds(): void
    {
        $this->assertSame(5, substr_count($this->get('/admin')->assertOk()->getContent(), 'wire:poll.10s'));
    }

    /** The load stands beside the headline; CPU is measured from the scheduler's last sample. */
    public function testMeters(): void
    {
        $this->sample(now()->subSeconds(40), ['user' => 0, 'nice' => 0, 'system' => 0, 'idle' => 0, 'iowait' => 0]);
        $this->agent->changeMetrics(function (array $m): array {
            $disk = fn (string $mount, int $used): array => ['mount' => $mount, 'fs_type' => 'ext4', 'total_bytes' => 100 * 1024 ** 3, 'used_bytes' => $used * 1024 ** 3, 'available_bytes' => (100 - $used) * 1024 ** 3, 'inodes_total' => 0, 'inodes_free' => 0];

            return array_replace($m, [
                'cpu' => ['user' => 100, 'nice' => 0, 'system' => 25, 'idle' => 875, 'iowait' => 0, 'irq' => 0, 'softirq' => 0, 'steal' => 0],
                'disks' => [$disk('/', 42), $disk('/boot', 30), $disk('/srv', 91)],
            ]);
        });

        $this->get('/admin')->assertOk()
            ->assertSeeInOrder([
                'One warning in force.',
                'CPU', '12%', 'Load 0.42, 0.31, 0.27',
                'Memory', '31%', '2.8 of 4 GiB available', 'Limit 90%',
                'Disk /', '42%', '42 of 100 GiB used', 'Limit 85%',
                'Disk /srv', '91%', 'Over the limit of 85%',
            ])
            ->assertDontSee('Disk /boot')
            ->assertSee('href="'.Monitoring::getUrl().'"', false);
    }

    /** Without a sample to measure from, and before the first reading. */
    public function testMetersWithoutAReading(): void
    {
        $this->get('/admin')->assertOk()->assertSeeInOrder(['CPU', 'Measuring…', 'Memory']);

        $this->agentDown();
        $this->flushCache();
        $this->get('/admin')->assertOk()->assertDontSee('zimam-meter', false);
    }

    /** One line while every service runs; the list opens itself with the problem first. */
    public function testServicesFold(): void
    {
        $open = '/<details class="zimam-fold"\s+open/';
        $html = $this->get('/admin')->assertOk()->assertSee('services running')->getContent();
        $this->assertDoesNotMatchRegularExpression($open, $html);

        $this->agent->changeMetrics(function (array $m): array {
            $m['services'][1]['active_state'] = 'failed';

            return $m;
        });
        $this->travel(11)->seconds();
        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertMatchesRegularExpression($open, $html);
        $fold = substr($html, (int) strpos($html, '<details class="zimam-fold"'));
        $this->assertLessThan(strpos($fold, 'zimam-agent.socket'), strpos($fold, 'Failed'));
    }

    public function testShortcuts(): void
    {
        $this->site('shop');

        $this->get('/admin')->assertOk()
            ->assertSee('href="'.SiteResource::getUrl('create').'"', false)
            ->assertSee('href="'.PhpVersions::getUrl().'"', false);
    }

    /** Each warning leads to the page that settles it, and only the first one's button is the primary one. */
    public function testWarningActions(): void
    {
        $shop = $this->site('shop', 6);
        $this->agent->changeMetrics(function (array $m): array {
            $m['disks'][0] = ['mount' => '/', 'fs_type' => 'ext4', 'total_bytes' => 1000, 'used_bytes' => 900, 'available_bytes' => 100, 'inodes_total' => 0, 'inodes_free' => 0];

            return $m;
        });

        $html = $this->get('/admin')->assertOk()->assertSeeInOrder(['The certificate for shop expires in 6 days', 'Open site', 'Disk / is 90% full', 'Open Logs'])->getContent();
        $list = substr($html, (int) strpos($html, 'class="zimam-warnings"'));
        $list = substr($list, 0, (int) strpos($list, '</ul>'));
        $this->assertStringContainsString('href="'.SiteResource::getUrl('view', ['record' => $shop]).'"', $list);
        $this->assertStringContainsString('href="'.Logs::getUrl().'"', $list);
        $this->assertSame(1, substr_count($list, 'fi-color-primary'));
        $this->assertLessThan(strpos($list, 'Open site'), strpos($list, 'fi-color-primary'));
    }

    /** A site that failed to set up or to delete is critical (dashboard brief §2). */
    public function testFailedSiteIsCritical(): void
    {
        $this->site('old', null, ['status' => Site::FAILED, 'last_error' => "nginx -t failed\nline 2"]);

        $this->get('/admin')->assertOk()
            ->assertSee('One critical problem.')
            ->assertSeeInOrder(['Site old failed to set up', 'Critical', 'Open site', 'nginx -t failed'])
            ->assertDontSee('line 2');
    }

    /** The headline stays first: the agent's banner stands under the opening here, and above every other page. */
    public function testBannerStandsUnderTheHeadline(): void
    {
        $this->get('/admin')->assertOk();
        $this->agentDown();

        $html = $this->get('/admin')->assertOk()->assertSeeInOrder(['Agent unreachable.', __('zimam.agent.banner.heading')])->getContent();
        $this->assertSame(1, substr_count($html, 'class="zimam-banner"'));
        $this->get('/admin/logs')->assertOk()->assertSee('class="zimam-banner"', false);
    }

    private function flushCache(): void
    {
        cache()->flush();
        $this->app->forgetScopedInstances();
    }

    private function statusCalls(): int
    {
        return count(array_filter($this->agent->calls(), fn (array $call): bool => $call['command'] === 'system.status'));
    }
}
