<?php

namespace App\Filament\Widgets;

use App\Agent\AgentHealth;
use App\Agent\MetricsReading;
use App\Agent\ServerStatus;
use App\Filament\Pages\Logs;
use App\Filament\Pages\ServerSecurity;
use App\Filament\Pages\Updates;
use App\Filament\Resources\SiteResource;
use App\Models\Certificate;
use App\Models\Site;
use App\Support\DisplayTime;
use App\Support\LoadMeters;
use App\Support\MetricWarnings;
use Carbon\CarbonImmutable;
use Filament\Widgets\Widget;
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

    /** @return list<array{key: string, severity: 'critical'|'warning', title: string, detail: string, at: string, action?: array{label: string, url: string}}> */
    public static function inForce(ServerStatus $status): array
    {
        $warnings = self::siteWarnings();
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
        // Critical first; otherwise in the order above.
        usort($warnings, fn (array $a, array $b): int => ($a['severity'] === 'critical' ? 0 : 1) <=> ($b['severity'] === 'critical' ? 0 : 1));

        return $warnings;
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
    private static function openSite(Site $site): array
    {
        return ['label' => __('zimam.dashboard.open_site'), 'url' => SiteResource::getUrl('view', ['record' => $site])];
    }

    /**
     * Sites that failed to set up or to delete: critical, as nothing more
     * happens to them until someone retries (dashboard brief §2).
     *
     * @return list<array{key: string, severity: 'critical', title: string, detail: string, at: string, action: array{label: string, url: string}}>
     */
    private static function siteWarnings(): array
    {
        return Site::query()->where('status', Site::FAILED)->orderBy('name')->get()->map(fn (Site $site): array => [
            'key' => "site:{$site->name}",
            'severity' => 'critical',
            'title' => __('zimam.dashboard.warnings.site_failed.'.($site->deleteFailed() ? 'title_delete' : 'title'), ['site' => $site->name]),
            'detail' => Str::before((string) $site->last_error, "\n"),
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
    private static function certificateWarnings(): array
    {
        $certificates = Certificate::query()
            ->with('site')
            ->where('status', Certificate::ISSUED)
            ->where('expires_at', '<=', now()->addDays(Certificate::WARN_DAYS))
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
        if (! $reachable) {
            return __('zimam.dashboard.headline.unreachable');
        }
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
        $sentence = $warnings === []
            ? __('zimam.dashboard.lede.none')
            : implode(' ', array_map(fn (array $w): string => $w['title'].'.', $warnings));

        return $status->fresh
            ? $sentence
            : __('zimam.dashboard.lede.cached', ['time' => self::time($status->issuedAt), 'sentence' => lcfirst($sentence)]);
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
