<?php

namespace App\Livewire;

use App\Agent\AgentHealth;
use App\Agent\Commands\PanelRestore;
use App\Filament\Actions\ConfirmsPassword;
use App\Filament\Pages\PanelRestoring;
use App\Settings\PanelSettings;
use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * After a panel restore or its undo (v0.9.0, D7): what was restored, the
 * changes taken from the server, and Undo restore, which stays until the
 * next restore replaces the record (the agent keeps one database only).
 */
class PanelRestoreBanner extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public function undoAction(): Action
    {
        return AgentHealth::guard(ConfirmsPassword::apply(
            Action::make('undo')
                ->label(__('zimam.backups.panel_restore.banner.undo'))
                ->link()
                ->color('danger')
                ->modalHeading(__('zimam.backups.panel_restore.banner.undo_heading'))
                ->modalDescription((app(PanelSettings::class)->panelRestore()['undo'] ?? false) ? __('zimam.backups.panel_restore.banner.undo_description_undone') : __('zimam.backups.panel_restore.banner.undo_description'))
                ->modalSubmitActionLabel(__('zimam.backups.panel_restore.banner.undo'))
                ->action(function (): void {
                    if (($url = PanelRestoring::submit(PanelRestore::undoLast())) !== null) {
                        $this->redirect($url);
                    }
                }),
        ));
    }

    public function render(): View
    {
        $restore = app(PanelSettings::class)->panelRestore();

        return view('filament.panel-restore-banner', [
            'restore' => $restore,
            'date' => $restore === null ? '' : DisplayTime::format(CarbonImmutable::parse($restore['date']), 'j M Y, H:i'),
        ]);
    }
}
