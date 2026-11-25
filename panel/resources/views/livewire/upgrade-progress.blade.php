<div x-data="{ restarting: false }" @if ($upgrade->status === \App\Models\ZimamUpgrade::RUNNING) wire:poll.3s @endif class="grid gap-3" role="status">
    <p class="font-semibold">
        {{ __('zimam.upgrades.progress.'.$upgrade->status, ['version' => $upgrade->to_version]) }}
    </p>
    <p x-cloak x-show="restarting" class="text-sm">{{ __('zimam.upgrades.progress.restarting') }}</p>
    @if ($upgrade->agentJob?->agent_job_id !== null)
        <livewire:job-log :agent-job="$upgrade->agentJob" :key="'upgrade-log-'.$upgrade->agentJob->id" />
    @endif

    @script
    <script>
        // The upgrade restarts the panel (R07-D7): instead of Livewire's error
        // modal, wait for /up to answer, then reload onto the new release.
        let waiting = false
        const waitForPanel = async () => {
            if (waiting) return
            waiting = true
            Alpine.$data($wire.$el).restarting = true
            for (;;) {
                await new Promise((resolve) => setTimeout(resolve, 3000))
                try {
                    if ((await fetch('/up', { cache: 'no-store' })).ok) {
                        window.location.reload()
                        return
                    }
                } catch {}
            }
        }
        $wire.interceptRequest(({ onError, onFailure }) => {
            onError(({ response, preventDefault }) => {
                if (response.status >= 500) {
                    preventDefault()
                    waitForPanel()
                }
            })
            onFailure(() => waitForPanel())
        })
    </script>
    @endscript
</div>
