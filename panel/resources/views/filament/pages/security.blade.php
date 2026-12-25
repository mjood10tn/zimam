@php
    use App\Filament\Resources\SiteResource;
    use App\Filament\Widgets\TimeLine;
    use App\Models\Domain;
    use App\Models\SecurityFinding;
    use App\Support\DisplayTime;
    use Filament\Support\Icons\Heroicon;

    $passing = $server->where('status', SecurityFinding::PASS);
@endphp

<x-filament-panels::page>
    <x-page-opening :title="__('zimam.checks.title')" :headline="$headline">
        <x-slot:issued>
            @if ($checked)
                {{ __('zimam.checks.last', ['time' => DisplayTime::format($checked, 'j M H:i')]) }}
            @endif
            {{ __('zimam.checks.schedule') }}
        </x-slot:issued>

        <div class="zimam-opening-action">{{ $this->runChecksAction }}</div>
    </x-page-opening>

    @if ($failing !== [])
        <section class="zimam-area-warnings fi-section" aria-labelledby="zimam-failing-heading">
            <h2 id="zimam-failing-heading" class="sr-only">{{ __('zimam.checks.not_passing') }}</h2>
            @include('filament.widgets.warning-list', ['warnings' => $failing, 'label' => __('zimam.checks.not_passing')])
        </section>
    @endif

    <x-filament::section class="zimam-area-sites" :heading="__('zimam.dashboard.sites.heading')" :aria-label="__('zimam.dashboard.sites.heading')">
        @if ($sites === [])
            <p class="zimam-quiet">{{ __('zimam.sites.empty') }}</p>
        @else
            {{-- As the Dashboard's sites: lines on a narrow sheet, a table on a wide one, with its roles written out. --}}
            <table class="zimam-sites" role="table" aria-label="{{ __('zimam.dashboard.sites.heading') }}">
                <thead role="rowgroup">
                    <tr role="row">
                        <th scope="col" role="columnheader" class="zimam-c-site">{{ __('zimam.checks.columns.site') }}</th>
                        <th scope="col" role="columnheader">{{ __('zimam.checks.columns.https') }}</th>
                        <th scope="col" role="columnheader" class="zimam-c-span">{{ __('zimam.checks.columns.protections') }}</th>
                        <th scope="col" role="columnheader">{{ __('zimam.checks.columns.checks') }}</th>
                        <th scope="col" role="columnheader" class="zimam-c-age">{{ __('zimam.dashboard.sites.columns.checked') }}</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    @foreach ($sites as $row)
                        @php($hostname = (string) $row['site']->primaryDomain?->hostname)

                        <tr wire:key="site-{{ $row['site']->id }}" role="row">
                            <th scope="row" role="rowheader" class="zimam-c-site">
                                <a href="{{ SiteResource::getUrl('view', ['record' => $row['site']]) }}">{{ $row['site']->name }}</a>
                                <span class="zimam-domain" title="{{ $hostname }}">{{ Domain::short($hostname, 28) }}</span>
                            </th>
                            <td role="cell" class="zimam-c-cert">
                                {{ __('zimam.checks.https.'.$row['https']) }}@if ($row['expires']),
                                    <span @class(['zimam-word-warning' => $row['expires_soon']])>{{ __('zimam.checks.expires', ['date' => DisplayTime::format($row['expires'], 'j M Y')]) }}</span>
                                @endif
                            </td>
                            <td role="cell" class="zimam-c-span">
                                {{ $row['protections'] === [] ? __('zimam.checks.protections.none') : implode(', ', array_map(fn (string $p): string => __('zimam.checks.protections.'.$p), $row['protections'])) }}
                            </td>
                            <td role="cell">
                                @if ($row['count'] === 0)
                                    {{ __('zimam.checks.site_not_run') }}
                                @else
                                    <span @class(['zimam-word-'.$row['severity'] => $row['severity'] !== null])>{{ __('zimam.checks.site_passing', ['pass' => $row['pass'], 'count' => $row['count']]) }}</span>
                                @endif
                            </td>
                            <td role="cell" class="zimam-c-age zimam-age">{{ $row['checked'] ? TimeLine::when($row['checked']) : '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <x-filament::section class="zimam-area-server" :heading="__('zimam.checks.server')" :aria-label="__('zimam.checks.server')">
        @if ($server->isEmpty())
            <p class="zimam-quiet">{{ __('zimam.checks.not_run') }}</p>
        @else
            <details class="zimam-fold" wire:ignore.self>
                <summary>
                    {{ __('zimam.checks.passing', ['pass' => $passing->count(), 'count' => $server->count()]) }}
                    <x-filament::icon :icon="Heroicon::ChevronDown" class="zimam-chevron" />
                </summary>
                <ul class="zimam-units">
                    @foreach ($passing as $finding)
                        <x-status-row wire:key="server-{{ $finding->check }}" :name="__('zimam.checks.names.'.$finding->check)" :state="__('zimam.checks.status.pass')">{{ $finding->detail }}</x-status-row>
                    @endforeach
                </ul>
            </details>
        @endif
    </x-filament::section>
</x-filament-panels::page>
