@php
    use App\Models\AgentJob;
    use App\Support\DisplayTime;
@endphp

{{-- A site's Backups tab (v0.5.0): the plans that include it, their runs with restore, and its recent restores. --}}
<div class="zimam-stack" @if ($pending) wire:poll.5s="mountedActions.length || $refresh()" @endif>
    <x-filament::section :heading="__('zimam.backups.tab.plans')">
        <x-slot name="afterHeader">
            <a href="{{ \App\Filament\Pages\Backups::getUrl() }}" class="zimam-link">{{ __('zimam.backups.tab.manage') }}</a>
        </x-slot>
        @if ($plans->isEmpty())
            <p class="zimam-quiet">{{ __('zimam.backups.tab.no_plans') }}</p>
        @else
            <ul>
                @foreach ($plans as $plan)
                    <x-status-row wire:key="plan-{{ $plan->id }}" :name="$plan->key">
                        {{ $plan->scheduleLabel() }} · {{ __('zimam.backups.plans.to', ['destination' => $plan->destination->key]) }}
                    </x-status-row>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

    @if ($plans->isNotEmpty())
        @livewire(\App\Filament\Pages\Backups\RunsTable::class, ['site' => $site], key('site-backup-runs-'.$site->id))
    @endif

    <x-filament::section :heading="__('zimam.backups.tab.restores')">
        @if ($restores->isEmpty())
            <p class="zimam-quiet">{{ __('zimam.backups.tab.no_restores') }}</p>
        @else
            <ul>
                @foreach ($restores as $job)
                    <x-status-row
                        wire:key="restore-{{ $job->id }}"
                        :name="$job->params['part'] ?? ''"
                        :age="DisplayTime::format($job->created_at, 'j M Y H:i')"
                        :state="__('zimam.jobs.status.'.$job->status)"
                        :severity="$job->status === AgentJob::FAILED ? 'critical' : null"
                        :pending="! $job->isFinished()"
                    >
                        <span>{{ __('zimam.backups.tab.from', ['plan' => $job->params['plan'] ?? '', 'backup' => $job->params['backup'] ?? '']) }}</span>
                        @if (isset($job->result['folder']))
                            <p>{{ __('zimam.backups.tab.into_folder', ['folder' => $job->result['folder']]) }}</p>
                        @elseif (isset($job->result['database']))
                            <p>{{ __('zimam.backups.tab.into_database', ['database' => $job->result['database']]) }}</p>
                        @endif
                        @if (! empty($job->result['skipped_links']))
                            <p>{{ __('zimam.backups.tab.skipped_links') }}</p>
                            <ul class="zimam-text">
                                @foreach ($job->result['skipped_links'] as $link)
                                    <li>{{ $link }}</li>
                                @endforeach
                            </ul>
                        @endif
                        @if ($job->status === AgentJob::FAILED && $job->error_message)
                            <p class="zimam-error">{{ $job->error_message }}</p>
                        @endif
                    </x-status-row>
                @endforeach
            </ul>
        @endif
    </x-filament::section>
</div>
