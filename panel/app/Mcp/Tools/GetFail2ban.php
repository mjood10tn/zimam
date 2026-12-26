<?php

namespace App\Mcp\Tools;

use App\Agent\Commands\Fail2banStatus;
use App\Models\AiConnection;
use App\Models\Fail2banJail;
use App\Settings\PanelSettings;

/** What Server security shows of fail2ban. */
final class GetFail2ban extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        $status = $this->ask(new Fail2banStatus);
        $running = array_column($status['jails'] ?? [], null, 'name');
        $jails = [];
        foreach (Fail2banJail::settings() as $name => $jail) {
            $banned = $running[$name]['banned'] ?? [];
            $jails[] = [
                'name' => $name,
                'enabled' => $jail['enabled'],
                'max_retry' => $jail['max_retry'],
                'find_time_seconds' => $jail['find_time'],
                'ban_time_seconds' => $jail['ban_time'],
                'banned' => $status === null ? null : array_map(fn (array $ban): array => ['address' => $ban['address'], 'until' => self::time($ban['until'])], $banned),
                // The agent lists the newest only.
                'banned_total' => $status === null ? null : ($running[$name]['total'] ?? count($banned)),
            ];
        }

        return [
            'installed' => $status['installed'] ?? null,
            'running' => $status['running'] ?? null,
            'jails' => $jails,
            // As saved. The form offers the visitor's own address while nothing is, and here that would be the AI provider's (D4).
            'never_ban' => app(PanelSettings::class)->fail2banIgnore() ?? [],
            'cloudflare' => app(PanelSettings::class)->cloudflare()['enabled'],
        ];
    }
}
