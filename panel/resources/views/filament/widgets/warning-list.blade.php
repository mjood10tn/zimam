@props(['stale' => false, 'label' => null])

@php
    use Filament\Support\Icons\Heroicon;
@endphp

{{--
    One row per warning in force, critical first (dashboard brief §6); the
    dashboard and the Monitoring page share it. The first action is the
    screen's one primary button (DESIGN.md, R06-D15). What to do sits behind
    Details, open for a critical warning, and in view on a very wide screen.
    A page's own note and a failing check have no key: theirs is always in view.
--}}
@if ($warnings !== [])
    @php
        $first = array_key_first(array_filter($warnings, fn (array $warning): bool => isset($warning['action'])));
    @endphp

    <ul class="zimam-warnings" aria-label="{{ $label ?? __('zimam.dashboard.warnings_label') }}">
        @foreach ($warnings as $i => $warning)
            @php
                $critical = $warning['severity'] === 'critical';
                $shown = ! isset($warning['key']);
            @endphp

            <li wire:key="warning-{{ $warning['key'] ?? $i }}" @class(['zimam-warning', 'zimam-critical' => $critical])>
                <span class="zimam-mark">
                    <x-filament::icon :icon="$critical ? Heroicon::OutlinedExclamationCircle : Heroicon::OutlinedExclamationTriangle" class="zimam-icon" />
                </span>
                <div class="zimam-warning-words">
                    <h3>{{ $warning['title'] }}</h3>
                    <p class="zimam-warning-meta">
                        <span class="zimam-severity">{{ $warning['word'] ?? __('zimam.dashboard.severity.'.$warning['severity']) }}</span>
                        <span class="zimam-age">@if ($stale)<s>{{ $warning['at'] }}</s>@else{{ $warning['at'] }}@endif</span>
                    </p>
                </div>
                @isset($warning['action'])
                    <div class="zimam-warning-action">
                        <x-filament::button tag="a" :href="$warning['action']['url']" :color="$i === $first ? 'primary' : 'gray'">{{ $warning['action']['label'] }}</x-filament::button>
                    </div>
                @endisset
                @if (filled($warning['detail']))
                    <p @class(['zimam-detail', 'zimam-detail-shown' => $shown])>{{ $warning['detail'] }}</p>
                @endif
                @if (filled($warning['detail']) && ! $shown)
                    {{-- The refresh leaves alone what the reader opened or closed. --}}
                    <details class="zimam-details" wire:ignore.self @if ($critical) open @endif>
                        <summary>
                            {{ __('zimam.dashboard.details') }}<span class="sr-only">: {{ $warning['title'] }}</span>
                            <x-filament::icon :icon="Heroicon::ChevronDown" class="zimam-chevron" />
                        </summary>
                        <p>{{ $warning['detail'] }}</p>
                    </details>
                @endif
            </li>
        @endforeach
    </ul>
@endif
