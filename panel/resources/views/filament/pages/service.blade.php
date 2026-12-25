{{-- A server page's first sheet: the facts of what the page is about, then a sentence. The poll redraws the whole page. --}}
<x-filament::section :heading="__('zimam.service.heading')" wire:poll.10s="mountedActions.length || $refresh()">
    @if ($facts !== [])
        <x-fact-grid :rows="$facts" :stale="$stale" />
    @endif
    <p @class(['zimam-note' => $facts !== [], 'zimam-text' => $facts === [] && ! $failed, 'zimam-error' => $failed])>{{ $text }}</p>
</x-filament::section>
