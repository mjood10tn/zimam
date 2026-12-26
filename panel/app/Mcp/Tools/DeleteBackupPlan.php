<?php

namespace App\Mcp\Tools;

use App\Actions\DeleteBackupPlan as Delete;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\FindsBackupPlans;
use App\Mcp\Words;
use App\Models\AgentJob;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use SensitiveParameter;

/** The Backups page's Delete plan. */
final class DeleteBackupPlan extends ApprovalTool
{
    use FindsBackupPlans;

    public function schema(JsonSchema $schema): array
    {
        return ['plan' => $schema->string()->required()->description(__('zimam.ai.tools.delete_backup_plan.plan'))];
    }

    protected function rules(): array
    {
        return ['plan' => ['required', 'string']];
    }

    public function check(array $input): array
    {
        return ['plan' => $this->idlePlan($input['plan'])->key];
    }

    public function changes(array $arguments): array
    {
        $plan = $this->target($arguments) ?? $this->refuse('plan', 'unknown_plan');
        $contents = [
            ...$plan->sites()->orderBy('name')->pluck('name'),
            ...$plan->databases()->orderBy('name')->pluck('name'),
            ...($plan->include_panel ? [__('zimam.backups.plans.panel_database')] : []),
        ];

        return [
            new Change($this->text('changes.plan'), $plan->key, null),
            new Change(new Words('zimam.backups.plans.fields.destination'), $plan->destination->key, null),
            new Change($this->text('changes.contents'), implode("\n", $contents), null),
            new Change($this->text('changes.schedule'), $plan->scheduleLabel(), null),
            new Change($this->text('changes.backups'), $this->text('changes.backups_now'), $this->text('changes.backups_after')),
        ];
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.stops')];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(Delete::class)->run($this->target($arguments) ?? $this->refuse('plan', 'unknown_plan'));
    }
}
