<?php

namespace App\Mcp\Tools;

use App\Actions\SaveWorkers;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ShowsWorkers;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\Site;
use App\Models\SiteWorker;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** The Workers tab's Add and Edit: a worker the site has under that name is replaced whole. */
final class SaveWorker extends ApprovalTool
{
    use ShowsWorkers;

    private const QUEUE_FIELDS = ['connection', 'queues', 'tries', 'timeout', 'sleep', 'max_time', 'backoff'];

    private const NUMBERS = ['processes', 'memory_mb', 'tries', 'timeout', 'sleep', 'max_time', 'backoff'];

    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $input): string => __("zimam.ai.tools.save_worker.{$input}");
        $schemas = $this->siteSchema($schema) + [
            'worker_id' => $schema->string()->required()->description($text('worker_id')),
            'kind' => $schema->string()->enum(SiteWorker::KINDS)->description($text('kind')),
        ];
        foreach (self::NUMBERS as $field) {
            $schemas[$field] = $schema->integer()->description($text($field));
        }
        foreach (['connection', 'queues', 'command'] as $field) {
            $schemas[$field] = $schema->string()->description($text($field));
        }

        return $schemas;
    }

    protected function rules(): array
    {
        // The ranges and shapes are SiteWorker::errors()'s to check.
        return $this->siteRules() + [
            'worker_id' => ['required', 'string'],
            'kind' => ['string'],
            ...array_fill_keys(self::NUMBERS, ['integer']),
            'connection' => ['string'],
            'queues' => ['string'],
            'command' => ['string'],
        ];
    }

    public function check(array $input): array
    {
        $site = $this->site($input['site']);
        if (! $site->runsPhp()) {
            $this->refuse('site', 'no_php');
        }
        $this->needsIdle($site);
        $this->needsAgent();
        $this->rows = null;
        $rows = $this->rows($site->workers());
        $editing = $rows->firstWhere('worker_id', '===', $input['worker_id']);
        if ($editing === null && $rows->count() >= SiteWorker::MAX_WORKERS) {
            throw ValidationException::withMessages(['worker_id' => __('zimam.workers.validation.too_many', ['max' => SiteWorker::MAX_WORKERS])]);
        }
        unset($input['site']);
        $data = $input + ['kind' => SiteWorker::LARAVEL_QUEUE, 'processes' => 1, 'memory_mb' => SiteWorker::DEFAULT_MEMORY_MB];
        if (($errors = SiteWorker::errors($data, $site, $editing)) !== []) {
            throw ValidationException::withMessages($errors);
        }
        // The form hides the other kind's fields; given here, they would be dropped unsaid.
        $custom = $data['kind'] === SiteWorker::CUSTOM;
        foreach ($custom ? self::QUEUE_FIELDS : ['command'] as $field) {
            if (isset($data[$field])) {
                $this->refuse($field, $custom ? 'workers.not_for_custom' : 'workers.not_for_queue');
            }
        }
        foreach (self::NUMBERS as $field) {
            if (isset($data[$field])) {
                $data[$field] = (int) $data[$field];
            }
        }
        if (isset($data['queues'])) {
            $data['queues'] = implode(', ', SiteWorker::queueList($data['queues']));
            if ($data['queues'] === '') {
                unset($data['queues']);
            }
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
        $id = $arguments['worker_id'];
        $rows = $this->rows($site->workers());
        $old = $rows->firstWhere('worker_id', '===', $id);
        $processes = new Words('zimam.ai.workers.processes');

        return [
            $this->siteChange($site->name),
            $old === null ? new Change($this->text('changes.worker'), null, $id) : Change::fact($this->text('changes.worker'), $id),
            ...$this->lastSave($old),
            ...$this->workerChanges($old, self::worker($arguments)),
            new Change($processes, $old === null ? null : new Words('zimam.ai.workers.processes_now'), new Words('zimam.ai.workers.processes_after')),
            ...$this->sentAgain($rows->where('worker_id', '!==', $id), 'worker_id'),
        ];
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.user'), $this->text('notes.memory')];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $site = $this->site($arguments['site']);
        $worker = self::worker($arguments);
        $list = $this->rows($site->workers())->map(fn (SiteWorker $row): SiteWorker => $row->worker_id === $worker->worker_id ? $worker : $row);
        if (! $list->contains($worker)) {
            $list->push($worker);
        }

        return app(SaveWorkers::class)->run($site, $list);
    }

    /** @param array<string, mixed> $arguments */
    private static function worker(array $arguments): SiteWorker
    {
        $fields = array_fill_keys([...self::QUEUE_FIELDS, 'command'], null);
        $arguments = array_intersect_key($arguments, $fields + array_flip(['worker_id', 'kind', 'processes', 'memory_mb'])) + $fields;
        $arguments['queues'] = $arguments['queues'] === null ? null : SiteWorker::queueList($arguments['queues']);

        return new SiteWorker($arguments);
    }
}
