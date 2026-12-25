@php
    use App\Filament\Resources\AgentJobResource;
    use App\Filament\Widgets\TimeLine;
    use App\Models\AgentJob;
    use App\Models\Certificate;
    use App\Models\Site;
    use App\Support\DisplayTime;
@endphp

{{-- A site's Overview: what needs attention, its facts with the rare action beside the fact it changes, then deleting it. --}}
<div class="zimam-stack">
    @if ($warnings !== [])
        <section class="fi-section" aria-labelledby="zimam-site-warnings">
            <h2 id="zimam-site-warnings" class="sr-only">{{ __('zimam.dashboard.warnings_label') }}</h2>
            @include('filament.widgets.warning-list')
        </section>
    @endif

    <x-filament::section :heading="__('zimam.sites.facts')">
        <x-fact-grid>
            <div>
                <dt>{{ __('zimam.sites.fields.status') }}</dt>
                <dd @class(['zimam-word-critical' => $site->status === Site::FAILED])>{{ __("zimam.sites.status.{$site->status}") }}</dd>
            </div>
            <div>
                <dt>{{ __('zimam.sites.fields.url') }}</dt>
                <dd><a href="{{ $site->url() }}" target="_blank" rel="noopener noreferrer" class="zimam-link">{{ $site->url() }}</a></dd>
            </div>
            <div>
                <dt>{{ __('zimam.sites.fields.type') }}</dt>
                <dd>{{ __("zimam.sites.types.{$site->type}") }}</dd>
            </div>
            <div>
                <dt>{{ __('zimam.sites.fields.php_version') }}</dt>
                <dd class="zimam-fact-action">
                    <span>{{ $site->php_version ?? __('zimam.sites.fields.php_static') }}</span>
                    @if ($switchPhp->isVisible())
                        {{ $switchPhp }}
                    @endif
                </dd>
            </div>
            <div>
                <dt>{{ __('zimam.sites.fields.certificate') }}</dt>
                <dd>
                    <span @class(['zimam-word-'.$site->certificate?->severity() => $site->certificate?->severity() !== null])>
                        {{ match ($site->certificate?->status) {
                            Certificate::ISSUED => __('zimam.sites.certificate.issued', ['date' => DisplayTime::format($site->certificate->expires_at, 'j M Y')]),
                            Certificate::ISSUING => __('zimam.sites.certificate.issuing'),
                            Certificate::FAILED => __('zimam.sites.certificate.failed'),
                            default => __('zimam.sites.certificate.none'),
                        } }}
                    </span>
                </dd>
            </div>
            <div>
                <dt>{{ __('zimam.sites.fields.last_deploy') }}</dt>
                <dd>
                    @if ($deployment)
                        {{ $deployment->finished_at->diffForHumans() }}@if ($deployment->commit), <code>{{ substr($deployment->commit, 0, 7) }}</code>@endif
                    @else
                        {{ __('zimam.sites.never') }}
                    @endif
                </dd>
            </div>
            @if ($job)
                <div>
                    <dt>{{ __('zimam.sites.fields.last_job') }}</dt>
                    <dd>
                        <a href="{{ AgentJobResource::getUrl('view', ['record' => $job]) }}" class="zimam-link">{{ $job->title() }}</a>
                        <span @class(['zimam-word-critical' => $job->status === AgentJob::FAILED])>{{ __('zimam.jobs.status.'.$job->status) }}</span>
                        <span class="zimam-age">{{ TimeLine::when($job->finished_at ?? $job->created_at) }}</span>
                    </dd>
                </div>
            @endif
            <div>
                <dt>{{ __('zimam.checks.title') }}</dt>
                <dd>{{ $checks === 0 ? __('zimam.checks.site_not_run') : __('zimam.checks.site_passing', ['pass' => $passing, 'count' => $checks]) }}</dd>
            </div>
            <div>
                <dt>{{ __('zimam.sites.fields.template_version') }}</dt>
                <dd>{{ $site->template_version ?? '—' }}</dd>
            </div>
        </x-fact-grid>
    </x-filament::section>

    @if ($delete->isVisible())
        <x-filament::section :heading="__('zimam.sites.delete.section')" :description="__('zimam.sites.delete.description')">
            {{ $delete }}
        </x-filament::section>
    @endif
</div>
