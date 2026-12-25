<?php

namespace App\Filament\Widgets;

use App\Agent\AgentHealth;
use App\Agent\MetricsReading;
use App\Agent\ServerStatus;
use App\Filament\Pages\Logs;
use App\Filament\Pages\Security;
use App\Filament\Pages\ServerSecurity;
use App\Filament\Pages\Updates;
use App\Filament\Resources\SiteResource;
use App\Models\Certificate;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Support\DisplayTime;
use App\Support\LoadMeters;
use App\Support\MetricWarnings;
use Carbon\CarbonImmutable;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * The bulletin opening and the warnings in force (dashboard brief §3, §6):
 * a headline counting them, one sentence naming them, the issued time,
 * then one row per warning, critical first: agent unreachable (the
 * headline and the banner), sites that failed to set up or to delete, reboot
 * required and security updates pending (§7.5), certificates near or past
 * their end, and the disk, memory and service warnings the Monitoring page
 * shows (MetricWarnings). The server's load stands beside the headline.
 */
class Warnings extends Widget
{
    protected static ?int $sort = 1;

    /** The triage view renders with the page, never after it. */
    protected static ?bool $isLazyLoaded = false;

    protected string $view = 'filament.widgets.warnings';

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $reachable = app(AgentHealth::class)->isReachable();
        $status = ServerStatus::current();
        $warnings = $status === null ? [] : self::inForce($status);
        $reading = MetricsReading::current();

