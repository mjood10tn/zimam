@props(['name', 'href' => null, 'age' => null, 'state' => null, 'severity' => null, 'stale' => false, 'pending' => false])

{{--
    One item of a list: its name, its age at the right, then its state in a word
    and the slot's text below. Without an age, the state stands at the right.
    severity is warning or critical, and colours the state's word.
--}}
@php
    $word = ['zimam-word', 'zimam-word-'.$severity => $severity !== null];
@endphp

<li {{ $attributes->class(['zimam-row', 'zimam-stale' => $stale, 'zimam-pending' => $pending]) }}>
    @if ($href)
        <a class="zimam-row-name" href="{{ $href }}">{{ $name }}</a>
    @else
        <span class="zimam-row-name">{{ $name }}</span>
    @endif
    @if ($age !== null)
        <span class="zimam-age">@if ($stale)<s>{{ $age }}</s>@else{{ $age }}@endif</span>
    @elseif ($state !== null)
        <span @class($word)>{{ $state }}</span>
    @endif
    @if (($age !== null && $state !== null) || $slot->isNotEmpty())
        <div class="zimam-row-sub">
            @if ($age !== null && $state !== null)
                <span @class($word)>{{ $state }}</span>
            @endif
            {{ $slot }}
        </div>
    @endif
</li>
