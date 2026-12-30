{{-- A panel restore's progress and restart (v0.9.0, D7). --}}
@php
    $agentJob = $this->agentJob();
    // The command sits in the sentence as :command, set in code.
    [$before, $after] = explode(':command', __('zimam.backups.panel_restore.address_refused_help'), 2) + [1 => ''];
@endphp
<x-filament-panels::page>
    <x-filament::section>
    <div wire:poll.3s class="zimam-text" role="status">
        @if ($agentJob !== null)
            @if ($agentJob->status === \App\Models\AgentJob::FAILED || $agentJob->status === \App\Models\AgentJob::CANCELLED)
                <p><strong>{{ __('zimam.backups.panel_restore.failed', ['error' => $agentJob->error_message]) }}</strong></p>
                <p><a href="{{ \App\Filament\Pages\Backups::getUrl() }}" class="zimam-link">{{ __('zimam.backups.panel_restore.back') }}</a></p>
            @else
                <p><strong>{{ __('zimam.backups.panel_restore.submitted') }}</strong></p>
            @endif
            @if ($agentJob->agent_job_id !== null)
                <livewire:job-log :agent-job="$agentJob" :key="'panel-restore-log-'.$agentJob->id" />
            @endif
        @endif
        <div wire:ignore hidden data-restarting>
            <p><strong>{{ __('zimam.backups.panel_restore.restarting') }}</strong></p>
            <p>{{ __('zimam.backups.panel_restore.'.(($agentJob?->params['undo'] ?? false) ? 'restarting_help_undo' : 'restarting_help')) }}</p>
        </div>
        <div wire:ignore hidden data-refused>
            <p><strong>{{ __('zimam.backups.panel_restore.address_refused') }}</strong></p>
            <p>{{ $before }}<code>{{ \App\Filament\Pages\Settings::RECOVERY_COMMAND }}</code>{{ $after }}</p>
        </div>
    </div>
    </x-filament::section>

    @script
    <script>
        // The swap takes the panel offline, and the database the job lives in
        // with it. Every Livewire request on this page ends in one of the
        // answers below then (the job log polls on its own, so the
        // interceptor is global): 503 while the panel is down, 403 when the
        // new database's IP allowlist lacks this address, 419, 401 or 404
        // once it has no session or job row. Any of them, or no answer at
        // all, means the restart: wait until this page's own address lets it
        // in, then reload it. Not /up: Laravel answers it with 200 while the
        // panel is still down, and the reload would end on the 503 page.
        // After a restore the old session is gone and the reload lands on
        // login. After a failed one the database from before is back with
        // the session and the job row, and the page shows the failure once
        // the queue has recorded it. Any other error (a 500 before the swap)
        // leaves the restore running.
        // A 403 isn't a reason to reload: the restore can still fail and
        // bring the old list back, so the page says what it met and goes on.
        const restartStatuses = [401, 403, 404, 419, 503]
        let waiting = false
        const waitForPanel = async () => {
            if (waiting) return
            waiting = true
            document.querySelector('[data-restarting]').hidden = false
            for (;;) {
                await new Promise((resolve) => setTimeout(resolve, 3000))
                try {
                    const { status } = await fetch(window.location.href, { cache: 'no-store' })
                    document.querySelector('[data-restarting]').hidden = status === 403
                    document.querySelector('[data-refused]').hidden = status !== 403
                    if (status < 500 && status !== 403) {
                        window.location.reload()
                        return
                    }
                } catch {}
            }
        }
        Livewire.interceptRequest(({ onError, onFailure }) => {
            onError(({ response, preventDefault }) => {
                if (restartStatuses.includes(response.status)) {
                    preventDefault()
                    waitForPanel()
                }
            })
            onFailure(() => waitForPanel())
        })
    </script>
    @endscript
</x-filament-panels::page>
