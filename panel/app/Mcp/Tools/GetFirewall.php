<?php

namespace App\Mcp\Tools;

use App\Models\AiConnection;
use App\Models\FirewallRule;

/** What Server security shows of the firewall. */
final class GetFirewall extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        $status = FirewallRule::readStatus();

        return [
            // Null: the agent didn't answer, and the rules are the last the panel saw.
            'active' => $status['active'] ?? null,
            'rules' => FirewallRule::query()->orderByDesc('locked')->orderBy('key')->get()
                ->map(fn (FirewallRule $rule): array => $rule->spec() + ['locked' => $rule->locked])->all(),
            'external' => $status['external'] ?? null,
        ];
    }
}
