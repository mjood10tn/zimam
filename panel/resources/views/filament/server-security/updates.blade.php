{{-- Server security → Updates (R06-D12..D16). --}}
@php
    $status = $this->status();
    $updates = $status['updates'] ?? [];
    $installing = \App\Models\OsUpdateRun::installing();
    $scheduled = $this->scheduledReboot();
@endphp
<x-filament::section
    id="updates"
    :heading="__('zimam.server_security.updates.heading')"
    :description="is_int($updates['total'] ?? null)
        ? trans_choice('zimam.server_security.updates.counts', $updates['total'], ['count' => $updates['total'], 'security' => $updates['security']])
        : __('zimam.server_security.updates.counts_unknown')"
>
    <div @if ($installing !== null) wire:poll.5s="mountedActions.length || $refresh()" @endif>
        @if (is_string($updates['checked_at'] ?? null))
            <p class="zimam-quiet">{{ __('zimam.server_security.updates.checked', ['time' => \App\Support\DisplayTime::format(\Carbon\CarbonImmutable::parse($updates['checked_at']), 'j M H:i')]) }}</p>
        @endif

        <div class="zimam-buttons">{{ $this->installAction }}</div>

        @if ($installing !== null)
            <div class="zimam-spaced">
                <livewire:job-log :agent-job="$installing" :key="'os-update-log-'.$installing->id" />
            </div>
        @endif

        <h3 class="zimam-subhead">{{ __('zimam.server_security.updates.runs.heading') }}</h3>
        @if ($runs->isEmpty())
            <p class="zimam-quiet">{{ __('zimam.server_security.updates.runs.none') }}</p>
        @else
            <ul class="zimam-list">
                @foreach ($runs as $run)
                    @php($scope = __('zimam.server_security.updates.install.scopes.'.$run->scope))
                    <li wire:key="os-update-run-{{ $run->id }}">
                        <div class="zimam-list-action">
                            @if ($run->status === \App\Models\OsUpdateRun::FAILED)
                                <strong class="zimam-word zimam-word-critical">{{ __('zimam.server_security.updates.runs.failed', ['scope' => $scope]) }}</strong>
                            @elseif ($run->status === \App\Models\OsUpdateRun::RUNNING)
                                <strong>{{ __('zimam.server_security.updates.install.running') }}</strong>
                            @else
                                <strong>{{ trans_choice('zimam.server_security.updates.runs.summary', count($run->upgraded ?? []), ['scope' => $scope]) }}</strong>
                            @endif
                            <span class="zimam-age">{{ \App\Support\DisplayTime::format($run->started_at, 'j M H:i') }}</span>
                        </div>
                        @if ($run->upgraded)
                            <p>
                                {{ implode(', ', array_map(fn (array $p): string => $p['from'] === ''
                                    ? __('zimam.server_security.updates.runs.new', ['package' => $p['package'], 'to' => $p['to']])
                                    : __('zimam.server_security.updates.runs.upgraded', $p), $run->upgraded)) }}
                            </p>
                        @endif
                        @if ($run->restarted)
                            <p>{{ __('zimam.server_security.updates.runs.restarted', ['units' => implode(', ', $run->restarted)]) }}</p>
                        @endif
                        @if ($run->reboot_required)
                            <p>{{ __('zimam.server_security.updates.runs.reboot') }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        <h3 class="zimam-subhead">{{ __('zimam.server_security.updates.auto.heading') }}</h3>
        <form wire:submit.prevent class="zimam-settings">
            @if (! isset($status['auto_updates']))
                <p class="zimam-quiet">{{ __('zimam.server_security.updates.auto.unknown') }}</p>
            @endif
            {{ $this->form }}
            <div>{{ $this->saveAutoAction }}</div>
        </form>

        <h3 class="zimam-subhead">{{ __('zimam.server_security.updates.reboot.heading') }}</h3>
        <p class="zimam-quiet">
            @if ($scheduled !== null)
                {{ __('zimam.server_security.updates.reboot.scheduled', ['time' => \App\Support\DisplayTime::format($scheduled, 'j M H:i')]) }}
            @elseif ($status['reboot_required'] ?? false)
                <span class="zimam-word zimam-word-warning">{{ __('zimam.server_security.updates.reboot.required') }}</span>
            @else
                {{ __('zimam.server_security.updates.reboot.not_required') }}
            @endif
        </p>
        <div class="zimam-buttons">
            {{ $this->scheduleRebootAction }}
            {{-- {{ $action }} renders a hidden action as a disabled button. --}}
            @if ($this->cancelRebootAction->isVisible())
                {{ $this->cancelRebootAction }}
            @endif
            {{ $this->rebootNowAction }}
        </div>
    </div>

    <x-filament-actions::modals />
</x-filament::section>
