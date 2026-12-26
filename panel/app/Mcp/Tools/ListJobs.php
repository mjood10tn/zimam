<?php

namespace App\Mcp\Tools;

use App\Models\AgentJob;
use App\Models\AiConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The Jobs page's list, newest first. */
final class ListJobs extends ZimamTool
{
    private const LIMIT = 20;

    private const MAX_LIMIT = 50;

    private const STATUSES = [AgentJob::WAITING, AgentJob::QUEUED, AgentJob::RUNNING, ...AgentJob::FINISHED];

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(self::STATUSES)->description(__('zimam.ai.tools.list_jobs.status')),
            'site' => $schema->string()->description(__('zimam.ai.tools.list_jobs.site')),
            'limit' => $schema->integer()->min(1)->max(self::MAX_LIMIT)->default(self::LIMIT)->description(__('zimam.ai.tools.list_jobs.limit')),
        ];
    }

    protected function rules(): array
    {
        return ['status' => ['string', 'in:'.implode(',', self::STATUSES)], 'site' => ['string'], 'limit' => ['integer', 'between:1,'.self::MAX_LIMIT]];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $query = AgentJob::query()->withSubject()->with('aiConnection')->latest('id');
        if (isset($input['status'])) {
            $query->where('status', $input['status']);
        }
        if (isset($input['site'])) {
            $query->ofSite($this->site($input['site']));
        }
        [$jobs, $more] = $this->newest($query, (int) ($input['limit'] ?? self::LIMIT));

        return ['jobs' => $jobs->map(self::summary(...))->all(), 'more' => $more];
    }

    /** @return array<string, mixed> what get_job and list_jobs both say of a job: never its params or result */
    public static function summary(AgentJob $job): array
    {
        return [
            'id' => $job->id,
            'title' => $job->title(),
            'site' => $job->siteName(),
            'status' => $job->status,
            'created_at' => self::time($job->created_at),
            'started_at' => self::time($job->started_at),
            'finished_at' => self::time($job->finished_at),
            'by' => $job->aiConnection?->name,
        ];
    }
}
