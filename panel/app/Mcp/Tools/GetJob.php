<?php

namespace App\Mcp\Tools;

use App\Agent\JobLogReader;
use App\Mcp\Access;
use App\Mcp\LogText;
use App\Mcp\Permissions;
use App\Mcp\Row;
use App\Models\AgentJob;
use App\Models\AiConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

/** One job: how it went, its error and the end of its log. A tool's own jobs need no box (D4). */
final class GetJob extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['job' => $schema->integer()->min(1)->required()->description(__('zimam.ai.tools.get_job.job'))];
    }

    protected function rules(): array
    {
        return ['job' => ['required', 'integer', 'min:1']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $job = AgentJob::query()->withSubject()->with('aiConnection')->find((int) $input['job']);
        // Another's job is told as one that doesn't exist.
        if ($job === null || ! self::allows($connection, $job)) {
            throw ValidationException::withMessages(['job' => __('zimam.ai.unknown_job')]);
        }

        return ListJobs::summary($job) + [
            'error' => $job->error_message === null ? null : implode("\n", LogText::tail(explode("\n", $job->error_message))['lines']),
            'log' => self::log($job),
        ];
    }

    /** Whether the tool may read this job: with the Jobs box any, else its own. */
    public static function allows(AiConnection $connection, AgentJob $job): bool
    {
        return $job->ai_connection_id === $connection->id || Permissions::fromArray($connection->permissions)->allows(Row::Jobs, Access::Read);
    }

    /** @return array{note: string, lines: list<string>, cut: bool} the log's end */
    private static function log(AgentJob $job): array
    {
        $lines = [];
        $total = 0;
        $more = false;
        if ($job->agent_job_id !== null) {
            $reader = app(JobLogReader::class);
            $offset = 0;
            // The reader goes forward only, a part at a time: on to the end, keeping what can be shown.
            while (($chunk = $reader->read($job->agent_job_id, $offset))->offset > $offset) {
                $offset = $chunk->offset;
                $total += count($chunk->lines);
                $lines = array_slice([...$lines, ...$chunk->lines], -LogText::MAX_LINES);
            }
            // The reader could not get past what follows.
            $more = $chunk->more;
        }
        $log = LogText::tail($lines);
        $log['cut'] = $log['cut'] || $more || $total > count($lines);

        return $log;
    }
}
