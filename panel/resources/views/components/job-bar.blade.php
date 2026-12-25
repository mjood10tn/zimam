@props(['elapsed' => null, 'limit' => null, 'words' => false])

{{--
    A job's time against its limit, both in seconds; dashed while it waits.
    words says the same in text, for a place that doesn't already. Spans, so
    that it also fits in a table cell's description, which is a paragraph.
--}}
@if ($words && $elapsed !== null && $limit)
    <span class="zimam-age">{{ __('zimam.dashboard.time_line.elapsed', ['elapsed' => \App\Filament\Widgets\TimeLine::duration($elapsed), 'limit' => \App\Filament\Widgets\TimeLine::duration($limit)]) }}</span>
@endif
<span @class(['zimam-bar', 'zimam-bar-waiting' => $elapsed === null]) aria-hidden="true">
    @if ($elapsed !== null && $limit)
        <b style="width: {{ min(100, intdiv(100 * $elapsed, $limit)) }}%"></b>
    @endif
</span>
