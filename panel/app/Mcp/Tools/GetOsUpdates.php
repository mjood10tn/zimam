<?php

namespace App\Mcp\Tools;

use App\Agent\ServerStatus;
use App\Models\AiConnection;
use App\Models\OsUpdateRun;

/** What Server security shows of the system's updates. */
final class GetOsUpdates extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        $status = ServerStatus::current();
        $updates = $status?->data['updates'] ?? [];
        [$runs, $more] = $this->newest(OsUpdateRun::query()->latest('id'), OsUpdateRun::LISTED);

        return [
            'as_of' => $status?->issuedAt->toIso8601String(),
            'updates' => is_int($updates['total'] ?? null)
                ? ['total' => $updates['total'], 'security' => $updates['security'], 'checked_at' => self::time($updates['checked_at'] ?? null)]
                : null,
            'reboot_required' => $status?->data['reboot_required'] ?? null,
            'reboot_scheduled' => self::time($status?->rebootScheduled()),
            'automatic' => isset($status?->data['auto_updates']) ? [
                'enabled' => $status->data['auto_updates']['enabled'],
                'auto_reboot' => $status->data['auto_updates']['auto_reboot'],
                'reboot_time' => $status->data['auto_updates']['reboot_time'] ?? null,
            ] : null,
            'runs' => $runs->map(fn (OsUpdateRun $run): array => [
                'scope' => $run->scope,
                'status' => $run->status,
                'upgraded' => $run->upgraded,
                'restarted' => $run->restarted,
                'reboot_required' => $run->reboot_required,
                'started_at' => self::time($run->started_at),
                'finished_at' => self::time($run->finished_at),
            ])->all(),
            'more_runs' => $more,
        ];
    }
}
