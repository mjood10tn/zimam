<?php

namespace App\Filament\Pages;

use App\Models\AgentJob;
use Filament\Pages\Page;
use Livewire\Attributes\Url;

/**
 * A panel restore's progress (v0.9.0, D7): the job's live log until the
 * panel goes offline for the swap, then "The panel is restarting…" and a
 * reload onto the login page once /up answers. The job's row doesn't
 * survive the swap, so nothing here waits on it after that: the page polls
 * /up, which does.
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
