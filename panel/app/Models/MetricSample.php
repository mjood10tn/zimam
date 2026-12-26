<?php

namespace App\Models;

use App\Support\MetricRates;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One minute's system.metrics (§7.5, §7.6): CPU and network counters as the
 * agent reported them, load, memory and swap, each mount's use and each
 * monitored service's state, and each worker's restarts (v0.4.0). Written once, pruned after seven days.
 *
 * @property CarbonImmutable $sampled_at
 * @property array<string, int> $cpu
 * @property list<array<string, mixed>> $disks
 * @property list<array{unit: string, active_state: string, unit_file_state: string}> $services
 * @property list<array{site: string, worker: string, restarts: int, failing: bool, failed: bool}>|null $workers
 */
class MetricSample extends Model
{
    /** Samples are kept this long (§7.5). */
    public const KEEP_DAYS = 7;

    public $timestamps = false;

    protected $fillable = [
        'sampled_at', 'cpu', 'load1', 'load5', 'load15', 'mem_total', 'mem_available',
        'swap_total', 'swap_free', 'disks', 'net_rx', 'net_tx', 'services', 'workers',
    ];

    protected function casts(): array
    {
        return [
            'sampled_at' => 'immutable_datetime',
            'cpu' => 'array',
            'load1' => 'float',
            'load5' => 'float',
            'load15' => 'float',
            'mem_total' => 'integer',
            'mem_available' => 'integer',
            'swap_total' => 'integer',
            'swap_free' => 'integer',
            'disks' => 'array',
            'net_rx' => 'integer',
            'net_tx' => 'integer',
            'services' => 'array',
            'workers' => 'array',
        ];
    }

    /**
     * The samples since $since averaged over every $seconds, oldest first,
     * each dated by its samples' mean time. Without the disks: averagedDisks()
     * has those.
     *
     * @return list<array<string, mixed>>
     */
    public static function averaged(CarbonInterface $since, int $seconds): array
    {
        $cpu = implode(', ', array_map(fn (string $f): string => "AVG(json_extract(cpu, '$.{$f}')) AS cpu_{$f}", MetricRates::CPU_FIELDS));

        return DB::table('metric_samples')
            ->selectRaw("CAST(strftime('%s', sampled_at) / {$seconds} AS INTEGER) AS bucket, AVG(CAST(strftime('%s', sampled_at) AS INTEGER)) AS at, {$cpu}, AVG(load1) AS load1, AVG(load5) AS load5, AVG(load15) AS load15, AVG(mem_total) AS mem_total, AVG(mem_available) AS mem_available, AVG(swap_total) AS swap_total, AVG(swap_free) AS swap_free, AVG(net_rx) AS net_rx, AVG(net_tx) AS net_tx")
            ->where('sampled_at', '>=', $since)
            ->groupBy('bucket')
            ->orderBy('bucket')
            ->get()
            ->map(function (object $row): array {
                $row = (array) $row;
                $cpu = [];
                foreach (MetricRates::CPU_FIELDS as $field) {
                    $cpu[$field] = (float) $row["cpu_{$field}"];
                }

                return [
                    'bucket' => (int) $row['bucket'],
                    'at' => (float) $row['at'],
                    'cpu' => $cpu,
                    'load1' => (float) $row['load1'],
                    'load5' => (float) $row['load5'],
                    'load15' => (float) $row['load15'],
                    'mem_total' => (float) $row['mem_total'],
                    'mem_available' => (float) $row['mem_available'],
                    'swap_total' => (float) $row['swap_total'],
                    'swap_free' => (float) $row['swap_free'],
                    'net_rx' => (float) $row['net_rx'],
                    'net_tx' => (float) $row['net_tx'],
                ];
            })
            ->all();
    }

    /**
     * Each mount's used percentage in the same buckets, with json_each over
     * the stored disks.
     *
     * @return Collection<int, object{bucket: int, at: int, mount: string, percent: ?float}>
     */
    public static function averagedDisks(CarbonInterface $since, int $seconds): Collection
    {
        return DB::query()
            ->fromRaw('metric_samples, json_each(metric_samples.disks) AS d')
            ->selectRaw("CAST(strftime('%s', sampled_at) / {$seconds} AS INTEGER) AS bucket, MIN(CAST(strftime('%s', sampled_at) AS INTEGER)) AS at, json_extract(d.value, '$.mount') AS mount, AVG(100.0 * json_extract(d.value, '$.used_bytes') / (json_extract(d.value, '$.used_bytes') + json_extract(d.value, '$.available_bytes'))) AS percent")
            ->where('sampled_at', '>=', $since)
            ->groupBy('bucket', 'mount')
            ->orderBy('bucket')
            ->orderBy('mount')
            ->get();
    }

    /**
     * The row for one system.metrics answer.
     *
     * @param  array<string, mixed>  $data  system.metrics's data
     * @return array<string, mixed>
     */
    public static function attributesFrom(array $data): array
    {
        return [
            'cpu' => $data['cpu'],
            'load1' => $data['load']['load1'],
            'load5' => $data['load']['load5'],
            'load15' => $data['load']['load15'],
            'mem_total' => $data['memory']['total_bytes'],
            'mem_available' => $data['memory']['available_bytes'],
            'swap_total' => $data['memory']['swap_total_bytes'],
            'swap_free' => $data['memory']['swap_free_bytes'],
            'disks' => $data['disks'],
            'net_rx' => $data['network']['rx_bytes'],
            'net_tx' => $data['network']['tx_bytes'],
            'services' => $data['services'],
            // Left out by an agent before v0.4.0 and on a server without workers.
            'workers' => $data['workers'] ?? [],
        ];
    }
}
