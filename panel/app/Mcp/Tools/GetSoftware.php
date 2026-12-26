<?php

namespace App\Mcp\Tools;

use App\Actions\SyncPhpVersions;
use App\Agent\AgentHealth;
use App\Agent\ServerStatus;
use App\Models\AiConnection;
use App\Models\PhpVersion;
use App\Models\ServerService;

/** What the MySQL, Cache, Node.js and PHP versions pages say is installed, and what can be. */
final class GetSoftware extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        // As the PHP versions page does on opening.
        if (app(AgentHealth::class)->isReachable()) {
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
            'node' => $status?->data['node'] ?? null,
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
