<?php

namespace App\Filament\Widgets;

use App\Agent\MetricsReading;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Lang;
use Livewire\Attributes\Locked;

/**
 * The monitored services' states (§7.5), read every 5 seconds from the
 * same system.metrics answer as LiveMetrics. On the Dashboard they fold
 * into one line, which opens by itself when a service isn't running.
 */
class ServiceStates extends Widget
{
    protected static bool $isDiscovered = false;

    protected static ?bool $isLazyLoaded = false;

    protected string $view = 'filament.widgets.service-states';

    #[Locked]
    public bool $folded = false;

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $reading = MetricsReading::current();

        return [
            'reading' => $reading,
            'services' => array_map(fn (array $service): array => [
                'unit' => $service['unit'],
                'active' => $service['active_state'] === 'active',
                'failed' => $service['active_state'] === 'failed',
                'state' => Lang::has("zimam.monitoring.services.states.{$service['active_state']}")
                    ? __("zimam.monitoring.services.states.{$service['active_state']}")
                    : $service['active_state'],
                'file_state' => $service['unit_file_state'],
            ], $reading?->data['services'] ?? []),
        ];
    }
}
