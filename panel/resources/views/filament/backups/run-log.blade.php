{{-- The end of a backup run's log (R05-D9), or why there is none. --}}
@if ($log === null)
    <p class="zimam-quiet">{{ __('zimam.backups.runs.no_log') }}</p>
@else
    <div class="zimam-log" role="region" aria-label="{{ __('zimam.logs.source') }}" tabindex="0"><pre>{{ $log }}</pre></div>
@endif
