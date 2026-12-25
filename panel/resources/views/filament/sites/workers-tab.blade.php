{{-- A site's Workers tab (v0.4.0): the list, each process's state, and the notes on what workers need. --}}
<div class="zimam-stack">
    @if (! $site->runsPhp())
        <x-filament::section :heading="__('zimam.workers.heading')">
            <p class="zimam-quiet">{{ __('zimam.workers.static') }}</p>
        </x-filament::section>
    @else
        @if ($memoryWarning)
            <section class="fi-section" aria-labelledby="zimam-worker-warnings">
                <h2 id="zimam-worker-warnings" class="sr-only">{{ __('zimam.dashboard.warnings_label') }}</h2>
                @include('filament.widgets.warning-list', ['warnings' => [[
                    'severity' => 'warning',
                    'title' => __('zimam.workers.memory_over_title'),
                    'detail' => $memoryWarning,
                    'at' => '',
                ]]])
            </section>
        @endif

        <x-filament::section :heading="__('zimam.workers.heading')" :description="__('zimam.workers.lede')">
            <x-slot name="afterHeader">
                <div class="flex flex-wrap gap-2">
                    {{ $this->restartAllAction }}
                    {{ $this->addAction }}
                </div>
            </x-slot>

            @if ($statusError)
                <p class="zimam-quiet">{{ __('zimam.workers.status_unread', ['reason' => $statusError]) }}</p>
            @endif

            {{ $this->table }}
        </x-filament::section>

        <x-filament::section :heading="__('zimam.workers.help.heading')" collapsible>
            <ul class="zimam-text">
                <li>{{ __('zimam.workers.help.restarts') }}</li>
                <li>{{ __('zimam.workers.help.timeout') }}</li>
                <li>{{ __('zimam.workers.help.config_cache') }}</li>
                <li>{{ __('zimam.workers.help.horizon', ['prefix' => $horizonPrefix]) }}</li>
                <li>{{ __('zimam.workers.help.reverb') }}</li>
            </ul>
        </x-filament::section>
    @endif

    <x-filament-actions::modals />
</div>
