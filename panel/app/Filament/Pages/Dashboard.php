<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\ServerSummary;
use App\Filament\Widgets\ServiceStates;
use App\Filament\Widgets\SitesTable;
use App\Filament\Widgets\TimeLine;
use App\Filament\Widgets\Warnings;
use Filament\Pages\Dashboard as BaseDashboard;

/**
 * The bulletin across the top, then the warnings, the sites, the time line,
 * the services and the server's facts. The theme places them: one column on a
 * phone, the time line at the right from 1280px.
 */
class Dashboard extends BaseDashboard
{
    /** The bulletin's headline is the page's heading, so Filament's "Dashboard" heading goes. */
    public function getHeading(): ?string
    {
        return null;
    }

    /** @return array<string> */
    public function getPageClasses(): array
    {
        return ['zimam-overview', 'zimam-dashboard'];
    }

    public function getWidgets(): array
    {
        return [
            Warnings::class,
            SitesTable::class,
            TimeLine::class,
            ServiceStates::make(['folded' => true]),
            ServerSummary::class,
        ];
    }
}
