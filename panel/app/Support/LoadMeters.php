<?php

namespace App\Support;

use App\Agent\MetricsReading;
use App\Models\MetricSample;

/**
 * A system.metrics reading as meters: each value on a 0 to 100 scale with the
 * limit past which it is a warning (MetricWarnings), and a note in units.
 */
final class LoadMeters
{
    /** How old a stored sample may be to measure the CPUs from. */
    private const SEED_MINUTES = 10;

    /** A sample taken with the reading itself is too close to measure from. */
    private const MIN_SECONDS = 5;

    /**
     * The Dashboard's: CPU, memory, the root disk and any other disk over its limit.
     *
     * @return list<array{label: string, value: ?float, limit: ?int, note: string}>
     */
    public static function brief(MetricsReading $reading): array
    {
        $data = $reading->data;
        $disks = array_filter($data['disks'], fn (array $disk): bool => $disk['mount'] === '/' || MetricWarnings::diskPercent($disk) > MetricWarnings::DISK_PERCENT);
        $memory = self::memory($data['memory']);
        $swap = self::swapPercent($data['memory']);
        if ($swap !== null) {
            $memory['note'] .= ', '.__('zimam.dashboard.load.swap_note', ['percent' => (int) floor($swap)]);
        }

        return [self::cpu($data['load'], self::cpuPercent($reading)), $memory, ...array_values(array_map(self::disk(...), $disks))];
    }

    /**
     * @param  array<string, float>  $load
     * @return array{label: string, value: ?float, limit: null, note: string}
     */
    public static function cpu(array $load, ?float $percent): array
    {
        return [
            'label' => __('zimam.dashboard.load.cpu'),
            'value' => $percent,
            'limit' => null,
            'note' => __('zimam.dashboard.load.cpu_note', array_map(fn (float $value): string => number_format($value, 2), $load)),
        ];
    }

    /**
     * @param  array<string, int>  $memory
     * @return array{label: string, value: ?float, limit: int, note: string}
     */
    public static function memory(array $memory): array
    {
        $available = MetricWarnings::memoryAvailablePercent($memory);

        return [
            'label' => __('zimam.dashboard.load.memory'),
            'value' => $available === null ? null : 100 - $available,
            'limit' => 100 - MetricWarnings::MEMORY_AVAILABLE_PERCENT,
            'note' => __('zimam.dashboard.load.memory_note', ['part' => Bytes::partOf($memory['available_bytes'], $memory['total_bytes'])]),
        ];
    }

    /**
     * @param  array<string, mixed>  $disk
     * @return array{label: string, value: float, limit: int, note: string}
     */
    public static function disk(array $disk): array
    {
        return [
            'label' => __('zimam.dashboard.load.disk', ['mount' => $disk['mount']]),
            'value' => MetricWarnings::diskPercent($disk) ?? 0.0,
            'limit' => MetricWarnings::DISK_PERCENT,
            'note' => __('zimam.dashboard.load.disk_note', ['part' => Bytes::partOf($disk['used_bytes'], $disk['total_bytes'])]),
        ];
    }

    /** Used swap, or null on a server without any. @param array<string, int> $memory */
    private static function swapPercent(array $memory): ?float
    {
        return $memory['swap_total_bytes'] > 0
            ? 100.0 * ($memory['swap_total_bytes'] - $memory['swap_free_bytes']) / $memory['swap_total_bytes']
            : null;
    }

    /** How busy the CPUs were from the scheduler's last sample to the reading; null without a recent one. */
    private static function cpuPercent(MetricsReading $reading): ?float
    {
        $sample = MetricSample::query()
            ->whereBetween('sampled_at', [$reading->at->subMinutes(self::SEED_MINUTES), $reading->at->subSeconds(self::MIN_SECONDS)])
            ->latest('sampled_at')
            ->first();

        return $sample === null ? null : MetricRates::cpuPercent($sample->cpu, $reading->data['cpu']);
    }
}
