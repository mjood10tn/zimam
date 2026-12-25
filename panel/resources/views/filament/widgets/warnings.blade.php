@php
    use App\Filament\Pages\Monitoring;
    use App\Filament\Widgets\Warnings;

    $stale = $reading && ! $reading->fresh;
@endphp

{{-- The bulletin opening with the server's load beside it, then the warnings in force (dashboard brief §6). The page's grid places each. --}}
<x-filament-widgets::widget class="zimam-bulletin" wire:poll.10s>
    <x-page-opening :headline="$headline" :lede="$lede">
        <x-slot:issued>
            @if ($status?->fresh)
                {{ __('zimam.dashboard.issued', ['issued' => Warnings::time($status->issuedAt), 'next' => Warnings::time($status->nextAt())]) }}
            @elseif ($status)
                <s>{{ __('zimam.dashboard.issued_at', ['issued' => Warnings::time($status->issuedAt)]) }}</s> · {{ __('zimam.dashboard.waiting') }}
            @else
                {{ __('zimam.dashboard.waiting') }}
            @endif
        </x-slot:issued>

        @if ($meters !== [])
            @foreach ($meters as $meter)
                <x-meter wire:key="meter-{{ $loop->index }}" :label="$meter['label']" :value="$meter['value']" :limit="$meter['limit']" :note="$meter['note']" :stale="$stale" />
            @endforeach
            <div class="zimam-meter-foot">
                <a href="{{ Monitoring::getUrl() }}" class="zimam-link">{{ __('zimam.monitoring.title') }}</a>
                <p class="zimam-meter-scale" aria-hidden="true"><span>0</span><span>50</span><span>100%</span></p>
            </div>
        @endif
    </x-page-opening>

    @if ($warnings !== [])
        <section class="zimam-area-warnings fi-section" aria-labelledby="zimam-warnings-heading">
            <h2 id="zimam-warnings-heading" class="sr-only">{{ __('zimam.dashboard.warnings_label') }}</h2>
            @include('filament.widgets.warning-list', ['warnings' => $warnings, 'stale' => ! $status->fresh])
        </section>
    @endif
</x-filament-widgets::widget>
