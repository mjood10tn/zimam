<?php

namespace App\Mcp\Tools;

use App\Models\AiConnection;
use App\Models\MetricSample;
use App\Support\MetricRates;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** What the Monitoring page charts, averaged to at most 60 points per series. */
final class GetMetrics extends ZimamTool
{
    private const POINTS = 60;

    public function schema(JsonSchema $schema): array
    {
        return ['hours' => $schema->integer()->min(1)->max(168)->default(1)->description(__('zimam.ai.tools.get_metrics.hours'))];
    }

    protected function rules(): array
    {
        return ['hours' => ['integer', 'between:1,168']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $hours = (int) ($input['hours'] ?? 1);
        $step = intdiv($hours * 3600, self::POINTS);
        $since = CarbonImmutable::now()->subHours($hours);
        // One step more, for the first point's rates.
        $rows = MetricSample::averaged($since->subSeconds($step), $step);
        $rates = [null, ...MetricRates::series($rows)];

        $points = [];
        foreach ($rows as $i => $row) {
            if ($row['at'] < $since->getTimestamp()) {
                continue;
            }
            $points[] = [
                'bucket' => $row['bucket'],
                'at' => CarbonImmutable::createFromTimestampUTC((int) $row['at'])->toIso8601String(),
                'cpu' => self::round($rates[$i]['cpu'] ?? null, 1),
                'load1' => self::round($row['load1'], 2),
                'load5' => self::round($row['load5'], 2),
                'load15' => self::round($row['load15'], 2),
                'memory' => self::used($row['mem_available'], $row['mem_total']),
                'swap' => self::used($row['swap_free'], $row['swap_total']),
                'rx' => self::round($rates[$i]['rx'] ?? null, 0),
                'tx' => self::round($rates[$i]['tx'] ?? null, 0),
            ];
        }
        $points = array_slice($points, -self::POINTS);
        $series = fn (string $key): array => array_column($points, $key);

        return [
            'hours' => $hours,
            'step_seconds' => $step,
            'times' => $series('at'),
            'cpu_percent' => $series('cpu'),
            'load1' => $series('load1'),
            'load5' => $series('load5'),
            'load15' => $series('load15'),
            'memory_percent' => $series('memory'),
            'swap_percent' => $series('swap'),
            'network_rx_bytes_per_second' => $series('rx'),
            'network_tx_bytes_per_second' => $series('tx'),
            'disks_percent' => (object) self::disks($since, $step, $series('bucket')),
        ];
    }

    /**
     * @param  list<int>  $buckets  the points' buckets
     * @return array<string, list<?float>> each mount's used percentage at those points
     */
    private static function disks(CarbonImmutable $since, int $step, array $buckets): array
    {
        $disks = [];
        foreach (MetricSample::averagedDisks($since->subSeconds($step), $step) as $row) {
            $disks[$row->mount] ??= array_fill_keys($buckets, null);
            if (array_key_exists($row->bucket, $disks[$row->mount])) {
                $disks[$row->mount][$row->bucket] = self::round($row->percent, 1);
            }
        }

        return array_map(array_values(...), $disks);
    }

    private static function used(float $free, float $total): ?float
    {
        return $total > 0 ? round(100 * (1 - $free / $total), 1) : null;
    }

    private static function round(int|float|null $value, int $precision): ?float
    {
        return $value === null ? null : round($value, $precision);
    }
}
