<?php

namespace App\Actions;

use App\Agent\AgentCommand;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\Exceptions\NoAnswer;
use App\Github\GithubError;
use App\Github\RepositoryAccess;
use App\Jobs\SubmitAgentJob;
use App\Jobs\TrackAgentJob;
use App\Mcp\CurrentConnection;
use App\Models\AgentJob;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

/**
 * Submits a job command synchronously first, so validation errors reach the
 * form (D8). AgentValidationFailed and the other refusals are rethrown.
 */
final class SubmitAgentCommand
{
    public function __construct(private readonly SendAgentCommand $send) {}

    /**
     * With $waitWhenBusy false a busy answer is rethrown instead of queued
     * for a retry: the queue would hold the command, and a one-time password
     * must not wait in a queue table, even encrypted. With $queue true nothing
     * is sent here, for a caller that can't wait for GitHub: the queue sends it.
     *
     * @throws NoAnswer when the agent can't be reached, after telling the user if there is one
     */
    public function run(AgentCommand $command, ?Model $related = null, bool $waitWhenBusy = true, bool $queue = false): AgentJob
    {
        if ($queue) {
            $job = $this->record($command, $related, AgentJob::WAITING);
            SubmitAgentJob::dispatch($job, $command);

            return $job;
        }
        try {
            $accepted = $this->send->run($command);
        } catch (AgentBusy $busy) {
            if (! $waitWhenBusy) {
                throw $busy;
            }
            $job = $this->record($command, $related, AgentJob::WAITING);
            SubmitAgentJob::dispatch($job, $command)->delay(SubmitAgentJob::BACKOFF[0]);

            return $job;
        } catch (GithubError $e) {
            $job = $this->record($command, $related, AgentJob::WAITING);
            $job->waitFor(RepositoryAccess::waiting($e));
            $retry = new SubmitAgentJob($job, $command);
            dispatch($retry->delay($retry->wait(0, $e->retryAt)));

            return $job;
        } catch (AgentUnavailable $e) {
            $this->recordLost($command, $related, $e);
            // A hook request has no session, so no one to tell: its
            // controller answers the caller itself. For an AI tool's work the
            // request's page tells, and it can't say that nothing was changed.
            if (request()->hasSession() && app(CurrentConnection::class)->id() === null) {
                Notification::make()
                    ->title(__('zimam.agent.unavailable.title'))
                    ->body(__('zimam.agent.unavailable.body'))
                    ->danger()
                    ->send();
            }

            throw new NoAnswer;
        } catch (AgentException $e) {
            $this->recordLost($command, $related, $e);

            throw $e;
        }

        $job = $this->record($command, $related, AgentJob::QUEUED, $accepted->id);
        TrackAgentJob::dispatch($job);

        return $job;
    }

    /**
     * Keeps what an AI tool sent when nobody knows what became of it, for the
     * two commands that bring code to a site: the owner reads there which code
     * may be on the server or have run (v1.1.0, D7).
     */
    private function recordLost(AgentCommand $command, ?Model $related, AgentException $e): void
    {
        if ($e->outcomeUnknown() && app(CurrentConnection::class)->id() !== null && in_array($command->name(), ['site.repo', 'site.deploy'], true)) {
            $this->record($command, $related, AgentJob::FAILED)->markFailed(AgentJob::LOST, __('zimam.jobs.lost'));
        }
    }

    private function record(AgentCommand $command, ?Model $related, string $status, ?string $agentJobId = null): AgentJob
    {
        $job = new AgentJob([
            'agent_job_id' => $agentJobId,
            'command' => $command->name(),
            'status' => $status,
            'created_by' => auth()->id(),
            'ai_connection_id' => app(CurrentConnection::class)->id(),
            'runtime_max_seconds' => $command->runtimeMaxSeconds(),
            'queued_at' => $agentJobId === null ? null : now(),
            'params' => $command->redactedParams(),
        ]);
        $job->related()->associate($related);
        $job->save();

        return $job;
    }
}
