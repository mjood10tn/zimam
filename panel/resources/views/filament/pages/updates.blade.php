{{-- Updates (R07-D6..D10). --}}
@php
    $installed = $updates['installed'] ?? null;
    $previous = $updates['previous'] ?? null;
@endphp
<x-filament-panels::page>
    <x-filament::section
        :heading="$installed !== null ? __('zimam.upgrades.installed', ['version' => $installed]) : __('zimam.agent.paused')"
        :description="is_string($updates['checked_at'] ?? null)
            ? __('zimam.upgrades.checked', ['time' => \App\Support\DisplayTime::format(\Carbon\CarbonImmutable::parse($updates['checked_at']), 'j M H:i')])
            : __('zimam.upgrades.never_checked')"
    >
        @if ($running !== null)
            <livewire:upgrade-progress :upgrade="$running" :key="'upgrade-progress-'.$running->id" />
        @endif

        @if (($updates['refresh_error'] ?? '') !== '')
            <p class="zimam-word zimam-word-warning">{{ __('zimam.upgrades.refresh_failed', ['error' => $updates['refresh_error']]) }}</p>
        @endif

        @if (($updates['available'] ?? []) === [])
            @if (isset($updates['checked_at']))
                <p class="zimam-quiet">{{ __('zimam.upgrades.up_to_date') }}</p>
            @endif
        @else
            <h3 class="zimam-subhead">{{ __('zimam.upgrades.available') }}</h3>
            <ul class="zimam-list">
                @foreach ($updates['available'] as $release)
                    <li wire:key="release-{{ $release['version'] }}" class="zimam-list-action">
                        <strong>{{ $release['version'] }}</strong>
                        @if (($release['notes_url'] ?? '') !== '')
                            <a href="{{ $release['notes_url'] }}" class="zimam-link" rel="noopener noreferrer" target="_blank">{{ __('zimam.upgrades.notes') }}</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        {{-- {{ $action }} renders a hidden action as a disabled button. --}}
        <div class="zimam-buttons">
            @if ($this->upgradeAction->isVisible())
                {{ $this->upgradeAction }}
            @endif
            {{ $this->refreshAction }}
        </div>

        @if (is_string($previous))
            <h3 class="zimam-subhead">{{ __('zimam.upgrades.rollback.previous') }}</h3>
            @if ($this->rollbackAction->isVisible())
                <p class="zimam-quiet">{{ __('zimam.upgrades.rollback.kept', ['version' => $previous]) }}</p>
                <div class="zimam-buttons">{{ $this->rollbackAction }}</div>
            @else
                <p class="zimam-quiet">{{ __('zimam.upgrades.rollback.across_minor', ['version' => $previous]) }}</p>
            @endif
        @endif

        @if ($updates !== [])
            <h3 class="zimam-subhead">{{ __('zimam.upgrades.channel.heading') }}</h3>
            <p class="zimam-quiet">{{ __('zimam.upgrades.channel.follows.'.$this->channel()) }}</p>
            <div class="zimam-buttons">{{ $this->channelAction }}</div>
        @endif
    </x-filament::section>

    <x-filament::section :heading="__('zimam.upgrades.auto.heading')" :description="__('zimam.upgrades.auto.description')">
        <form wire:submit="saveAutoPatch" class="zimam-settings">
            {{ $this->form }}
            <div>
                <x-filament::button type="submit" color="gray">{{ __('zimam.upgrades.auto.save') }}</x-filament::button>
            </div>
        </form>
    </x-filament::section>

    <x-filament::section :heading="__('zimam.upgrades.history.heading')">
        @if ($history->isEmpty())
            <p class="zimam-quiet">{{ __('zimam.upgrades.history.none') }}</p>
        @else
            <ul class="zimam-list">
                @foreach ($history as $upgrade)
                    <li wire:key="upgrade-{{ $upgrade->id }}">
                        <div class="zimam-list-action">
                            <span>
                                <strong>{{ __('zimam.upgrades.history.row', ['from' => $upgrade->from_version, 'to' => $upgrade->to_version]) }}</strong>
                                · {{ __('zimam.upgrades.history.triggers.'.$upgrade->trigger) }}
                                · <span @class(['zimam-word zimam-word-critical' => $upgrade->status === \App\Models\ZimamUpgrade::FAILED])>{{ __('zimam.upgrades.history.statuses.'.$upgrade->status) }}</span>
                            </span>
                            <span class="zimam-age">{{ \App\Support\DisplayTime::format($upgrade->started_at ?? $upgrade->created_at, 'j M H:i') }}</span>
                        </div>
                        @if ($upgrade->error_message)
                            <p>{{ $upgrade->error_message }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

    <x-filament-actions::modals />
</x-filament-panels::page>