        return [
            'headline' => $this->headline($reachable, $warnings),
            'lede' => $this->lede($status, $warnings),
            'status' => $status,
            'warnings' => $warnings,
            'reading' => $reading,
            'meters' => $reading === null ? [] : LoadMeters::brief($reading),
        ];
    }

    /**
     * What needs attention on one site, for its own page: what the Dashboard
     * says of it, then a certificate that wasn't issued, the last change's
     * error, its failing workers and the checks that don't pass. Whole, in
     * view and without links, as the reader is on the page they would open.
     *
     * @return list<array{severity: 'critical'|'warning', title: string, detail: string, at: string, word?: string}>
     */
    public static function forSite(Site $site): array
    {
        $warnings = self::ofSites($site);
        if ($site->certificate?->status === Certificate::FAILED) {
            $warnings[] = [
                'severity' => 'critical',
                'title' => __('zimam.sites.warnings.certificate_failed', ['site' => $site->name]),
                'detail' => (string) $site->certificate->last_error,
                'at' => __('zimam.dashboard.failed', ['time' => self::time($site->certificate->updated_at->toImmutable(), 'j M H:i')]),
            ];
        }
        if ($site->status === Site::ACTIVE && filled($site->last_error)) {
            $warnings[] = [
                'severity' => 'warning',
                'title' => __('zimam.sites.warnings.last_error', ['site' => $site->name]),
                'detail' => $site->last_error,
                'at' => __('zimam.dashboard.failed', ['time' => self::time($site->updated_at->toImmutable(), 'j M H:i')]),
            ];
        }
        $metrics = MetricsReading::current();
        if ($metrics !== null) {
            array_push($warnings, ...array_filter(
                MetricWarnings::from($metrics->data, $metrics->at),
                fn (array $warning): bool => str_starts_with($warning['key'], "worker-crashloop:{$site->name}:"),
            ));
        }
        foreach ($site->securityFindings as $finding) {
            // The certificate's end is above, from the panel's own copy.
            if (in_array($finding->status, [SecurityFinding::FAIL, SecurityFinding::WARN], true) && $finding->check !== 'certificate_valid') {
                $warnings[] = Security::failing($finding);
            }
        }

        return array_map(fn (array $warning): array => Arr::except($warning, ['key', 'action']), self::criticalFirst($warnings));
    }

    /**
     * What needs attention on every site, or on one: those that failed, then
     * the certificates near or past their end.
     *
     * @return list<array{key: string, severity: 'critical'|'warning', title: string, detail: string, at: string, action: array{label: string, url: string}}>
     */
    public static function ofSites(?Site $site = null): array
    {
        return [...self::siteWarnings($site), ...self::certificateWarnings($site)];
    }

    /**
     * @param  list<array<string, mixed>>  $warnings
     * @return list<array<string, mixed>> critical first; otherwise in their order
     */
    private static function criticalFirst(array $warnings): array
    {
        usort($warnings, fn (array $a, array $b): int => ($a['severity'] === 'critical' ? 0 : 1) <=> ($b['severity'] === 'critical' ? 0 : 1));

        return $warnings;
    }

    /** @return list<array{key: string, severity: 'critical'|'warning', title: string, detail: string, at: string, action?: array{label: string, url: string}}> */
    public static function inForce(ServerStatus $status): array
    {
        $warnings = self::siteWarnings(null);
        if ($status->data['reboot_required'] ?? false) {
            $warnings[] = [
                'key' => 'reboot',
                'severity' => 'warning',
                'title' => __('zimam.dashboard.warnings.reboot.title'),
                'detail' => __('zimam.dashboard.warnings.reboot.detail'),
                'action' => ['label' => __('zimam.dashboard.warnings.reboot.action'), 'url' => ServerSecurity::getUrl().'#updates'],
                'at' => __('zimam.dashboard.checked', ['time' => self::time($status->issuedAt, 'H:i')]),
            ];
        }
        $security = $status->data['updates']['security'] ?? null;
        if (is_int($security) && $security > 0) {
            $checked = $status->data['updates']['checked_at'] ?? null;
            $warnings[] = [
                'key' => 'security-updates',
                'severity' => 'warning',
                'title' => trans_choice('zimam.dashboard.warnings.security_updates.title', $security),
                'detail' => __('zimam.dashboard.warnings.security_updates.detail'),
                'action' => ['label' => __('zimam.dashboard.warnings.security_updates.action'), 'url' => ServerSecurity::getUrl().'#updates'],
                'at' => __('zimam.dashboard.checked', ['time' => self::time(is_string($checked) ? CarbonImmutable::parse($checked) : $status->issuedAt, 'H:i')]),
            ];
        }
        $zimam = $status->data['update_available']['newest'] ?? null;
        if (is_string($zimam)) {
            $warnings[] = [
                'key' => 'zimam-update',
                'severity' => 'warning',
                'title' => __('zimam.dashboard.warnings.zimam_update.title', ['version' => $zimam]),
                'detail' => __('zimam.dashboard.warnings.zimam_update.detail'),
                'action' => ['label' => __('zimam.dashboard.warnings.zimam_update.action'), 'url' => Updates::getUrl()],
                'at' => __('zimam.dashboard.checked', ['time' => self::time($status->issuedAt, 'H:i')]),
            ];
        }
        array_push($warnings, ...self::certificateWarnings());
        $metrics = MetricsReading::current();
        if ($metrics !== null) {
            array_push($warnings, ...self::withActions(MetricWarnings::from($metrics->data, $metrics->at)));
        }

        return self::criticalFirst($warnings);
    }

    /**
     * The warnings of system.metrics with the page that settles each: Logs
     * for a full disk, the site for its worker. The notifications share the
     * warnings, not the links.
     *
     * @param  list<array{key: string, severity: 'critical'|'warning', title: string, detail: string, at: string}>  $warnings
     * @return list<array{key: string, severity: 'critical'|'warning', title: string, detail: string, at: string, action?: array{label: string, url: string}}>
     */
    public static function withActions(array $warnings): array
    {
        return array_map(function (array $warning): array {
            [$kind, $name] = explode(':', $warning['key']) + [1 => ''];
            $site = $kind === 'worker-crashloop' ? Site::query()->where('name', $name)->first() : null;

            return $warning + match (true) {
                $kind === 'disk' => ['action' => ['label' => __('zimam.dashboard.open_logs'), 'url' => Logs::getUrl()]],
                $site !== null => ['action' => self::openSite($site)],
                default => [],
            };
        }, $warnings);
    }

    /** @return array{label: string, url: string} */
    public static function openSite(Site $site): array
    {
        return ['label' => __('zimam.dashboard.open_site'), 'url' => SiteResource::getUrl('view', ['record' => $site])];
    }

    /**
     * Sites that failed to set up or to delete: critical, as nothing more
     * happens to them until someone retries (dashboard brief §2).
     *
     * @return list<array{key: string, severity: 'critical', title: string, detail: string, at: string, action: array{label: string, url: string}}>
     */
    private static function siteWarnings(?Site $only): array
    {
        $failed = Site::query()->where('status', Site::FAILED)->when($only, fn (Builder $query) => $query->whereKey($only))->orderBy('name')->get();

        return $failed->map(fn (Site $site): array => [
            'key' => "site:{$site->name}",
            'severity' => 'critical',
            'title' => __('zimam.dashboard.warnings.site_failed.'.($site->deleteFailed() ? 'title_delete' : 'title'), ['site' => $site->name]),
            // The site's own page has the room for all of it.
            'detail' => $only ? (string) $site->last_error : Str::before((string) $site->last_error, "\n"),
            'at' => __('zimam.dashboard.failed', ['time' => self::time($site->updated_at->toImmutable(), 'j M H:i')]),
            'action' => self::openSite($site),
        ])->all();
    }

    /**
     * Issued certificates within Certificate::WARN_DAYS of their end are a
     * warning, expired ones critical (§9.7's certificate_valid), soonest
     * first. The expiry is the panel's copy; security.check refreshes it.
     *
     * @return list<array{key: string, severity: 'critical'|'warning', title: string, detail: string, at: string, action: array{label: string, url: string}}>
     */
    private static function certificateWarnings(?Site $only = null): array
    {
        $certificates = Certificate::query()
            ->with('site')
            ->where('status', Certificate::ISSUED)
            ->where('expires_at', '<=', now()->addDays(Certificate::WARN_DAYS))
            ->when($only, fn (Builder $query) => $query->whereBelongsTo($only))
            ->orderBy('expires_at')
            ->get();

        return $certificates->map(function (Certificate $certificate): array {
            $days = $certificate->daysLeft();
            $expired = $days === 0;

            return [
                'key' => "certificate:{$certificate->site->name}",
                'severity' => $expired ? 'critical' : 'warning',
                'title' => $expired
                    ? __('zimam.dashboard.warnings.certificate_expired.title', ['site' => $certificate->site->name])
                    : trans_choice('zimam.dashboard.warnings.certificate_expiring.title', $days, ['site' => $certificate->site->name, 'days' => $days]),
                'detail' => __($expired ? 'zimam.dashboard.warnings.certificate_expired.detail' : 'zimam.dashboard.warnings.certificate_expiring.detail'),
                'at' => __('zimam.dashboard.expires', ['time' => self::time($certificate->expires_at, 'j M H:i')]),
                'action' => self::openSite($certificate->site),
            ];
        })->values()->all();
    }

    /** @param list<array{severity: string}> $warnings */
    protected function headline(bool $reachable, array $warnings): string
    {
        return $reachable ? self::tally($warnings) : __('zimam.dashboard.headline.unreachable');
    }

    /** How many warnings are in force, in words. @param list<array{severity: string}> $warnings */
    public static function tally(array $warnings): string
    {
        $critical = count(array_filter($warnings, fn (array $w): bool => $w['severity'] === 'critical'));
        $warning = count($warnings) - $critical;

        return match (true) {
            $critical > 0 && $warning > 0 => __('zimam.dashboard.headline.mixed', [
                'critical' => ucfirst(self::word($critical)),
                'warnings' => trans_choice('zimam.dashboard.headline.warnings_lower', $warning, ['number' => self::word($warning)]),
            ]),
            $critical > 0 => trans_choice('zimam.dashboard.headline.critical', $critical, ['number' => ucfirst(self::word($critical))]),
            $warning > 0 => trans_choice('zimam.dashboard.headline.warnings', $warning, ['number' => ucfirst(self::word($warning))]),
            default => __('zimam.dashboard.headline.none'),
        };
    }

    /** @param list<array{title: string}> $warnings */
    protected function lede(?ServerStatus $status, array $warnings): string
    {
        if ($status === null) {
            return __('zimam.dashboard.lede.no_report');
        }
        $sentence = self::sentence($warnings);

        return $status->fresh
            ? $sentence
            : __('zimam.dashboard.lede.cached', ['time' => self::time($status->issuedAt), 'sentence' => lcfirst($sentence)]);
    }

    /** The warnings by name, or that there are none. @param list<array{title: string}> $warnings */
    public static function sentence(array $warnings): string
    {
        return $warnings === []
            ? __('zimam.dashboard.lede.none')
            : implode(' ', array_map(fn (array $w): string => $w['title'].'.', $warnings));
    }

    /** Time in the panel's display zone: seconds for the bulletin, which refreshes every 10 s; minutes for checks. */
    public static function time(CarbonImmutable $at, string $format = 'H:i:s'): string
    {
        return DisplayTime::format($at, $format);
    }

    /** A small number in words, for a headline. */
    public static function word(int $number): string
    {
        return __('zimam.numbers')[$number] ?? (string) $number;
    }
}
