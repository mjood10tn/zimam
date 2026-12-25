@php
    use App\Filament\Widgets\Warnings;
    use Filament\Support\Icons\Heroicon;

    $stale = $reading && ! $reading->fresh;
    $problems = array_filter($services, fn (array $service): bool => ! $service['active']);
    // Problems first, each part in the agent's order.
    $sorted = [...$problems, ...array_filter($services, fn (array $service): bool => $service['active'])];
@endphp

{{-- The monitored services (§7.5), read every 5 seconds, or every 10 with the rest of the Dashboard. --}}
<x-filament-widgets::widget class="zimam-area-services">
    <div @if ($folded) wire:poll.10s @else wire:poll.5s @endif>
        <x-filament::section :heading="__('zimam.monitoring.services.heading')">
            @if ($reading)
                <x-slot:after-header>
                    <span class="zimam-age">@if ($stale)<s>{{ Warnings::time($reading->at) }}</s>@else{{ Warnings::time($reading->at) }}@endif</span>
                </x-slot:after-header>
            @endif

            @if ($services === [])
                <p class="zimam-quiet">{{ __('zimam.monitoring.services.none') }}</p>
            @elseif ($folded)
                <details class="zimam-fold" @if ($problems !== []) open @endif wire:key="services-{{ $problems === [] ? 'well' : 'problem' }}" wire:ignore.self>
                    <summary>
                        @if ($problems === [])
                            {{ __('zimam.monitoring.services.all_running', ['count' => count($services)]) }}
                        @else
                            {{ __('zimam.monitoring.services.some_running', ['running' => count($services) - count($problems), 'total' => count($services)]) }}
                        @endif
                        <x-filament::icon :icon="Heroicon::ChevronDown" class="zimam-chevron" />
                    </summary>
                    @include('filament.widgets.service-rows', ['services' => $sorted, 'stale' => $stale])
                </details>
            @else
                @include('filament.widgets.service-rows', ['services' => $sorted, 'stale' => $stale])
            @endif
        </x-filament::section>
    </div>
</x-filament-widgets::widget>
