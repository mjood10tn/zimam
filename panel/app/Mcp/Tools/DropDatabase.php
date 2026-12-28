<?php

namespace App\Mcp\Tools;

use App\Actions\DropDatabase as Drop;
use App\Actions\SyncMysql;
use App\Mcp\Change;
use App\Models\AgentJob;
use App\Models\BackupPlan;
use App\Models\Database;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** The Databases page's Delete. */
final class DropDatabase extends ApprovalTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['database' => $schema->string()->required()->description(__('zimam.ai.tools.drop_database.database'))];
    }

    protected function rules(): array
    {
        return ['database' => ['required', 'string']];
    }

    public function check(array $input): array
    {
        $this->needsAgent();
        $row = Database::where('name', $input['database'])->first();
        // As the page does on opening, but not while a job works on the rows.
        if (! Database::changing() && ! ($row === null ? app(SyncMysql::class)->run() : app(SyncMysql::class)->runForSite($row->site))) {
            $this->refuse('database', 'databases_unread');
        }
        $row = Database::where('name', $input['database'])->first() ?? $this->refuse('database', 'unknown_database');
        if ($row->status !== Database::ACTIVE) {
            $this->refuse('database', 'database_not_active');
        }
        if ($row->site->hasUnfinishedJob()) {
            throw ValidationException::withMessages(['database' => __('zimam.databases.drop.blocked')]);
        }

        return ['database' => $row->name];
    }

    public function target(array $arguments): ?Database
    {
        return Database::where('name', $arguments['database'])->first();
    }

    public function changes(array $arguments): array
    {
        $row = $this->row($arguments);
        $changes = [
            new Change($this->text('changes.database'), $row->name, null),
            $this->siteChange($row->site->name),
            new Change($this->text('changes.data'), $this->text('changes.data_now'), $this->text('changes.data_after')),
        ];
        $plans = BackupPlan::whereHas('databases', fn ($query) => $query->whereKey($row->id))->orderBy('key')->get();
        // The agent takes it out of each plan, and a plan with nothing left fails at every run.
        [$only, $others] = $plans->partition(fn (BackupPlan $plan): bool => ! $plan->include_panel
            && $plan->sites()->doesntExist()
            && $plan->databases()->whereKeyNot($row->id)->doesntExist());
        foreach (['backups' => $others, 'backups_only' => $only] as $label => $plans) {
            if ($plans->isNotEmpty()) {
                $changes[] = new Change($this->text("changes.{$label}"), $plans->pluck('key')->implode("\n"), $this->text("changes.{$label}_after"));
            }
        }

        return $changes;
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.undone'), $this->text('notes.size', size: (int) $this->row($arguments)->size_bytes), $this->text('notes.app')];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(Drop::class)->run($this->row($arguments));
    }

    /** @param array<string, mixed> $arguments */
    private function row(array $arguments): Database
    {
        return Database::where('name', $arguments['database'])->firstOrFail();
    }
}
