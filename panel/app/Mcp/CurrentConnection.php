<?php

namespace App\Mcp;

use App\Models\AiConnection;
use Closure;

/**
 * Which AI tool the work in hand is for, or none when the owner does it
 * (D8). Every job and audit row made meanwhile carries its id. Bound scoped,
 * so it never outlives its request.
 */
final class CurrentConnection
{
    private ?AiConnection $connection = null;

    public function get(): ?AiConnection
    {
        return $this->connection;
    }

    public function id(): ?int
    {
        return $this->connection?->id;
    }

    public function set(?AiConnection $connection): void
    {
        $this->connection = $connection;
    }

    /** Runs $work as $connection, then puts the earlier one back. */
    public function during(AiConnection $connection, Closure $work): mixed
    {
        $before = $this->connection;
        $this->connection = $connection;
        try {
            return $work();
        } finally {
            $this->connection = $before;
        }
    }
}
