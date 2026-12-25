<?php

namespace App\Filament\Pages;

use App\Actions\SubmitAgentCommand;
use App\Agent\AgentHealth;
use App\Agent\Exceptions\AgentException;
use App\Console\Commands\RunSecurityChecks;
use App\Filament\NavigationGroup;
use App\Filament\Widgets\TimeLine;
use App\Filament\Widgets\Warnings;
use App\Models\Certificate;
use App\Models\SecurityFinding;
use App\Models\Site;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use UnitEnum;

/**
 * How many checks don't pass, those checks with what fixes each, every
 * site's HTTPS state, certificate expiry and active protections, then the
 * server's passing checks; "Run checks now" (§7.3, §9.7).
 */
class Security extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Security;

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.security';

    public static function getNavigationLabel(): string
    {
        return __('zimam.checks.title');
    }

    public function getTitle(): string
    {
        return __('zimam.checks.title');
    }

    /** The opening holds the page's name, so Filament's heading goes. */
    public function getHeading(): ?string
    {
        return null;
    }

    /** @return array<string> */
    public function getPageClasses(): array
    {
        return ['zimam-overview', 'zimam-security'];
    }

    public function runChecksAction(): Action
    {
        return AgentHealth::guard(
            Action::make('runChecks')
                ->label(__('zimam.checks.run'))
                ->color('gray')
                ->action(fn () => $this->runChecks()),
        );
    }

    /** Submits the server's checks and every active site's; the outcomes store the findings. */
    private function runChecks(): void
    {
        foreach (RunSecurityChecks::commands() as $command) {
            try {
                app(SubmitAgentCommand::class)->run($command, $command->site === null ? null : Site::query()->where('name', $command->site)->first());
            } catch (Halt) {
                return;
            } catch (AgentException $e) {
                Notification::make()->title($e->getMessage())->danger()->send();

                return;
            }
        }
        Notification::make()->title(__('zimam.checks.submitted'))->body(__('zimam.php.submitted_body'))->success()->send();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $sites = Site::query()->with(['primaryDomain', 'securitySettings', 'certificate', 'securityFindings'])->orderBy('name')->get();
        $server = $this->inOrder(SecurityFinding::query()->where('scope', 'server')->get(), SecurityFinding::SERVER_CHECKS);
        $rows = [];
        foreach ($server as $finding) {
            $rows[] = self::failing($finding);
        }
        foreach ($sites as $site) {
            foreach ($this->inOrder($site->securityFindings, SecurityFinding::SITE_CHECKS) as $finding) {
                $rows[] = self::failing($finding, $site);
            }
        }
        $findings = $server->concat($sites->flatMap->securityFindings);

        return [
            'headline' => $this->headline($findings->countBy('status')->all()),
            'checked' => $findings->max('checked_at'),
            'failing' => $this->worstFirst(array_filter($rows)),
            'sites' => $sites->map(fn (Site $site): array => $this->siteRow($site))->all(),
            'server' => $server,
        ];
    }

    /** @param array<string, int> $counts findings by status */
    private function headline(array $counts): string
    {
        $say = fn (string $key, int $count, bool $first = true): string => trans_choice("zimam.checks.headline.{$key}", $count, [
            'number' => $first ? ucfirst(Warnings::word($count)) : Warnings::word($count),
        ]);
        $fail = $counts[SecurityFinding::FAIL] ?? 0;
        $warn = $counts[SecurityFinding::WARN] ?? 0;

        return match (true) {
            $counts === [] => __('zimam.checks.headline.not_run'),
            $fail > 0 && $warn > 0 => __('zimam.checks.headline.mixed', ['fail' => $say('mixed_fail', $fail), 'warn' => $say('mixed_warn', $warn, false)]),
            $fail > 0 => $say('fail', $fail),
            $warn > 0 => $say('warn', $warn),
            isset($counts[SecurityFinding::INCONCLUSIVE]) => $say('inconclusive', $counts[SecurityFinding::INCONCLUSIVE]),
            default => __('zimam.checks.headline.pass'),
        };
    }

    /**
     * A check that doesn't pass as a row of the warning list, with the page that fixes it; null for one that passes.
     *
     * @return array{status: string, severity: 'critical'|'warning', word: string, title: string, detail: string, at: string, action?: array{label: string, url: string}}|null
     */
    public static function failing(SecurityFinding $finding, ?Site $site = null): ?array
    {
        if ($finding->status === SecurityFinding::PASS) {
            return null;
        }
        $name = __("zimam.checks.names.{$finding->check}");
        $section = SecurityFinding::FIXED_IN[$finding->check] ?? null;

        return [
            'status' => $finding->status,
            'severity' => $finding->status === SecurityFinding::FAIL ? 'critical' : 'warning',
            'word' => __("zimam.checks.status.{$finding->status}"),
            'title' => $site === null ? $name : __('zimam.checks.site_check', ['site' => $site->name, 'check' => $name]),
            'detail' => $finding->detail,
            'at' => __('zimam.dashboard.checked', ['time' => TimeLine::when($finding->checked_at)]),
        ] + match (true) {
            $site !== null => ['action' => Warnings::openSite($site)],
            $section !== null => ['action' => ['label' => __("zimam.checks.fix.{$section}"), 'url' => ServerSecurity::getUrl()."#{$section}"]],
            default => [],
        };
    }

    /**
     * @param  array<array{status: string}>  $rows
     * @return list<array{status: string}>
     */
    private function worstFirst(array $rows): array
    {
        $order = [SecurityFinding::FAIL, SecurityFinding::WARN, SecurityFinding::INCONCLUSIVE];
        usort($rows, fn (array $a, array $b): int => array_search($a['status'], $order, true) <=> array_search($b['status'], $order, true));

        return $rows;
    }

    /**
     * @param  Collection<int, SecurityFinding>  $findings
     * @param  list<string>  $checks
     * @return Collection<int, SecurityFinding>
     */
    private function inOrder(Collection $findings, array $checks): Collection
    {
        return $findings->sortBy(fn (SecurityFinding $f): int|false => array_search($f->check, $checks, true))->values();
    }

    /** @return array<string, mixed> */
    private function siteRow(Site $site): array
    {
        $settings = $site->securitySettings;
        $certificate = $site->certificate?->status === Certificate::ISSUED ? $site->certificate : null;
        $protections = array_keys(array_filter([
            'headers_preset' => $settings?->headers_preset,
            'hsts' => $settings?->hsts_max_age !== null,
            'block_risky_functions' => $settings?->block_risky_functions,
            'restrict_to_site_folder' => $settings?->restrict_to_site_folder,
            'ip_allow' => filled($settings?->ip_allow),
            'ip_deny' => filled($settings?->ip_deny),
            'password_protection' => $settings?->password_protection,
        ]));
        $statuses = $site->securityFindings->countBy('status');

        return [
            'site' => $site,
            'https' => match (true) {
                $certificate === null => 'none',
                (bool) $settings?->force_https => 'forced',
                default => 'available',
            },
            'expires' => $certificate?->expires_at,
            'expires_soon' => $certificate?->expires_at !== null && $certificate->expires_at->lte(now()->addDays(Certificate::WARN_DAYS)),
            'protections' => $protections,
            'count' => $statuses->sum(),
            'pass' => $statuses->get(SecurityFinding::PASS, 0),
            'severity' => match (true) {
                $statuses->has(SecurityFinding::FAIL) => 'critical',
                $statuses->has(SecurityFinding::WARN), $statuses->has(SecurityFinding::INCONCLUSIVE) => 'warning',
                default => null,
            },
            'checked' => $site->securityFindings->max('checked_at'),
        ];
    }
}
