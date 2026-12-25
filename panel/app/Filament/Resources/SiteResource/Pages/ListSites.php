<?php

namespace App\Filament\Resources\SiteResource\Pages;

use App\Agent\AgentHealth;
use App\Filament\Resources\SiteResource;
use App\Filament\Widgets\Warnings;
use App\Models\Site;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\View\View;

class ListSites extends ListRecords
{
    protected static string $resource = SiteResource::class;

    /** @return array<string> */
    public function getPageClasses(): array
    {
        return ['zimam-site-list'];
    }

    protected function getHeaderActions(): array
    {
        return [AgentHealth::guard(CreateAction::make()->color('gray'))];
    }

    /** How many sites, and what needs attention on them. An empty list has its one button in the table. */
    public function getHeader(): ?View
    {
        $count = Site::query()->count();

        return view('filament.opening', [
            'headline' => trans_choice('zimam.sites.headline', $count, ['number' => ucfirst(Warnings::word($count))]),
            'lede' => $count === 0 ? null : Warnings::sentence(Warnings::ofSites()),
            'actions' => $count === 0 ? [] : $this->getCachedHeaderActions(),
        ]);
    }
}
