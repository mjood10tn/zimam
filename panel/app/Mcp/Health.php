<?php

namespace App\Mcp;

use App\Agent\AgentHealth;
use App\Agent\MetricsReading;
use App\Agent\ServerStatus;
use App\Filament\Pages\Backups;
use App\Filament\Pages\Security;
use App\Filament\Resources\AgentJobResource;
use App\Filament\Widgets\Warnings;
use App\Models\AgentJob;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Models\Certificate;
use App\Models\SecurityFinding;
use Illuminate\Support\Str;

/**
 * "Is anything wrong?" in one answer, from what the panel already knows (D5).
 * It covers the ticked rows only and names those it left out, so a good
 * answer never hides something unseen.
 */
final class Health
{
    /** Rows with something to look at, in the page's order. */
    private const ROWS = [Row::Status, Row::Checks, Row::Jobs, Row::Sites, Row::Domains, Row::Workers, Row::Backups, Row::OsUpdates, Row::ZimamUpdates];

    /** Failed jobs told one by one; the rest are counted. */
    private const MAX_JOBS = 20;

    /**
     * Checks that the warnings tell from live values. The checks run once a
     * night, so theirs may be over: a reboot done since, say. A
     * certificate's has more to say than its warning: certificateSettled().
     */
    private const LIVE_CHECKS = ['reboot_required', 'security_updates_pending'];

    /**
     * @param  int  $hours  how far back a failed job counts
     * @return array{ok: bool, problems: list<array{severity: string, title: string, detail: string, url: ?string}>, not_checked: list<string>}
     */
    public static function for(Permissions $p, int $hours = 24): array
    {
        $sees = fn (Row $row): bool => $p->allows($row, Access::Read);
        // Once each: a hung agent makes every question wait.
        $status = ServerStatus::current();
        $metrics = MetricsReading::current();
        $warnings = array_filter(self::warnings($status, $metrics), fn (array $warning): bool => $sees(self::row($warning['key'])));
        $problems = array_map(self::problem(...), $warnings);
        // First of all: what the warnings below say may be old then.
        $agent = $sees(Row::Status) ? self::agent($status, $metrics) : [];
        foreach (self::ROWS as $row) {
            if ($sees($row)) {
                array_push($problems, ...match ($row) {
                    Row::Checks => self::checks(array_column($warnings, 'key')),
                    Row::Jobs => self::jobs($hours),
                    Row::Backups => self::backups(),
                    default => [],
                });
            }
        }
        usort($problems, fn (array $a, array $b): int => ($b['severity'] === 'critical') <=> ($a['severity'] === 'critical'));
        $problems = [...$agent, ...$problems];
        $left = array_filter(self::ROWS, fn (Row $row): bool => ! $sees($row));

        return [
            'ok' => $problems === [],
            'problems' => $problems,
            'not_checked' => array_values(array_map(fn (Row $row): string => $row->label(), $left)),
        ];
    }

    /** The Dashboard's warnings. Without any answer of the agent yet, those of the panel's own tables. */
    private static function warnings(?ServerStatus $status, ?MetricsReading $metrics): array
    {
        return $status === null ? Warnings::ofSites() : Warnings::inForce($status, $metrics);
    }

    /** The row whose box covers a warning. */
    private static function row(string $key): Row
    {
        return match (Str::before($key, ':')) {
            'site' => Row::Sites,
            'reboot', 'security-updates' => Row::OsUpdates,
            'zimam-update' => Row::ZimamUpdates,
            'certificate' => Row::Domains,
            'worker-crashloop' => Row::Workers,
            default => Row::Status,
        };
    }

    /** The agent doesn't answer, or not all of it: every value here may be old then. */
    private static function agent(?ServerStatus $status, ?MetricsReading $metrics): array
    {
        $reachable = app(AgentHealth::class)->isReachable();
        if ($reachable && $status?->fresh && $metrics?->fresh) {
            return [];
        }

        return [self::problem($reachable ? [
            'severity' => 'critical',
            'title' => __('zimam.ai.health.agent_in_part'),
            'detail' => __('zimam.ai.health.agent_in_part_detail'),
        ] : [
            'severity' => 'critical',
            'title' => __('zimam.agent.banner.heading'),
            'detail' => __('zimam.agent.banner.body', ['command' => __('zimam.agent.banner.command')]),
        ])];
    }

