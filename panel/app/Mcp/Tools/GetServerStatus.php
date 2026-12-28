<?php

namespace App\Mcp\Tools;

use App\Agent\AgentHealth;
use App\Agent\MetricsReading;
use App\Agent\ServerStatus;
use App\Models\AiConnection;
use App\Support\MetricWarnings;

/**
 * The server now, as the Dashboard and Monitoring show it. PHP, databases and
 * updates have rows of their own, so they aren't here.
 */
final class GetServerStatus extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        $status = ServerStatus::current();
        $reading = MetricsReading::current();
        $metrics = $reading?->data;
        $memory = $metrics['memory'] ?? null;
        $available = $memory === null ? null : MetricWarnings::memoryAvailablePercent($memory);

        return [
            'agent_reachable' => app(AgentHealth::class)->isReachable(),
            // Two answers of the agent, each with its own time.
            'as_of' => $reading?->at->toIso8601String(),
            'status_as_of' => $status?->issuedAt->toIso8601String(),
            'agent_version' => $status?->data['agent_version'] ?? null,
            'nginx_version' => $status?->data['nginx_version'] ?? null,
            'panel_domain' => $status?->data['panel_domain'] ?? null,
            'timezone' => $status?->data['timezone'] ?? null,
            'uptime_seconds' => $metrics === null ? null : (int) $metrics['uptime_seconds'],
            'load' => $metrics['load'] ?? null,
            'memory' => $memory === null ? null : $memory + ['used_percent' => $available === null ? null : round(100 - $available, 1)],
            'disks' => array_map(function (array $disk): array {
                $used = MetricWarnings::diskPercent($disk);

                return [
                    'mount' => $disk['mount'],
                    'total_bytes' => $disk['total_bytes'],
                    'used_bytes' => $disk['used_bytes'],
                    'available_bytes' => $disk['available_bytes'],
                    'used_percent' => $used === null ? null : round($used, 1),
                ];
            }, $metrics['disks'] ?? []),
            'services' => array_map(fn (array $service): array => ['unit' => $service['unit'], 'state' => $service['active_state']], $metrics['services'] ?? []),
        ];
    }
}
