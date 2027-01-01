<?php

namespace App\Filament\Resources\AgentJobResource\Pages;

use App\Agent\AgentClient;
use App\Agent\AgentHealth;
use App\Agent\Commands\JobCancel;
use App\Agent\Exceptions\AgentException;
use App\Agent\JobOutcomes;
use App\Filament\Resources\AgentJobResource;
use App\Filament\Widgets\TimeLine;
use App\Models\AgentJob;
use App\Support\DisplayTime;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\View\View;

/**
 * A job's page: status, times, error and the live log; Cancel while it's
 * queued or running (§7.3), and while it waits after `busy` or for GitHub. A waiting job
 * is only the panel's so far, so cancelling it needs nothing of the agent.
 */
class ViewAgentJob extends ViewRecord
{
    protected static string $resource = AgentJobResource::class;

    public function getTitle(): string
    {
        return $this->getRecord()->title();
    }

    /** The job's name, how it went in a sentence, and Cancel while that can be done. */
    public function getHeader(): ?View
    {
        return view('filament.opening', [
            'back' => [__('zimam.jobs.title'), AgentJobResource::getUrl('index')],
            'headline' => $this->getTitle(),
            'lede' => $this->lede(),
            'actions' => array_filter($this->getCachedHeaderActions(), fn (Action $action): bool => $action->isVisible()),
        ]);
    }

    private function lede(): string
    {
        $job = $this->getRecord();
        if ($job->status === AgentJob::CANCELLED && filled($job->error_message)) {
            return $job->error_message;
        }
        if (($reason = $job->waitingForGithub()) !== null) {
            return $reason;
        }
        $ran = $job->started_at === null || $job->finished_at === null ? null : TimeLine::duration((int) $job->started_at->diffInSeconds($job->finished_at, true));

        return __('zimam.jobs.lede.'.$job->status.($job->isFinished() && $ran === null ? '_unstarted' : ''), [
            'ran' => $ran,
            'time' => DisplayTime::format($job->finished_at ?? $job->started_at, 'j M H:i'),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            AgentHealth::guard(
                Action::make('cancel')
                    ->label(__('zimam.jobs.cancel.label'))
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('zimam.jobs.cancel.heading'))
                    ->modalDescription(__('zimam.jobs.cancel.description'))
                    ->visible(fn (AgentJob $record): bool => $record->agent_job_id !== null
                        && in_array($record->status, [AgentJob::QUEUED, AgentJob::RUNNING], true))
                    ->action(function (AgentJob $record): void {
                        try {
                            app(AgentClient::class)->call(new JobCancel($record->agent_job_id));
                        } catch (AgentException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }
                        // TrackAgentJob records the outcome on its next poll.
                        Notification::make()->title(__('zimam.jobs.cancel.done'))->success()->send();
                    }),
            ),
            Action::make('cancelWaiting')
                ->label(__('zimam.jobs.cancel.label'))
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading(__('zimam.jobs.cancel.heading'))
                ->modalDescription(fn (AgentJob $record): string => __('zimam.jobs.cancel.'.($record->waitingForGithub() === null ? 'waiting_description' : 'github_description')))
                ->visible(fn (AgentJob $record): bool => $record->status === AgentJob::WAITING)
                ->action(function (AgentJob $record): void {
                    if (! app(JobOutcomes::class)->cancelWaiting($record, 'cancelled', __('zimam.jobs.cancel.waiting_reason'))) {
                        // The agent took it meanwhile; Cancel now goes to the agent.
                        Notification::make()->title(__('zimam.jobs.cancel.started'))->warning()->send();

                        return;
                    }
                    Notification::make()->title(__('zimam.jobs.cancel.done'))->success()->send();
                }),
        ];
    }
}
