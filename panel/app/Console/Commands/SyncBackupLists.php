<?php

namespace App\Console\Commands;

use App\Actions\SyncBackupList;
use App\Actions\SyncBackupRuns;
use App\Agent\Exceptions\AgentException;
use App\Models\BackupPlan;
use Illuminate\Console\Command;

/**
 * Daily: makes each plan's succeeded runs match the backups on its
 * destination, so a backup stays restorable while it exists. The agent's
 * run records are read first, so a recent backup has its real row before
 * the list is compared. A plan whose list can't be read is skipped, with
 * its rows kept; the others go on.
 */
final class SyncBackupLists extends Command
{
    protected $signature = 'zimam:sync-backup-lists';

    protected $description = 'Make the panel\'s succeeded backup runs match the backups on the destinations';

    public function handle(SyncBackupRuns $runs, SyncBackupList $sync): int
    {
        try {
            $runs->run();
        } catch (AgentException $e) {
            $this->warn('The agent did not answer: '.$e->getMessage());

            return self::SUCCESS;
        }
        // A plan being saved or deleted may not exist on the agent.
        foreach (BackupPlan::whereIn('status', [BackupPlan::ACTIVE, BackupPlan::FAILED])->orderBy('id')->get() as $plan) {
            try {
                $sync->run($plan);
            } catch (AgentException $e) {
                $this->warn("Plan {$plan->key} was left as it is: ".$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
