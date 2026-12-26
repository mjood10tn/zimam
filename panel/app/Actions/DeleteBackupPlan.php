<?php

namespace App\Actions;

use App\Agent\Commands\BackupPlanDelete;
use App\Agent\Exceptions\AgentException;
use App\Models\AgentJob;
use App\Models\BackupPlan;
use Filament\Support\Exceptions\Halt;

/** Submits backup.plan.delete, the plan marked deleting until the outcome; a refusal puts it back. */
final class DeleteBackupPlan
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    public function run(BackupPlan $plan): AgentJob
    {
        $before = $plan->only(['status', 'last_error']);
        $plan->update(['status' => BackupPlan::DELETING, 'last_error' => null]);
        try {
            return $this->submit->run(new BackupPlanDelete($plan->key), $plan);
        } catch (AgentException|Halt $e) {
            $plan->update($before);

            throw $e;
        }
    }
}
