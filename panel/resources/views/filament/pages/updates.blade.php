{{-- Updates (R07-D6..D10). --}}
@php($installed = $updates['installed'] ?? null)
<x-filament-panels::page>
    <x-filament::section
        :heading="$installed !== null ? __('zimam.upgrades.installed', ['version' => $installed]) : __('zimam.agent.paused')"
        :description="is_string($updates['checked_at'] ?? null)
            ? __('zimam.upgrades.checked', ['time' => \App\Support\DisplayTime::format(\Carbon\CarbonImmutable::parse($updates['checked_at']), 'j M H:i')])
            : __('zimam.upgrades.never_checked')"
    >
        <div class="grid gap-4">
            @if (($updates['refresh_error'] ?? '') !== '')
                <p class="text-sm">{{ __('zimam.upgrades.refresh_failed', ['error' => $updates['refresh_error']]) }}</p>
            @endif

            @if (($updates['available'] ?? []) === [])
                <p class="text-sm">{{ __('zimam.upgrades.up_to_date') }}</p>
            @else
                <div>
                    <h3 class="text-sm font-semibold">{{ __('zimam.upgrades.available') }}</h3>
                    <ul class="mt-1 text-sm tabular-nums">
                        @foreach ($updates['available'] as $release)
                            <li wire:key="release-{{ $release['version'] }}" class="flex flex-wrap justify-between gap-2 border-b border-gray-200 py-2 last:border-b-0 dark:border-white/10">
                                <span class="font-semibold">{{ $release['version'] }}</span>
                                @if (($release['notes_url'] ?? '') !== '')
                                    <a href="{{ $release['notes_url'] }}" class="underline" rel="noopener noreferrer" target="_blank">{{ __('zimam.upgrades.notes') }}</a>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if (is_string($updates['previous'] ?? null) && ! ($updates['rollback_offered'] ?? false))
                <p class="text-sm">{{ __('zimam.upgrades.rollback.across_minor', ['version' => $updates['previous']]) }}</p>
            @endif

            @if ($updates !== [])
                <p class="text-sm">{{ __('zimam.upgrades.channel.follows.'.$this->channel()) }}</p>
            @endif

            {{-- {{ $action }} renders a hidden action as a disabled button. --}}
            <div class="flex flex-wrap gap-3">
                @if ($this->upgradeAction->isVisible())
                    {{ $this->upgradeAction }}
                @endif
                @if ($this->rollbackAction->isVisible())
                    {{ $this->rollbackAction }}
                @endif
                {{ $this->refreshAction }}
                {{ $this->channelAction }}
            </div>

            @if ($running !== null)
                <livewire:upgrade-progress :upgrade="$running" :key="'upgrade-progress-'.$running->id" />
            @endif
        </div>
    </x-filament::section>

    <x-filament::section :heading="__('zimam.upgrades.auto.heading')" :description="__('zimam.upgrades.auto.description')">
        <form wire:submit="saveAutoPatch" class="grid gap-4">
            {{ $this->form }}
            <div>
                <x-filament::button type="submit" color="gray">{{ __('zimam.upgrades.auto.save') }}</x-filament::button>
            </div>
        </form>
    </x-filament::section>

    <x-filament::section :heading="__('zimam.upgrades.history.heading')">
        @if ($history->isEmpty())
            <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('zimam.upgrades.history.none') }}</p>
        @else
            <ul class="text-sm tabular-nums">
                @foreach ($history as $upgrade)
                    <li wire:key="upgrade-{{ $upgrade->id }}" class="border-b border-gray-200 py-2 last:border-b-0 dark:border-white/10">
                        <div class="flex flex-wrap justify-between gap-2">
                            <span>
                                <span class="font-semibold">{{ __('zimam.upgrades.history.row', ['from' => $upgrade->from_version, 'to' => $upgrade->to_version]) }}</span>
                                · {{ __('zimam.upgrades.history.triggers.'.$upgrade->trigger) }}
                                · {{ __('zimam.upgrades.history.statuses.'.$upgrade->status) }}
                            </span>
                            <span>{{ \App\Support\DisplayTime::format($upgrade->started_at ?? $upgrade->created_at, 'j M H:i') }}</span>
                        </div>
                        @if ($upgrade->error_message)
                            <p class="mt-1">{{ $upgrade->error_message }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

    <x-filament-actions::modals />
</x-filament-panels::page>
