<?php

namespace App\Mcp\Tools;

use App\Agent\ServerStatus;
use App\Mcp\LogText;
use App\Models\AiConnection;
use App\Models\SiteCronJob;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** A site's cron jobs, as last saved, each with its next runs. */
final class ListCronJobs extends ZimamTool
{
    /** As many as the Schedule tab shows ahead. */
    private const RUNS = 3;

    public function schema(JsonSchema $schema): array
    {
        return ['site' => $schema->string()->required()->description(__('zimam.ai.tools.list_cron_jobs.site'))];
    }

    protected function rules(): array
    {
        return ['site' => ['required', 'string']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $site = $this->site($input['site']);
        $zone = ServerStatus::current()?->timezone() ?? 'UTC';

        return [
            'scheduler_enabled' => $site->scheduler_enabled,
            'timezone' => $zone,
            'cron_jobs' => $site->cronJobs()->orderBy('id')->get()->map(fn (SiteCronJob $job): array => [
                ...$job->spec(),
                // A command may call a deploy URL.
                'command' => LogText::mask($job->command),
                'status' => $job->status,
                'next_runs' => $job->enabled ? array_map(self::time(...), $job->nextRuns(self::RUNS, $zone)) : [],
            ])->all(),
        ];
    }
}
