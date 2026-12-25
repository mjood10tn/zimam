<?php

namespace App\Filament\Widgets;

use App\Agent\AgentHealth;
use App\Agent\MetricsReading;
use App\Models\MetricSample;
use App\Support\Bytes;
use App\Support\LoadMeters;
use App\Support\MetricRates;
use App\Support\MetricWarnings;
use Filament\Widgets\Widget;

/**
 * The Monitoring page's opening (§7.3, §7.5): the live values, from a direct
 * system.metrics call every 5 seconds, with the warnings they raise. CPU
 * and network rates need two readings: the first comes from the latest
 * stored sample, so they show at once when the scheduler is sampling.
 */
class LiveMetrics extends Widget
{
    protected static bool $isDiscovered = false;

    protected static ?bool $isLazyLoaded = false;

    protected string $view = 'filament.widgets.live-metrics';

    /** How old a stored sample may be to start the rates from. */
    private const SEED_MINUTES = 10;

    /** @var array{at: int, cpu: array<string, int>, net_rx: int, net_tx: int}|null the reading the rates were last taken from */
    public ?array $previous = null;

    /** @var array{cpu: ?float, rx: ?float, tx: ?float}|null */
    public ?array $rates = null;

    public function mount(): void
    {
        $sample = MetricSample::query()
            ->where('sampled_at', '>=', now()->subMinutes(self::SEED_MINUTES))
            ->latest('sampled_at')
            ->first();
        if ($sample !== null) {
            $this->previous = ['at' => $sample->sampled_at->getTimestamp(), 'cpu' => $sample->cpu, 'net_rx' => $sample->net_rx, 'net_tx' => $sample->net_tx];
        }
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $reading = MetricsReading::current();
        if ($reading !== null) {
            $this->measure($reading);
        }
        $warnings = $reading === null ? [] : Warnings::withActions(MetricWarnings::from($reading->data, $reading->at));
        // Critical first; otherwise as they come.
        usort($warnings, fn (array $a, array $b): int => ($b['severity'] === 'critical') <=> ($a['severity'] === 'critical'));

        return [
            'reading' => $reading,
            'headline' => $this->headline($reading, count($warnings)),
            'meters' => $reading === null ? [] : LoadMeters::all($reading, $this->rates['cpu'] ?? null),
            'network' => $this->network(),
            'uptime' => $reading === null ? '' : $this->uptime((int) $reading->data['uptime_seconds']),
            'warnings' => $warnings,
        ];
    }

    private function headline(?MetricsReading $reading, int $warnings): string
    {
        return match (true) {
            ! app(AgentHealth::class)->isReachable() => __('zimam.dashboard.headline.unreachable'),
            $reading === null => __('zimam.monitoring.live.headline.no_reading'),
            $warnings === 0 => __('zimam.monitoring.live.headline.none'),
            default => trans_choice('zimam.monitoring.live.headline.some', $warnings, ['number' => ucfirst(Warnings::word($warnings))]),
        };
    }

    /** Takes the rates since the previous reading, when this one is newer. */
    private function measure(MetricsReading $reading): void
    {
        $current = [
            'at' => $reading->at->getTimestamp(),
            'cpu' => $reading->data['cpu'],
            'net_rx' => $reading->data['network']['rx_bytes'],
            'net_tx' => $reading->data['network']['tx_bytes'],
        ];
        if ($this->previous !== null && $this->previous['at'] >= $current['at']) {
            return;
        }
        if ($this->previous !== null) {
            $rate = MetricRates::series([$this->previous, $current])[0];
            $this->rates = ['cpu' => $rate['cpu'], 'rx' => $rate['rx'], 'tx' => $rate['tx']];
        }
        $this->previous = $current;
    }

    /** What the network carries a second, or null until two readings tell. */
    private function network(): ?string
    {
        $rx = $this->rates['rx'] ?? null;
        $tx = $this->rates['tx'] ?? null;

        return $rx === null || $tx === null ? null : __('zimam.monitoring.live.network_value', [
            'rx' => __('zimam.monitoring.live.per_second', ['size' => Bytes::format($rx)]),
            'tx' => __('zimam.monitoring.live.per_second', ['size' => Bytes::format($tx)]),
        ]);
    }

    private function uptime(int $seconds): string
    {
        $days = intdiv($seconds, 86400);

        return trans_choice('zimam.monitoring.live.uptime', $days, ['count' => $days, 'hours' => intdiv($seconds % 86400, 3600)]);
    }
}
