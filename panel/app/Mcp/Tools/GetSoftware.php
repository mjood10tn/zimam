<?php

namespace App\Mcp\Tools;

use App\Actions\SyncPhpVersions;
use App\Agent\AgentHealth;
use App\Agent\ServerStatus;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\PhpVersion;
use App\Models\ServerService;

/** What the MySQL, Cache, Node.js and PHP versions pages say is installed, and what can be. */
final class GetSoftware extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        // As the PHP versions page does on opening, but not while a job works on
        // them: the agent's answer may be older than what the job saves.
        if (app(AgentHealth::class)->isReachable() && ! self::changing()) {
            app(SyncPhpVersions::class)->run();
        }
        $status = ServerStatus::current();
        $php = $status?->data['php'] ?? [];
        $installed = array_column($php['installed'] ?? [], null, 'version');
        $available = array_column($php['available'] ?? [], null, 'version');
        $rows = PhpVersion::query()->get()->keyBy('version');
        $versions = array_unique(array_map(strval(...), [...array_keys($available), ...array_keys($installed), ...$rows->keys()->all()]));
        sort($versions, SORT_NATURAL);

        return [
            'as_of' => $status?->issuedAt->toIso8601String(),
            'php' => [
                'default' => $php['default'] ?? null,
                'versions' => array_map(fn (string $version): array => [
                    'version' => $version,
                    'installed' => $status === null ? null : isset($installed[$version]),
                    'supported' => $available[$version]['supported'] ?? null,
                    'security_end' => $available[$version]['security_end'] ?? null,
                    'in_use' => $installed[$version]['in_use'] ?? null,
                    // The panel's word on an install or uninstall that runs or failed.
                    'status' => $rows->get($version)?->status,
                ], $versions),
            ],
            'mysql' => self::service($status, ServerService::MYSQL),
            'valkey' => self::service($status, ServerService::VALKEY),
            'node' => self::node($status?->data['node'] ?? null),
        ];
    }

    private static function changing(): bool
    {
        return AgentJob::where('command', 'like', 'php.%')->whereNotIn('status', AgentJob::FINISHED)->exists()
            || PhpVersion::whereIn('status', [PhpVersion::INSTALLING, PhpVersion::UNINSTALLING])->exists();
    }

    /**
     * @param  array<string, mixed>|null  $node
     * @return array<string, mixed>|null
     */
    private static function node(?array $node): ?array
    {
        return $node === null ? null : [
            'installed' => $node['installed'],
            'major' => $node['major'] ?? null,
            'version' => $node['version'] ?? null,
            'available' => array_map(fn (array $release): array => [
                'major' => $release['major'],
                'end_of_life' => $release['end_of_life'],
                'supported' => $release['supported'],
                'recommended' => $release['recommended'],
            ], $node['available'] ?? []),
        ];
    }

    /** @return array<string, mixed>|null null while the agent couldn't say */
    private static function service(?ServerStatus $status, string $name): ?array
    {
        if ($status === null || $status->serviceUnknown($name)) {
            return null;
        }
        $service = $status->service($name);

        return [
            'installed' => $service['installed'] ?? false,
            'version' => ($service['version'] ?? '') === '' ? null : $service['version'],
            'active' => $service['active'] ?? false,
            'status' => ServerService::named($name)?->status,
        ];
    }
}
