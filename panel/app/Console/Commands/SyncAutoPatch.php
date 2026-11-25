<?php

namespace App\Console\Commands;

use App\Actions\SyncAutoPatch as Sync;
use App\Agent\Exceptions\AgentException;
use Illuminate\Console\Command;

/**
 * Picks up the automatic patch maintenance started (R07-D10), every 5
 * minutes; maintenance itself runs every 15. An unreachable agent is tried
 * again next time.
 */
final class SyncAutoPatch extends Command
{
    protected $signature = 'zimam:sync-auto-patch';

    protected $description = 'Record and track the automatic patch the agent started';

    public function handle(Sync $sync): int
    {
        try {
            $sync->run();
        } catch (AgentException $e) {
            $this->warn('The agent did not answer: '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
