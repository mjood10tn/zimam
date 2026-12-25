<div @unless ($finished) wire:poll.2s="poll" @endunless class="zimam-job-log">
    @unless ($finished)
        <div><x-job-bar :elapsed="$agentJob->elapsed()" :limit="$agentJob->runtime_max_seconds" words /></div>
    @endunless
    @if ($lines === [])
        <p class="zimam-quiet">{{ __('zimam.jobs.log.empty') }}</p>
    @else
        <div class="zimam-log" role="log" aria-live="polite" aria-label="{{ __('zimam.logs.source') }}" tabindex="0"><pre>@foreach ($lines as $line){{ $line }}
@endforeach</pre></div>
    @endif
    @unless ($finished)
        <p class="zimam-note">{{ __('zimam.jobs.log.live') }}</p>
    @endunless
</div>
