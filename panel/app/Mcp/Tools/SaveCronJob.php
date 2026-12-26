<?php

namespace App\Mcp\Tools;

use App\Actions\SaveCronJobs;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\SendsWholeLists;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\Site;
use App\Models\SiteCronJob;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** The Schedule tab's Add and Edit: a job the site has under that name is replaced whole. */
final class SaveCronJob extends ApprovalTool
{
    use SendsWholeLists;

    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $input): string => __("zimam.ai.tools.save_cron_job.{$input}");

        return $this->siteSchema($schema) + [
            'job_id' => $schema->string()->required()->description($text('job_id')),
            'schedule' => $schema->string()->required()->description($text('schedule')),
            'command' => $schema->string()->required()->description($text('command')),
            'enabled' => $schema->boolean()->default(true)->description($text('enabled')),
        ];
    }

    protected function rules(): array
    {
        return $this->siteRules() + [
            'job_id' => ['required', 'string'],
            'schedule' => ['required', 'string'],
            'command' => ['required', 'string'],
            'enabled' => ['boolean:strict'],
        ];
    }

    public function check(array $input): array
    {
        $site = $this->site($input['site']);
        $this->needsIdle($site);
        $this->needsAgent();
        $this->rows = null;
        $rows = $this->rows($site->cronJobs());
        $editing = $rows->firstWhere('job_id', '===', $input['job_id']);
        if ($editing === null && $rows->count() >= SiteCronJob::MAX_JOBS) {
            throw ValidationException::withMessages(['job_id' => __('zimam.schedule.validation.too_many', ['max' => SiteCronJob::MAX_JOBS])]);
        }
        $data = [
            'job_id' => $input['job_id'],
            'schedule' => trim($input['schedule']),
            'command' => $input['command'],
            'enabled' => $input['enabled'] ?? true,
        ];
        if (($errors = SiteCronJob::errors($data, $site, $editing)) !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['site' => $site->name] + $data;
    }

    public function target(array $arguments): ?Site
    {
        return Site::where('name', $arguments['site'])->first();
    }

    public function changes(array $arguments): array
    {
        $site = $this->site($arguments['site']);
        $id = $arguments['job_id'];
        $rows = $this->rows($site->cronJobs());
        $old = $rows->firstWhere('job_id', '===', $id);
        $field = fn (string $name): Words => new Words("zimam.schedule.fields.{$name}");
        $enabled = fn (bool $on): Words => new Words($on ? 'zimam.ai.on' : 'zimam.ai.off');

        return [
            $this->siteChange($site->name),
            $old === null ? new Change($this->text('changes.job'), null, $id) : Change::fact($this->text('changes.job'), $id),
            ...$this->lastSave($old),
            new Change($field('schedule'), $old?->schedule, $arguments['schedule']),
            new Change($field('command'), $old?->command, $arguments['command']),
            new Change($field('enabled'), $old === null ? null : $enabled($old->enabled), $enabled($arguments['enabled'])),
            ...$this->sentAgain($rows->where('job_id', '!==', $id), 'job_id'),
        ];
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.user'), $this->text('notes.when')];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $site = $this->site($arguments['site']);
        $job = new SiteCronJob(array_intersect_key($arguments, array_flip(['job_id', 'schedule', 'command', 'enabled'])));
        $list = $this->rows($site->cronJobs())->map(fn (SiteCronJob $row): SiteCronJob => $row->job_id === $job->job_id ? $job : $row);
        if (! $list->contains($job)) {
            $list->push($job);
        }

        return app(SaveCronJobs::class)->run($site, $list);
    }
}
