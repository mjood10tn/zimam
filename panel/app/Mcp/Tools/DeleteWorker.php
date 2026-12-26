<?php

namespace App\Mcp\Tools;

use App\Actions\SaveWorkers;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ShowsWorkers;
use App\Models\AgentJob;
use App\Models\SiteWorker;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use SensitiveParameter;

/** The Workers tab's Delete. */
final class DeleteWorker extends ApprovalTool
{
    use ShowsWorkers;

    public function schema(JsonSchema $schema): array
    {
        return [...$this->siteSchema($schema), 'worker' => $schema->string()->required()->description(__('zimam.ai.tools.delete_worker.worker'))];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'worker' => ['required', 'string']];
    }

    public function check(array $input): array
    {
        $site = $this->site($input['site']);
        $this->needsIdle($site);
        $this->needsAgent();
        $this->rows = null;
        if ($this->rows($site->workers())->doesntContain('worker_id', '===', $input['worker'])) {
            $this->refuse('worker', 'unknown_worker');
        }

        return ['site' => $site->name, 'worker' => $input['worker']];
    }

    public function target(array $arguments): ?SiteWorker
    {
        return $this->site($arguments['site'])->workers()->where('worker_id', $arguments['worker'])->first();
    }

    public function changes(array $arguments): array
    {
        $site = $this->site($arguments['site']);
        $rows = $this->rows($site->workers());
        $row = $rows->firstOrFail('worker_id', '===', $arguments['worker']);

        return [
            $this->siteChange($site->name),
            new Change($this->text('changes.worker'), $row->worker_id, null),
            ...$this->workerChanges($row, null),
            new Change($this->text('changes.processes'), $this->text('changes.processes_now'), $this->text('changes.processes_after')),
            ...$this->sentAgain($rows->where('worker_id', '!==', $row->worker_id), 'worker_id'),
        ];
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.others')];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $site = $this->site($arguments['site']);

        return app(SaveWorkers::class)->run($site, $this->rows($site->workers())->where('worker_id', '!==', $arguments['worker']));
    }
}
