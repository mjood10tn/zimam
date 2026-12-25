@php
    use App\Filament\Resources\SiteResource;
    use App\Filament\Widgets\TimeLine;
    use App\Models\Certificate;
    use App\Models\Domain;
    use App\Models\Site;
    use App\Support\DisplayTime;
    use Illuminate\Support\Str;

    $columns = ['site', 'domain', 'state', 'https', 'cert', 'ends', 'php', 'deploy', 'age'];
@endphp

{{--
    Two lines a site on a narrow sheet, a table from 600px of its own width,
    and from 1800px a column for each fact. The roles stay written out, as a
    table laid out with flex loses its own.
--}}
<x-filament-widgets::widget class="zimam-area-sites" wire:poll.10s>
    <x-filament::section :heading="__('zimam.dashboard.sites.heading')">
        @if ($count > 0)
            <x-slot:after-header>
                <span class="zimam-count">{{ trans_choice('zimam.dashboard.sites.count', $count) }}</span>
                @if ($reachable)
                    <x-filament::button tag="a" color="gray" :href="SiteResource::getUrl('create')">{{ __('zimam.dashboard.sites.new') }}</x-filament::button>
                @else
                    <x-filament::button color="gray" disabled aria-describedby="zimam-new-site-paused">{{ __('zimam.dashboard.sites.new') }}</x-filament::button>
                @endif
            </x-slot:after-header>
        @endif

        @if (! $reachable)
            <p id="zimam-new-site-paused" class="zimam-paused">{{ __('zimam.agent.paused') }}</p>
        @endif

        @if ($count === 0)
            <div class="zimam-empty">
                <h3>{{ __('zimam.dashboard.sites.empty.heading') }}</h3>
                <p>{{ __('zimam.dashboard.sites.empty.text') }}</p>
                @if ($reachable)
                    <x-filament::button tag="a" :color="$primary ? 'primary' : 'gray'" :href="SiteResource::getUrl('create')">{{ __('zimam.dashboard.sites.new') }}</x-filament::button>
                @else
                    <x-filament::button color="gray" disabled aria-describedby="zimam-new-site-paused">{{ __('zimam.dashboard.sites.new') }}</x-filament::button>
                @endif
            </div>
        @else
            <table class="zimam-sites" role="table" aria-label="{{ __('zimam.dashboard.sites.heading') }}">
                <thead role="rowgroup">
                    <tr role="row">
                        <th scope="col" role="columnheader" class="zimam-c-site">{{ __('zimam.dashboard.sites.columns.site') }}</th>
                        <th scope="col" role="columnheader" class="zimam-c-domain">{{ __('zimam.dashboard.sites.columns.domain') }}</th>
                        <th scope="col" role="columnheader" class="zimam-c-state">{{ __('zimam.dashboard.sites.columns.state') }}</th>
                        <th scope="col" role="columnheader" class="zimam-c-https">{{ __('zimam.dashboard.sites.columns.https') }}</th>
                        <th scope="col" role="columnheader" class="zimam-c-cert"><span class="zimam-in">{{ __('zimam.dashboard.sites.columns.https_certificate') }}</span><span class="zimam-out">{{ __('zimam.dashboard.sites.columns.certificate') }}</span></th>
                        <th scope="col" role="columnheader" class="zimam-c-ends">{{ __('zimam.dashboard.sites.columns.ends') }}</th>
                        <th scope="col" role="columnheader" class="zimam-c-php">{{ __('zimam.dashboard.sites.columns.php') }}</th>
                        <th scope="col" role="columnheader" class="zimam-c-deploy">{{ __('zimam.dashboard.sites.columns.deploy') }}</th>
                        <th scope="col" role="columnheader" class="zimam-c-age">{{ __('zimam.dashboard.sites.columns.checked') }}</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    @foreach ($sites as ['site' => $site, 'busy' => $busy, 'deployed' => $deployed, 'checked' => $checked])
                        @php
                            $hostname = (string) $site->primaryDomain?->hostname;
                            $certificate = $site->certificate;
                            $issued = $certificate?->status === Certificate::ISSUED;
                            $days = $issued ? $certificate->daysLeft() : null;
                            $https = __('zimam.dashboard.sites.'.($issued ? 'https_on' : 'https_off'));
                            [$cert, $severity] = match ($certificate?->status) {
                                Certificate::ISSUED => match (true) {
                                    $days === 0 => [__('zimam.dashboard.sites.certificate_expired'), 'critical'],
                                    default => [__('zimam.dashboard.sites.certificate_days', ['days' => $days]), $days <= Certificate::WARN_DAYS ? 'warning' : null],
                                },
                                Certificate::FAILED => [__('zimam.dashboard.sites.certificate_failed'), 'critical'],
                                Certificate::ISSUING => [__('zimam.dashboard.sites.certificate_issuing'), null],
                                default => [null, null],
                            };
                            $pending = in_array($site->status, [Site::PROVISIONING, Site::DELETING], true);
                        @endphp

                        <tr wire:key="site-{{ $site->id }}" role="row" @class(['zimam-pending' => $pending, 'zimam-stale' => ! $reachable])>
                            <th scope="row" role="rowheader" class="zimam-c-site">
                                <a href="{{ SiteResource::getUrl('view', ['record' => $site]) }}">{{ $site->name }}</a>
                                <span class="zimam-domain" title="{{ $hostname }}">{{ Domain::short($hostname, 28) }}</span>
                            </th>
                            <td role="cell" class="zimam-c-domain" title="{{ $hostname }}">{{ Domain::short($hostname, 40) }}</td>
                            @if ($site->status === Site::ACTIVE)
                                <td role="cell" class="zimam-c-state">{{ __('zimam.sites.status.active') }}</td>
                                <td role="cell" class="zimam-c-https">{{ $https }}</td>
                                <td role="cell" class="zimam-c-cert">
                                    <span class="zimam-in">{{ $https }}@if ($cert !== null), @endif</span>
                                    @if ($cert !== null)
                                        <span @class(['zimam-word-'.$severity => $severity !== null])>{{ $cert }}</span>
                                    @endif
                                </td>
                                <td role="cell" class="zimam-c-ends">{{ $issued ? DisplayTime::format($certificate->expires_at, 'j M') : '' }}</td>
                                <td role="cell" class="zimam-c-php">
                                    @if ($site->runsPhp())
                                        <span class="zimam-in-row">{{ __('zimam.dashboard.sites.php_prefix') }}</span> {{ $site->php_version }}
                                    @else
                                        {{ __('zimam.dashboard.sites.static') }}
                                    @endif
                                </td>
                                <td role="cell" class="zimam-c-deploy">
                                    @if ($busy)
                                        {{ __('zimam.dashboard.sites.job_running') }}
                                    @elseif ($deployed)
                                        <span class="zimam-in-row">{{ __('zimam.dashboard.sites.deploy_prefix') }}</span> {{ $deployed->diffForHumans(['short' => true]) }}
                                    @endif
                                </td>
                            @else
                                {{-- One sentence over the columns between the site and its age; the browser caps the span at those shown. --}}
                                <td role="cell" class="zimam-c-span" colspan="4">
                                    @if ($pending)
                                        <x-filament::badge color="gray">{{ __('zimam.dashboard.sites.'.($site->status === Site::DELETING ? 'deleting' : 'setting_up')) }}</x-filament::badge>
                                    @else
                                        <span class="zimam-word-critical">{{ __('zimam.dashboard.sites.'.($site->deleteFailed() ? 'failed_delete' : 'failed_setup')) }}</span>
                                        {{ Str::before((string) $site->last_error, "\n") }}
                                    @endif
                                </td>
                            @endif
                            <td role="cell" class="zimam-c-age zimam-age">
                                @if ($checked)
                                    @if ($reachable){{ TimeLine::when($checked) }}@else<s>{{ TimeLine::when($checked) }}</s>@endif
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            @if ($more)
                <a href="{{ SiteResource::getUrl('index') }}" class="zimam-link">{{ __('zimam.dashboard.sites.all', ['count' => $count]) }}</a>
            @endif
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
