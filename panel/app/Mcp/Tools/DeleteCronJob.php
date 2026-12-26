<?php

namespace App\Mcp\Tools;

use App\Actions\SaveCronJobs;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\SendsWholeLists;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\SiteCronJob;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** The Schedule tab's Delete. */
final class DeleteCronJob extends ApprovalTool
{
    use SendsWholeLists;

    public function schema(JsonSchema $schema): array
    {
        return [...$this->siteSchema($schema), 'job_id' => $schema->string()->required()->description(__('zimam.ai.tools.delete_cron_job.job_id'))];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'job_id' => ['required', 'string']];
    }

    public function check(array $input): array
    {
        $site = $this->site($input['site']);
        $this->needsIdle($site);
        $this->needsAgent();
        $this->rows = null;
        if ($this->rows($site->cronJobs())->doesntContain('job_id', '===', $input['job_id'])) {
            throw ValidationException::withMessages(['job_id' => __('zimam.ai.unknown_cron_job')]);
        }

        return ['site' => $site->name, 'job_id' => $input['job_id']];
    }

    public function target(array $arguments): ?SiteCronJob
    {
        return $this->site($arguments['site'])->cronJobs()->where('job_id', $arguments['job_id'])->first();
    }

    public function changes(array $arguments): array
    {
        $site = $this->site($arguments['site']);
        $rows = $this->rows($site->cronJobs());
        $row = $rows->firstOrFail('job_id', '===', $arguments['job_id']);
        $field = fn (string $name): Words => new Words("zimam.schedule.fields.{$name}");

        return [
            $this->siteChange($site->name),
            new Change($this->text('changes.job'), $row->job_id, null),
            new Change($field('schedule'), $row->schedule, null),
            new Change($field('command'), $row->command, null),
            new Change($field('enabled'), new Words($row->enabled ? 'zimam.ai.on' : 'zimam.ai.off'), null),
            ...$this->sentAgain($rows->where('job_id', '!==', $row->job_id), 'job_id'),
        ];
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.stops')];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $site = $this->site($arguments['site']);

        return app(SaveCronJobs::class)->run($site, $this->rows($site->cronJobs())->where('job_id', '!==', $arguments['job_id']));
    }
}
