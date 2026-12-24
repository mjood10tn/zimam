<?php

namespace App\Filament\Widgets;

use App\Agent\AgentHealth;
use App\Agent\ServerStatus;
use App\Filament\Pages\Backups;
use App\Filament\Pages\Security;
use App\Filament\Resources\AgentJobResource;
use App\Filament\Resources\SiteResource;
use App\Models\AgentJob;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Models\Certificate;
use App\Models\Domain;
use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;

/** What ended last, what runs or waits now, and what comes next, from what the panel stored. */
class TimeLine extends Widget
{
    protected static ?bool $isLazyLoaded = false;

    protected string $view = 'filament.widgets.time-line';

    private const FINISHED = 3;

    private const UNFINISHED = 5;

    private const BACKUPS = 3;

    /** When routes/console.php runs the security checks, in UTC. */
    private const CHECKS_AT = '03:30';

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $health = app(AgentHealth::class);
        $unfinished = $this->unfinished();

        return [
            'reachable' => $health->isReachable(),
            'now' => $health->isReachable() ? CarbonImmutable::now() : $health->lastAnswer(),
            'finished' => $this->finished(),
            'unfinished' => $unfinished->take(self::UNFINISHED),
            'more' => max(0, $unfinished->count() - self::UNFINISHED),
            'coming' => $this->coming(),
        ];
    }

    /**
     * The last events, oldest first. The daily checks submit one job for the
     * server and one for each site, so the newest check stands for them all.
     *
     * @return Collection<int, array{key: string, name: string, url: string, at: CarbonInterface, status: string}>
     */
    private function finished(): Collection
    {
        $jobs = fn (string $operator, int $limit): Collection => $this->jobs()
            ->whereIn('status', AgentJob::FINISHED)
            ->whereNotNull('finished_at')
            ->where('command', $operator, 'security.check')
            ->latest('finished_at')
            ->limit($limit)
            ->get();
        $checks = $jobs('=', 1)->map(fn (AgentJob $job): array => ['name' => __('zimam.jobs.names')['security.check']] + $this->job($job));
        $runs = $this->timerRuns()
            ->where('status', '!=', BackupRun::RUNNING)
            ->whereNotNull('finished_at')
            ->latest('finished_at')
            ->limit(self::FINISHED)
            ->get();

        return $jobs('!=', self::FINISHED)->map($this->job(...))->toBase()
            ->concat($checks)
            ->concat($runs->map($this->run(...)))
            ->sortByDesc('at')
            ->take(self::FINISHED)
            ->reverse()
            ->values();
    }

    /** @return Collection<int, array{key: string, name: string, url: string, status: string, started: ?CarbonInterface, limit: ?int}> */
    private function unfinished(): Collection
    {
        return $this->jobs()->whereNotIn('status', AgentJob::FINISHED)->oldest('id')->get()->map($this->job(...))->toBase()
            ->concat($this->timerRuns()->where('status', BackupRun::RUNNING)->get()->map($this->run(...)));
    }

    /**
     * The next run of each backup plan, the next security checks and the
     * certificate that ends first, soonest first.
     *
     * @return Collection<int, array{key: string, name: string, url: string, at: CarbonInterface, days?: int}>
     */
    private function coming(): Collection
    {
        $zone = ServerStatus::current()?->timezone() ?? 'UTC';
        $backups = BackupPlan::query()->where('status', BackupPlan::ACTIVE)->get()->toBase()
            ->map(fn (BackupPlan $plan): array => [
                'key' => "plan-{$plan->id}",
                'name' => $this->backupName($plan),
                'url' => Backups::getUrl(),
                'at' => $plan->nextRunAt($zone),
            ])
            ->sortBy('at')
            ->take(self::BACKUPS);
        $checks = CarbonImmutable::parse(self::CHECKS_AT, 'UTC');
        $coming = $backups->push([
            'key' => 'checks',
            'name' => __('zimam.jobs.names')['security.check'],
            'url' => Security::getUrl(),
            'at' => $checks->isFuture() ? $checks : $checks->addDay(),
        ]);
        $certificate = Certificate::query()->with('site.primaryDomain')->where('status', Certificate::ISSUED)->where('expires_at', '>', now())->orderBy('expires_at')->first();
        if ($certificate !== null) {
            $coming->push([
                'key' => 'certificate',
                'name' => __('zimam.dashboard.time_line.certificate_ends', ['domain' => Domain::short((string) $certificate->site->primaryDomain?->hostname)]),
                'url' => SiteResource::getUrl('view', ['record' => $certificate->site]),
                'at' => $certificate->expires_at,
                'days' => $certificate->daysLeft(),
            ]);
        }

        return $coming->sortBy('at')->values();
    }

    /** @return Builder<AgentJob> */
    private function jobs(): Builder
    {
        return AgentJob::query()->with(['related' => fn (MorphTo $related) => $related->morphWith([Certificate::class => ['site']])]);
    }

    /** Runs a plan's timer began: one from the panel has its own job. @return Builder<BackupRun> */
    private function timerRuns(): Builder
    {
        return BackupRun::query()->with('plan')->where('trigger', BackupRun::TIMER);
    }

    /** @return array{key: string, name: string, url: string, at: ?CarbonInterface, status: string, started: ?CarbonInterface, limit: ?int} */
    private function job(AgentJob $job): array
    {
        return [
            'key' => "job-{$job->id}",
            'name' => $job->title(),
            'url' => AgentJobResource::getUrl('view', ['record' => $job]),
            'at' => $job->finished_at,
            'status' => $job->status,
            'started' => $job->status === AgentJob::RUNNING ? $job->started_at : null,
            'limit' => $job->runtime_max_seconds,
        ];
    }

    /** @return array{key: string, name: string, url: string, at: ?CarbonInterface, status: string, started: ?CarbonInterface, limit: ?int} */
    private function run(BackupRun $run): array
    {
        return [
            'key' => "run-{$run->id}",
            'name' => $this->backupName($run->plan),
            'url' => Backups::getUrl(),
            'at' => $run->finished_at,
            'status' => $run->status,
            'started' => $run->started_at,
            'limit' => BackupRun::MAX_HOURS * 3600,
        ];
    }

    private function backupName(BackupPlan $plan): string
    {
        return __('zimam.jobs.names')['backup.run']." · {$plan->key}";
    }

    /** The time alone today, with "tomorrow" on the next day, and the date on any other, in the panel's zone. */
    public static function when(CarbonInterface $at): string
    {
        $day = DisplayTime::format($at, 'Y-m-d');

        return match ($day) {
            DisplayTime::format(CarbonImmutable::now(), 'Y-m-d') => DisplayTime::format($at, 'H:i'),
            DisplayTime::format(CarbonImmutable::now()->addDay(), 'Y-m-d') => __('zimam.dashboard.time_line.tomorrow', ['time' => DisplayTime::format($at, 'H:i')]),
            default => DisplayTime::format($at, 'j M'),
        };
    }

    /** 6:10, or 1:06:10 from an hour on. */
    public static function duration(int $seconds): string
    {
        return $seconds < 3600
            ? sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60)
            : sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
    }
}
