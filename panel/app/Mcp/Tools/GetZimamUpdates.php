<?php

namespace App\Mcp\Tools;

use App\Mcp\LogText;
use App\Models\AiConnection;
use App\Models\ZimamUpgrade;

/** What the Updates page shows of Zimam's own releases. */
final class GetZimamUpdates extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        $updates = ZimamUpgrade::releases();
        [$history, $more] = $this->newest(ZimamUpgrade::query()->newestFirst(), ZimamUpgrade::LISTED);
        $running = ZimamUpgrade::running();
        $row = fn (ZimamUpgrade $upgrade): array => [
            'from' => $upgrade->from_version,
            'to' => $upgrade->to_version,
            'trigger' => $upgrade->trigger,
            'status' => $upgrade->status,
            'error' => $upgrade->error_message === null ? null : LogText::mask($upgrade->error_message),
            'started_at' => self::time($upgrade->started_at),
            'finished_at' => self::time($upgrade->finished_at),
        ];

        return [
            'installed' => $updates['installed'] ?? null,
            'previous' => $updates['previous'] ?? null,
            'rollback_offered' => $updates['rollback_offered'] ?? null,
            'channel' => $updates['channel'] ?? null,
            'available' => array_map(fn (array $release): array => ['version' => $release['version'], 'notes_url' => $release['notes_url'] ?? null], $updates['available'] ?? []),
            'checked_at' => self::time($updates['checked_at'] ?? null),
            'refresh_error' => ($updates['refresh_error'] ?? '') === '' ? null : LogText::mask($updates['refresh_error']),
            'auto_patch' => isset($updates['auto_patch']) ? [
                'enabled' => $updates['auto_patch']['enabled'],
                'window_start' => $updates['auto_patch']['window_start'],
                'window_hours' => $updates['auto_patch']['window_hours'],
            ] : null,
            'running' => $running === null ? null : $row($running),
            'history' => $history->map($row)->all(),
            'more_history' => $more,
        ];
    }
}
