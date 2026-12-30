<?php

namespace App\Console\Commands;

use App\Actions\SyncAutoPatch as Sync;
use App\Agent\Exceptions\AgentException;
use Illuminate\Console\Command;

/**
 * Picks up the automatic patch maintenance started (R07-D10), and upgrades
 * and rollbacks made outside the panel, every 5 minutes; maintenance itself runs every 15.
 * An unreachable agent is tried again next time.
 */
final class SyncAutoPatch extends Command
{
    protected $signature = 'zimam:sync-auto-patch';

    protected $description = 'Record automatic patches, and upgrades and rollbacks made outside the panel';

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
