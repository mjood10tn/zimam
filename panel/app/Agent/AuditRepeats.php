<?php

namespace App\Agent;

use Closure;

/**
 * For work that sends one command again and again while the agent is busy
 * (v1.1.0, D7): the audit log gets each outcome of it once in a row, not a
 * line per try. AuditingAgentClient asks here. Bound scoped, so it never
 * outlives its request.
 */
final class AuditRepeats
{
    /** @var array<string, string>|null each command's last outcome, or null when every call counts */
    private ?array $last = null;

    public function during(Closure $work): mixed
    {
        $before = $this->last;
        $this->last = [];
        try {
            return $work();
        } finally {
            $this->last = $before;
        }
    }

    /** Whether $command ended the same way the last time, during the work. */
    public function isRepeat(string $command, string $outcome): bool
    {
        if ($this->last === null) {
            return false;
        }
        $repeat = ($this->last[$command] ?? null) === $outcome;
        $this->last[$command] = $outcome;

        return $repeat;
    }
}
