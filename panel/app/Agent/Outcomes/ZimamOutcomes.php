<?php

namespace App\Agent\Outcomes;

use App\Agent\AgentJobStatus;
use App\Agent\JobOutcomes;
use App\Agent\ServerStatus;
use App\Models\AgentJob;
use App\Models\ZimamUpgrade;
use Illuminate\Support\Facades\DB;

/**
 * Upgrades and rollbacks of Zimam itself (R07-D7, D9): the history row takes
 * the outcome, and the cached status is read again, since the agent's
 * version and the update it offers changed. A failed one is also told as a
 * failed job (Notify).
 */
final class ZimamOutcomes
{
    public static function register(JobOutcomes $outcomes): void
    {
        foreach (['zimam.upgrade', 'zimam.rollback'] as $command) {
            $outcomes->register($command, function (AgentJob $job, AgentJobStatus $status): void {
                $upgrade = $job->related;
                if ($upgrade instanceof ZimamUpgrade) {
                    $ok = $status->status === AgentJob::SUCCEEDED;
                    $upgrade->update([
                        'status' => $ok ? ZimamUpgrade::SUCCEEDED : ZimamUpgrade::FAILED,
                        'error_message' => $ok ? null : $status->message,
                        'started_at' => $status->startedAt ?? $upgrade->started_at,
                        'finished_at' => now(),
                    ]);
                }
                DB::afterCommit(fn () => ServerStatus::fresh());
            });
        }
        foreach (['zimam.refresh_updates', 'zimam.channel'] as $command) {
            $outcomes->register($command, function (): void {
                DB::afterCommit(fn () => ServerStatus::fresh());
            });
        }
    }
}
