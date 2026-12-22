<?php

namespace App\Filament\Pages;

use App\Models\AgentJob;
use Filament\Pages\Page;
use Livewire\Attributes\Url;

/**
 * A panel restore's progress (v0.9.0, D7): the job's live log until the
 * panel goes offline for the swap, then "The panel is restarting…" and a
 * reload of this page once /up answers. The job's row doesn't survive a
 * swap that holds, so nothing here waits on it: the reload lands on the
 * login page. When the restore failed, the database from before is back
 * with the session and the row, and the reload shows the failure.
 */
class PanelRestoring extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'panel-restoring';

    protected string $view = 'filament.panel-restarting';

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

    public function agentJob(): ?AgentJob
    {
        return AgentJob::where('command', 'panel.restore')->find($this->job);
    }
}
