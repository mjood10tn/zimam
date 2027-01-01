<?php

namespace App\Mcp\Tools;

use App\Actions\ConnectService;
use App\Agent\JobLogReader;
use App\Mcp\Access;
use App\Mcp\LogText;
use App\Mcp\Permissions;
use App\Mcp\Row;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\AiRequest;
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
            'error' => $job->error_message === null || $job->status === AgentJob::WAITING ? null : implode("\n", LogText::tail(explode("\n", $job->error_message))['lines']),
            'log' => self::log($job),
        ] + match (true) {
            self::cutOff($job) => ['note' => ConnectService::afterwards($job)],
            $job->waitingForGithub() !== null => ['note' => $job->waitingForGithub()],
            default => [],
        };
    }

    /**
     * Whether the job was to give a site the new password that its service has
     * by now, and didn't (D7). Besides connect_database and connect_cache only
     * set_env_values writes a .env for an AI tool, always as a request.
     */
    private static function cutOff(AgentJob $job): bool
    {
        return $job->command === 'site.env.write' && $job->ai_connection_id !== null && in_array($job->status, [AgentJob::FAILED, AgentJob::CANCELLED], true)
            && ! AiRequest::where('agent_job_id', $job->id)->where('tool', 'set_env_values')->exists();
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
