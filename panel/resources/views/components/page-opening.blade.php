@props(['headline', 'lede' => null, 'title' => null, 'back' => null])

@php
    use App\Agent\AgentHealth;
@endphp

{{--
    The navy panel an overview page opens with: the headline, one sentence and
    the issued line, with the page's readings beside them in the slot. The
    headline is the page's h1, unless the page passes its own name as title.
    back is the label and the address of the page above this one.
    While the agent doesn't answer, its banner stands right below.
--}}
<header {{ $attributes->class(['zimam-opening']) }}>
    <div class="zimam-opening-words">
        @if ($back)
            <a class="zimam-link" href="{{ $back[1] }}">{{ $back[0] }}</a>
        @endif
        @if ($title)
            <h1 class="zimam-opening-title">{{ $title }}</h1>
        @endif
        {{-- Only the headline and the sentence are live: the issued line changes on every poll. --}}
        <div aria-live="polite">
            @if ($title)
                <p class="zimam-headline">{{ $headline }}</p>
            @else
                <h1 class="zimam-headline">{{ $headline }}</h1>
            @endif
            @if ($lede)
                <p class="zimam-lede">{{ $lede }}</p>
            @endif
        </div>
        @isset($issued)
            <p class="zimam-issued">{{ $issued }}</p>
        @endisset
    </div>
    @if ($slot->isNotEmpty())
        <div class="zimam-opening-side">{{ $slot }}</div>
    @endif
</header>
@unless (app(AgentHealth::class)->isReachable())
    @include('filament.agent-banner', ['since' => app(AgentHealth::class)->lastAnswer()])
@endunless
