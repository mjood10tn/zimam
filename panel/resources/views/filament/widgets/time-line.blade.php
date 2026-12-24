@php
    use App\Filament\Resources\AgentJobResource;
    use App\Filament\Widgets\TimeLine;
    use App\Models\AgentJob;
    use App\Models\Certificate;
@endphp

{{-- Finished, then the Now row with what runs or waits, then what comes next, in one age column. --}}
<x-filament-widgets::widget class="zimam-area-log" wire:poll.10s>
    <x-filament::section :heading="__('zimam.dashboard.time_line.heading')">
        <x-slot:after-header>
            <a href="{{ AgentJobResource::getUrl('index') }}" class="zimam-link">{{ __('zimam.dashboard.time_line.all') }}</a>
        </x-slot:after-header>

        @if ($finished->isEmpty())
            <p class="zimam-quiet">{{ __('zimam.dashboard.time_line.none_finished') }}</p>
        @else
            <ul aria-label="{{ __('zimam.dashboard.time_line.finished') }}">
                @foreach ($finished as $event)
                    <x-status-row
                        wire:key="{{ $event['key'] }}"
                        :name="$event['name']"
                        :href="$event['url']"
                        :age="TimeLine::when($event['at'])"
                        :state="__('zimam.jobs.status.'.$event['status'])"
                        :severity="$event['status'] === AgentJob::FAILED ? 'critical' : null"
                    />
                @endforeach
            </ul>
        @endif

        <p class="zimam-now">
            <strong>{{ __('zimam.dashboard.time_line.now') }}</strong>
            @if ($reachable)
                <span class="zimam-age">{{ TimeLine::when($now) }}</span>
            @elseif ($now)
                <span class="zimam-age"><s>{{ TimeLine::when($now) }}</s></span>
            @endif
        </p>

        @if (! $reachable)
            <p class="zimam-quiet">{{ __('zimam.dashboard.time_line.agent_down') }}</p>
        @elseif ($unfinished->isEmpty())
            <p class="zimam-quiet">{{ __('zimam.dashboard.time_line.idle') }}</p>
        @endif

        @if ($unfinished->isNotEmpty())
            <ul aria-label="{{ __('zimam.dashboard.time_line.unfinished') }}">
                @foreach ($unfinished as $event)
                    @php
                        $elapsed = $event['started'] === null ? null : (int) $event['started']->diffInSeconds($now, true);
                    @endphp

                    <x-status-row
                        wire:key="{{ $event['key'] }}"
                        :name="$event['name']"
                        :href="$event['url']"
                        :stale="! $reachable"
                        :age="$elapsed === null || ! $event['limit'] ? null : __('zimam.dashboard.time_line.elapsed', ['elapsed' => TimeLine::duration($elapsed), 'limit' => TimeLine::duration($event['limit'])])"
                        :state="$elapsed === null || ! $event['limit'] ? __('zimam.jobs.status.'.$event['status']) : null"
                    >
                        {{-- The time against its limit, which the row already says in words. --}}
                        <div @class(['zimam-bar', 'zimam-bar-waiting' => $elapsed === null]) aria-hidden="true">
                            @if ($elapsed !== null && $event['limit'])
                                <b style="width: {{ min(100, intdiv(100 * $elapsed, $event['limit'])) }}%"></b>
                            @endif
                        </div>
                    </x-status-row>
                @endforeach
            </ul>
            @if ($more > 0)
                <p class="zimam-quiet">{{ __('zimam.dashboard.time_line.more', ['count' => $more]) }}</p>
            @endif
        @endif

        <ul aria-label="{{ __('zimam.dashboard.time_line.coming') }}">
            @foreach ($coming as $event)
                <x-status-row
                    wire:key="{{ $event['key'] }}"
                    :name="$event['name']"
                    :href="$event['url']"
                    :age="TimeLine::when($event['at'])"
                    :state="isset($event['days']) ? trans_choice('zimam.dashboard.time_line.in_days', $event['days']) : null"
                    :severity="($event['days'] ?? null) !== null && $event['days'] <= Certificate::WARN_DAYS ? 'warning' : null"
                />
            @endforeach
        </ul>
    </x-filament::section>
</x-filament-widgets::widget>
