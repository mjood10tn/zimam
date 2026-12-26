<?php

namespace App\Mcp\Tools;

use App\Agent\AgentClient;
use App\Agent\Commands\JobCancel;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\JobOutcomes;
use App\Models\AgentJob;
use App\Models\AiConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The job page's Cancel: a waiting job ends in the panel, any other is the agent's to end. */
final class CancelJob extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['job' => $schema->integer()->min(1)->required()->description(__('zimam.ai.tools.cancel_job.job'))];
    }

    protected function rules(): array
    {
        return ['job' => ['required', 'integer', 'min:1']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $job = AgentJob::query()->withSubject()->find((int) $input['job']) ?? $this->refuse('job', 'unknown_job');
        if ($job->status === AgentJob::WAITING) {
            if (! app(JobOutcomes::class)->cancelWaiting($job, 'cancelled', __('zimam.jobs.cancel.waiting_reason'))) {
                // The agent took it meanwhile.
                $this->refuse('job', 'job_started');
            }

            return $this->started($job->refresh());
        }
        if ($job->isFinished() || $job->agent_job_id === null) {
            $this->refuse('job', 'job_ended');
        }
        $this->needsAgent();
        try {
            app(AgentClient::class)->call(new JobCancel($job->agent_job_id));
        } catch (AgentUnavailable) {
            // It may have arrived, only its answer didn't.
            $this->refuse('job', 'cancel_unknown');
        }

        // TrackAgentJob records the outcome on its next poll.
        return $this->started($job) + ['note' => __('zimam.ai.cancel_sent')];
    }
}
