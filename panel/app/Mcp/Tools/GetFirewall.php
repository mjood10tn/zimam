<?php

namespace App\Mcp\Tools;

use App\Models\AiConnection;
use App\Models\FirewallRule;
use App\Models\GuardedChange;

/** What Server security shows of the firewall. */
final class GetFirewall extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        // While a change is under way the rows stay: this answer may be older than the change.
        $status = FirewallRule::readStatus(sync: ! GuardedChange::starting());

        return [
            // Null: the agent didn't answer, and the rules are the last the panel saw.
            'active' => $status['active'] ?? null,
            'rules' => FirewallRule::query()->inOrder()->get()
                ->map(fn (FirewallRule $rule): array => $rule->spec() + ['locked' => $rule->locked])->all(),
            'external' => isset($status['external']) ? array_map(fn (array $rule): array => [
                'action' => $rule['action'],
                'proto' => $rule['proto'],
                'port' => $rule['port'],
                'from' => $rule['from'],
                'ipv6' => $rule['ipv6'],
            ], $status['external']) : null,
        ];
    }
}
