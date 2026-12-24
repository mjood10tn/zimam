@php
    use App\Filament\Pages\PhpVersions;
    use App\Filament\Widgets\Warnings;

    $stale = $status && ! $status->fresh;
@endphp

<x-filament-widgets::widget class="zimam-area-server" wire:poll.10s>
    <x-filament::section :heading="__('zimam.server.heading')">
        <x-slot:after-header>
            @if ($stale)
                {{-- A stale value keeps its time, struck through, in the age column (DESIGN.md). --}}
                <span class="zimam-age"><s>{{ Warnings::time($status->issuedAt) }}</s></span>
            @endif
            <a href="{{ PhpVersions::getUrl() }}" class="zimam-link">{{ __('zimam.server.install_php') }}</a>
        </x-slot:after-header>

        @if ($stale)
            <p class="zimam-quiet">{{ __('zimam.server.as_of', ['time' => Warnings::time($status->issuedAt)]) }}</p>
        @endif

        @if ($rows === [])
            <p class="zimam-quiet">{{ __('zimam.dashboard.lede.no_report') }}</p>
        @else
            <x-fact-grid :rows="$rows" :stale="$stale" />
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
