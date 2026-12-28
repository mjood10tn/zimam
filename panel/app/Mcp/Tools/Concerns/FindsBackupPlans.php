<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\BackupPlan;
use Illuminate\Validation\ValidationException;

/** A plan by the name the owner knows it by, for the tools that edit and delete one. */
trait FindsBackupPlans
{
    /** The plan when the page's Edit and Delete would take it: nothing of it is being worked on. */
    private function idlePlan(string $key): BackupPlan
    {
        $plan = BackupPlan::where('key', $key)->first() ?? $this->refuse('plan', 'unknown_plan');
        $this->needsAgent();
        if (in_array($plan->status, [BackupPlan::DELETING, BackupPlan::SAVING], true) || $plan->hasUnfinishedJob()) {
            throw ValidationException::withMessages(['plan' => __('zimam.backups.working')]);
        }

        return $plan;
    }

    /** @param array<string, mixed> $arguments */
    public function target(array $arguments): ?BackupPlan
    {
        return BackupPlan::where('key', $arguments['plan'])->first();
    }
}
