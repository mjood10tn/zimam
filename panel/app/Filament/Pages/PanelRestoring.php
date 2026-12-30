<?php

namespace App\Filament\Pages;

use App\Actions\SubmitAgentCommand;
use App\Agent\Commands\PanelRestore;
use App\Agent\Exceptions\AgentException;
use App\Filament\Pages\Backups\DestinationsTable;
use App\Models\AgentJob;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Exceptions\Halt;
use Livewire\Attributes\Url;

/**
 * A panel restore's progress (v0.9.0, D7): the job's live log until the
 * panel goes offline for the swap, then "The panel is restarting…" and a
 * reload of this page once it answers again. The job's row doesn't survive a
 * swap that holds, so nothing here waits on it: the reload lands on the
 * login page. When the restore failed, the database from before is back
 * with the session and the row, and the reload shows the failure.
 */
class PanelRestoring extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'panel-restoring';

    protected string $view = 'filament.panel-restoring';

    #[Url]
    public int $job = 0;

    public function getTitle(): string
    {
        return __('zimam.backups.panel_restore.label');
    }

    public function mount(): void
    {
        if ($this->agentJob() === null) {
            $this->redirect(Backups::getUrl());
        }
    }

    /**
     * Submits a panel restore (or its undo) without waiting for a busy agent.
     * Returns this page's URL for the new job, or null after saying why not.
     */
    public static function submit(PanelRestore $command): ?string
    {
        try {
            $job = app(SubmitAgentCommand::class)->run($command, waitWhenBusy: false);
        } catch (Halt) {
            return null;
        } catch (AgentException $e) {
            Notification::make()->title(__('zimam.backups.panel_restore.refused', ['reason' => DestinationsTable::reason($e)]))->danger()->send();

            return null;
        }

        return self::getUrl(['job' => $job->id]);
    }

    public function agentJob(): ?AgentJob
    {
        return AgentJob::where('command', PanelRestore::NAME)->find($this->job);
    }
}
