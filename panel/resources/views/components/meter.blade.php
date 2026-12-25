@props(['label', 'value', 'limit' => null, 'note' => null, 'stale' => false])

@php
    // Cut, not rounded, as in the warnings; the limit is compared with the exact value.
    $percent = $value === null ? null : max(0, min(100, (int) floor($value)));
    $over = $value !== null && $limit !== null && $value > $limit;
@endphp

{{-- One reading on a 0 to 100 scale, with a tick at its warning limit. The bar repeats what the text says, so it is hidden from screen readers. --}}
<div {{ $attributes->class(['zimam-meter', 'zimam-over' => $over, 'zimam-stale' => $stale]) }}>
    <span class="zimam-meter-label">{{ $label }}</span>
    <strong class="zimam-meter-value">
        @if ($percent === null)
            {{ $stale ? '—' : __('zimam.monitoring.live.measuring') }}
        @elseif ($stale)
            <s>{{ $percent }}%</s>
        @else
            {{ $percent }}%
        @endif
    </strong>
    <span class="zimam-meter-track" aria-hidden="true">
        @if ($percent !== null)
            <b style="width: {{ $percent }}%"></b>
        @endif
        @if ($limit !== null)
            <i style="inset-inline-start: {{ $limit }}%"></i>
        @endif
    </span>
    @if ($note !== null || $limit !== null)
        <p class="zimam-meter-note">
            <span>{{ $note }}</span>
            @if ($limit !== null)
                <span class="zimam-meter-limit">{{ __($over ? 'zimam.meter.over' : 'zimam.meter.limit', ['limit' => $limit]) }}</span>
            @endif
        </p>
    @endif
</div>
