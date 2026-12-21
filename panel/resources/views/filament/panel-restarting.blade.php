{{-- A panel restore's progress and restart (v0.9.0, D7). --}}
@php($agentJob = $this->agentJob())
<x-filament-panels::page>
    <div wire:poll.3s class="grid gap-3" role="status">
        @if ($agentJob !== null)
            @if ($agentJob->status === \App\Models\AgentJob::FAILED || $agentJob->status === \App\Models\AgentJob::CANCELLED)
                <p class="font-semibold">{{ __('zimam.backups.panel_restore.failed', ['error' => $agentJob->error_message]) }}</p>
                <a href="{{ \App\Filament\Pages\Backups::getUrl() }}" class="text-sm underline">{{ __('zimam.backups.panel_restore.back') }}</a>
            @else
                <p class="font-semibold">{{ __('zimam.backups.panel_restore.submitted') }}</p>
            @endif
            @if ($agentJob->agent_job_id !== null)
                <livewire:job-log :agent-job="$agentJob" :key="'panel-restore-log-'.$agentJob->id" />
            @endif
        @endif
        <div wire:ignore hidden data-restarting>
            <p class="font-semibold">{{ __('zimam.backups.panel_restore.restarting') }}</p>
            <p class="text-sm">{{ __('zimam.backups.panel_restore.restarting_help') }}</p>
        </div>
    </div>

    @script
    <script>
        // The swap takes the panel offline and the database the job lives in
        // with it, so any failed request means the restart: wait for /up,
        // then reload; the old session is gone and the reload lands on login.
        let waiting = false
        const waitForPanel = async () => {
            if (waiting) return
            waiting = true
            $wire.$el.querySelector('[data-restarting]').hidden = false
            for (;;) {
                await new Promise((resolve) => setTimeout(resolve, 3000))
                try {
                    if ((await fetch('/up', { cache: 'no-store' })).ok) {
                        window.location.href = '/admin'
                        return
                    }
                } catch {}
            }
        }
        $wire.interceptRequest(({ onError, onFailure }) => {
            onError(({ preventDefault }) => {
                preventDefault()
                waitForPanel()
            })
            onFailure(() => waitForPanel())
        })
    </script>
    @endscript
</x-filament-panels::page>
