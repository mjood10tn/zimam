@php
    use App\Filament\Widgets\Warnings;

    $stale = $reading && ! $reading->fresh;
@endphp

{{-- Live values, read every 5 seconds (§7.3, §7.5), then the warnings they raise. The page's grid places each. --}}
<x-filament-widgets::widget class="zimam-bulletin" wire:poll.5s>
    <x-page-opening class="zimam-opening-wide" :title="__('zimam.monitoring.title')" :headline="$headline">
        <x-slot:issued>
            @if ($reading === null)
                {{ __('zimam.monitoring.live.none') }}
            @elseif ($stale)
                {{ __('zimam.monitoring.live.stale', ['time' => Warnings::time($reading->at)]) }}
            @else
                {{ __('zimam.monitoring.live.as_of', ['time' => Warnings::time($reading->at)]) }}
                {{ $uptime }}
            @endif
        </x-slot:issued>

        @foreach ($meters as $meter)
            <x-meter wire:key="meter-{{ $loop->index }}" :label="$meter['label']" :value="$meter['value']" :limit="$meter['limit']" :note="$meter['note']" :stale="$stale" />
        @endforeach
        @if ($reading)
            {{-- Bytes a second have no top, so no bar. --}}
            <p @class(['zimam-reading', 'zimam-stale' => $stale])>
                <span>{{ __('zimam.monitoring.live.network') }}</span>
                <strong>
                    @if ($network === null)
                        {{ $stale ? '—' : __('zimam.monitoring.live.measuring') }}
                    @elseif ($stale)
                        <s>{{ $network }}</s>
                    @else
                        {{ $network }}
                    @endif
                </strong>
            </p>
        @endif
    </x-page-opening>

    @if ($warnings !== [])
        <section class="zimam-area-warnings fi-section" aria-labelledby="zimam-live-warnings">
            <h2 id="zimam-live-warnings" class="sr-only">{{ __('zimam.dashboard.warnings_label') }}</h2>
            @include('filament.widgets.warning-list', ['warnings' => $warnings, 'stale' => $stale])
        </section>
    @endif
</x-filament-widgets::widget>