    /** @param list<string> $told the keys of the warnings in this answer */
    private static function checks(array $told): array
    {
        return SecurityFinding::query()
            ->with('site.certificate')
            ->whereIn('status', [SecurityFinding::FAIL, SecurityFinding::WARN])
            ->whereNotIn('check', self::LIVE_CHECKS)
            ->orderBy('id')
            ->get()
            ->reject(fn (SecurityFinding $finding): bool => $finding->check === 'certificate_valid' && self::certificateSettled($finding, $told))
            ->values()
            ->map(fn (SecurityFinding $finding): array => self::problem(Security::failing($finding, $finding->site)))
            ->all();
    }

    /**
     * Whether a certificate's check has nothing left to say: it is about the
     * certificate's end, and a warning in this answer says so too, or the
     * certificate was renewed since. Any other wording counts as a problem,
     * a missing certificate's above all: no warning tells that one.
     *
     * @param  list<string>  $told
     */
    private static function certificateSettled(SecurityFinding $finding, array $told): bool
    {
        // The agent's words for both ends: "expired on" and "expires on" (internal/checks/site.go).
        if ($finding->site === null || ! Str::startsWith($finding->detail, ['The certificate expired on ', 'The certificate expires on '])) {
            return false;
        }
        $certificate = $finding->site->certificate;

        return in_array("certificate:{$finding->site->name}", $told, true)
            || ($certificate?->status === Certificate::ISSUED
                && $certificate->expires_at?->gt(now()->addDays(Certificate::WARN_DAYS))
                && $certificate->updated_at->gt($finding->checked_at));
    }

    private static function jobs(int $hours): array
    {
        $failed = AgentJob::query()->where('status', AgentJob::FAILED)->where('finished_at', '>=', now()->subHours($hours));
        $problems = (clone $failed)->with('related')->latest('id')->limit(self::MAX_JOBS)->get()
            ->map(fn (AgentJob $job): array => self::problem([
                'severity' => 'warning',
                'title' => __('zimam.ai.health.job_failed', ['job' => $job->title()]),
                'detail' => (string) $job->error_message,
                'action' => ['url' => AgentJobResource::getUrl('view', ['record' => $job])],
            ]))
            ->all();
        $more = $failed->count() - count($problems);
        if ($more > 0) {
            $problems[] = self::problem([
                'severity' => 'warning',
                'title' => trans_choice('zimam.ai.health.more_jobs', $more),
                'detail' => __('zimam.ai.health.more_jobs_detail'),
                'action' => ['url' => AgentJobResource::getUrl('index')],
            ]);
        }

        return $problems;
    }

    /** Plans whose newest run failed. */
    private static function backups(): array
    {
        $problems = [];
        foreach (BackupPlan::query()->orderBy('key')->get() as $plan) {
            $run = $plan->runs()->latest('backup_id')->first();
            if ($run?->status === BackupRun::FAILED) {
                $problems[] = self::problem([
                    'severity' => 'critical',
                    'title' => __('zimam.ai.health.backup_failed', ['plan' => $plan->key]),
                    'detail' => (string) $run->error,
                    'action' => ['url' => Backups::getUrl()],
                ]);
            }
        }

        return $problems;
    }

    /**
     * One line of detail: the page has the rest.
     *
     * @param  array{severity: string, title: string, detail: string, action?: array{url: string}}  $warning
     * @return array{severity: string, title: string, detail: string, url: ?string}
     */
    private static function problem(array $warning): array
    {
        return [
            'severity' => $warning['severity'],
            'title' => $warning['title'],
            // A job's or a run's error can hold a deploy URL: masked before it is cut.
            'detail' => Str::limit(LogText::mask(Str::before($warning['detail'], "\n")), 500),
            'url' => $warning['action']['url'] ?? null,
        ];
    }
}
