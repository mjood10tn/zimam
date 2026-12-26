<?php

namespace App\Mcp\Tools;

use App\Actions\SubmitAgentCommand;
use App\Actions\SyncBackupRuns;
use App\Agent\Commands\BackupRun as BackupRunCommand;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentUnavailable;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\BackupPlan;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;

/**
 * A plan's Run now, at most once an hour (D9): a run deletes what the plan no
 * longer keeps, so runs in a row would push out every older backup.
 */
final class RunBackup extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['plan' => $schema->string()->required()->description(__('zimam.ai.tools.run_backup.plan'))];
    }

    protected function rules(): array
    {
        return ['plan' => ['required', 'string']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $id = BackupPlan::where('key', $input['plan'])->value('id') ?? $this->refuse('plan', 'unknown_plan');

        return $this->alone("backup:{$id}", function () use ($id): array {
            $plan = BackupPlan::findOrFail($id);
            if ($plan->status !== BackupPlan::ACTIVE) {
                $this->refuse('plan', 'plan_not_ready');
            }
            if ($plan->hasUnfinishedJob()) {
                $this->refuse('plan', 'backup_busy');
            }
            try {
                // As the Backups page does on load: a timer's run may not be a row yet.
                app(SyncBackupRuns::class)->run();
            } catch (AgentUnavailable) {
                throw new Halt;
            }
            if ($this->ranWithinTheHour($plan)) {
                $this->refuse('plan', 'backup_recent');
            }
            try {
                return $this->started(app(SubmitAgentCommand::class)->run(new BackupRunCommand($plan->key), $plan, waitWhenBusy: false));
            } catch (AgentBusy) {
                $this->refuse('plan', 'backup_busy');
            }
        });
    }

    private function ranWithinTheHour(BackupPlan $plan): bool
    {
        $since = now()->subHour();

        return $plan->runs()->where('started_at', '>', $since)->whereNot(fn (Builder $run) => $run->leftNothing())->exists()
            // A job that succeeded left a backup, also while its record can't be read.
            || $plan->jobs()->where('command', 'backup.run')->where('status', AgentJob::SUCCEEDED)->where('created_at', '>', $since)->exists();
    }
}
