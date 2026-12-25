<?php

namespace Tests\Feature\Monitoring;

use App\Agent\AgentClient;
use App\Agent\Commands\SystemMetrics;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\FakeAgentClient;
use App\Filament\Pages\Monitoring;
use App\Filament\Widgets\LiveMetrics;
use App\Filament\Widgets\MetricChart;
use App\Filament\Widgets\ServiceStates;
use App\Models\User;
use App\Support\MetricWarnings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\Support\MetricSamples;
use Tests\TestCase;

/** The Monitoring page: live values every 5 s, charts, service states and warnings (§7.3, §7.5). */
final class MonitoringPageTest extends TestCase
{
    use MetricSamples;
    use RefreshDatabase;

    private FakeAgentClient $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-01 03:41:20', 'UTC'));
        $this->agent = new FakeAgentClient;
        $this->app->instance(AgentClient::class, $this->agent);
        $user = User::factory()->create();
        $user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save();
        $this->actingAs($user);
    }

    public function testPageShowsLiveValuesChartsAndServices(): void
    {
        $html = $this->get('/admin/monitoring')->assertOk()->assertSeeInOrder([
            '<h1 class="zimam-opening-title">Monitoring</h1>',
            'Load and services are normal.',
            'Read at 03:41:20, every 5 seconds.',
            'Up for 11 days, 19 h.',
            'CPU', 'Load 0.42, 0.31, 0.27',
            'Memory', '31%', '2.8 of 4 GiB available',
            'Swap', '5%', '102.4 MiB of 2 GiB used',
            'Disk /', '42%', '16 of 40 GiB used, 8% of inodes',
            'Disk /boot/efi', '6%', '6 of 100 MiB used',
            'Network',
            'Services', 'nginx.service', 'Active',
            'Charts', 'Last hour', 'Last 24 hours', 'Last 7 days',
        ], false)->getContent();
        $this->assertSame(1, substr_count($html, '<h1'), 'the opening holds the only page heading');
    }

    /** Every disk has its meter, also one far below its limit; a server without swap says so in the memory's note. */
    public function testEveryDiskHasAMeter(): void
    {
        $this->agent->changeMetrics(function (array $m): array {
            $m['disks'][] = ['mount' => '/srv', 'fs_type' => 'xfs', 'total_bytes' => 1000, 'used_bytes' => 100, 'available_bytes' => 900, 'inodes_total' => 0, 'inodes_free' => 0];
            $m['memory']['swap_total_bytes'] = $m['memory']['swap_free_bytes'] = 0;

            return $m;
        });

        Livewire::test(LiveMetrics::class)
            ->assertSeeInOrder(['2.8 of 4 GiB available, no swap', 'Disk /', 'Disk /srv', '10%', '100 of 1000 B used'])
            ->assertDontSee('Swap')
            ->assertDontSee('100 of 1000 B used,');
    }

    /** What isn't running stands first among the services, and each warning links to the page that settles it. */
    public function testProblemsComeFirst(): void
    {
        $this->agent->changeMetrics(function (array $m): array {
            $m['disks'][0] = array_replace($m['disks'][0], ['used_bytes' => 900, 'available_bytes' => 100]);
            $m['services'][3]['active_state'] = 'failed';

            return $m;
        });
        $failed = $this->agent->call(new SystemMetrics)->data['services'][3]['unit'];

        Livewire::test(LiveMetrics::class)
            ->assertSee('Two things need attention.')
            ->assertSeeInOrder(["{$failed} is failed", 'Critical', 'Disk / is 90% full', 'Open Logs']);
        Livewire::test(ServiceStates::class)->assertSeeInOrder([$failed, 'Failed', 'nginx.service', 'Active']);
    }

    /** One control sets the range of every chart; a range the panel doesn't know is the last hour. */
    public function testOneRangeForAllCharts(): void
    {
        $this->travelTo(Carbon::parse('2026-11-01 04:00:00', 'UTC'));
        $this->sample(now()->subHours(3), load1: 7.0);
        $this->sample(now()->subMinutes(3), load1: 1.0);
        $loads = fn (?array $filters): array => (new ReflectionMethod(MetricChart::class, 'getData'))
            ->invoke(Livewire::test(MetricChart::class, ['metric' => 'load', 'pageFilters' => $filters])->instance())['datasets'][0]['data'];

        $this->assertSame([1.0], $loads(null));
        $this->assertSame([7.0, 1.0], $loads(['range' => 'day']));
        $this->assertSame([1.0], $loads(['range' => 'year']));
        $this->assertSame([1.0], $loads(['range' => ['day']]));

        Livewire::test(Monitoring::class)
            ->assertSet('filters.range', 'hour')
            ->assertSeeHtml('type="radio"')
            ->set('filters.range', 'week')
            ->assertSet('filters.range', 'week');
        Livewire::test(MetricChart::class, ['metric' => 'load'])->assertDontSeeHtml('<select');
    }

    /** Before the scheduler's first sample a chart says why it is blank. */
    public function testChartWithoutSamples(): void
    {
        Livewire::test(MetricChart::class, ['metric' => 'cpu'])->assertSee('No samples yet.');
        $this->sample(now()->subMinutes(2));
        $this->sample(now()->subMinute());
        Livewire::test(MetricChart::class, ['metric' => 'cpu'])->assertDontSee('No samples yet.');
    }

    /** While the agent is down the page keeps the last reading, struck through, and says so under the headline. */
    public function testAgentDown(): void
    {
        $this->get('/admin/monitoring')->assertOk()->assertDontSee(__('zimam.agent.banner.heading'));
        $this->agent->respond('agent.version', new AgentUnavailable('connect: no such file'));
        $this->agent->respond('system.metrics', new AgentUnavailable('connect: no such file'));
        $this->travel(11)->seconds();
        $this->app->forgetScopedInstances();

        $html = $this->get('/admin/monitoring')->assertOk()
            ->assertSeeInOrder(['Agent unreachable.', 'As last read at 03:41:20. Waiting for the agent.', '<s>42%</s>', __('zimam.agent.banner.heading')], false)
            ->getContent();
        $this->assertSame(1, substr_count($html, __('zimam.agent.banner.heading')));
    }

    public function testNoReadingYet(): void
    {
        $this->agent->respond('agent.version', new AgentUnavailable('connect: no such file'));
        $this->agent->respond('system.metrics', new AgentUnavailable('connect: no such file'));

        Livewire::test(LiveMetrics::class)
            ->assertSee('Agent unreachable.')
            ->assertSee('No reading from the agent yet.')
            ->assertDontSeeHtml('zimam-meter');
    }

    /** Disk over 85%, memory under 10% and a service not active warn; exactly at the line doesn't. */
    public function testWarningThresholds(): void
    {
        $at = CarbonImmutable::now();
        $metrics = $this->agent->call(new SystemMetrics)->data;
        $this->assertSame([], MetricWarnings::from($metrics, $at), 'the fake server is healthy');

        $disk = fn (int $used): array => ['mount' => '/srv', 'fs_type' => 'xfs', 'total_bytes' => 1000, 'used_bytes' => $used, 'available_bytes' => 1000 - $used, 'inodes_total' => 0, 'inodes_free' => 0];
        $atLine = array_replace($metrics, [
            'disks' => [$disk(850)],
            'memory' => ['total_bytes' => 1000, 'available_bytes' => 100, 'swap_total_bytes' => 0, 'swap_free_bytes' => 0],
        ]);
        $this->assertSame([], MetricWarnings::from($atLine, $at));

        $over = array_replace($metrics, [
            'disks' => [$disk(851)],
            'memory' => ['total_bytes' => 1000, 'available_bytes' => 99, 'swap_total_bytes' => 0, 'swap_free_bytes' => 0],
            'services' => [
                ['unit' => 'nginx.service', 'active_state' => 'failed', 'unit_file_state' => 'enabled'],
                ['unit' => 'certbot.timer', 'active_state' => 'inactive', 'unit_file_state' => 'enabled'],
                ['unit' => 'zimam-agent.socket', 'active_state' => 'active', 'unit_file_state' => 'enabled'],
            ],
        ]);
        $warnings = MetricWarnings::from($over, $at);
        $this->assertSame(
            ['Disk /srv is 85% full', 'Only 9% of memory is available', 'nginx.service is failed', 'certbot.timer is inactive'],
            array_column($warnings, 'title'),
        );
        $this->assertSame(['warning', 'warning', 'critical', 'warning'], array_column($warnings, 'severity'));

        // The Monitoring page and the dashboard show them.
        $this->agent->changeMetrics(fn (array $m): array => array_replace($m, ['disks' => [$disk(900)]]));
        $this->agent->changeMetrics(function (array $m): array {
            $m['services'][0]['active_state'] = 'failed';

            return $m;
        });
        $this->travel(5)->seconds();
        $this->get('/admin/monitoring')->assertOk()
            ->assertSee('Disk /srv is 90% full')
            ->assertSee('nginx.service is failed');
        $this->get('/admin')->assertOk()
            ->assertSee('One critical, one warning.')
            ->assertSeeInOrder(['nginx.service is failed', 'Critical', 'Disk /srv is 90% full', 'Warning']);
    }

    /** Live values come from a direct system.metrics call every 5 s; CPU and network rates from two calls. */
    public function testLivePolling(): void
    {
        $component = Livewire::test(LiveMetrics::class)
            ->assertSeeHtml('wire:poll.5s')
            ->assertSee('Measuring…');
        $this->assertSame(1, $this->metricsCalls());

        $this->travel(5)->seconds();
        // The fake's counters move on 1000 ticks a call, 150 of them busy, and 250,000 bytes in.
        $component->call('$refresh')->assertSee('15%')->assertSee('48.8 KiB/s in');
        $this->assertSame(2, $this->metricsCalls());

        // Services poll too, sharing the same answer within its 4 seconds.
        Livewire::test(ServiceStates::class)->assertSeeHtml('wire:poll.5s')->assertSee('zimam-agent.socket');
        $this->assertSame(2, $this->metricsCalls());
    }

    private function metricsCalls(): int
    {
        return count(array_filter($this->agent->calls(), fn (array $call): bool => $call['command'] === 'system.metrics'));
    }
}
