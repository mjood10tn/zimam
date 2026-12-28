<?php

namespace App\Agent;

use Carbon\CarbonImmutable;
use Closure;

/**
 * An end for all the agent calls of one piece of work (v1.1.0, D7). A call
 * waits up to 35 seconds for its answer, so several in a row could outlast
 * whoever waits for the work. SocketAgentClient asks here how long each may
 * take. Bound scoped, so it never outlives its request.
 */
final class AgentDeadline
{
    private ?CarbonImmutable $end = null;

    /** Runs $work with an end at most $seconds from now, and never later than one that is set already. */
    public function within(float $seconds, Closure $work): mixed
    {
        $before = $this->end;
        $end = CarbonImmutable::now()->addMilliseconds((int) ($seconds * 1000));
        $this->end = $before === null || $end->lt($before) ? $end : $before;
        try {
            return $work();
        } finally {
            $this->end = $before;
        }
    }

    /** The seconds that are left; below 0 when it is over, null without an end. */
    public function left(): ?float
    {
        return $this->end === null ? null : CarbonImmutable::now()->diffInMilliseconds($this->end) / 1000;
    }

    /** How long a call that may take $seconds may take now, in whole seconds as a stream counts them, and at least one. */
    public function timeout(int $seconds): int
    {
        return $this->end === null ? $seconds : max(1, min($seconds, (int) floor($this->left())));
    }
}
