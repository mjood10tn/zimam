<?php

namespace App\Filament\Widgets;

use App\Agent\AgentHealth;
use App\Agent\MetricsReading;
use App\Agent\ServerStatus;
use App\Models\AgentJob;
use App\Models\Certificate;
use App\Models\Database;
use App\Models\Deployment;
use App\Models\Site;
use Carbon\CarbonImmutable;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;

/** The sites by name, each with its state, certificate, PHP version, last deploy and last check. */
class SitesTable extends Widget
{
    protected static ?bool $isLazyLoaded = false;

    protected string $view = 'filament.widgets.sites-table';

    /** The Dashboard answers whether every site is up, and the Sites page lists them all. */
    private const LIMIT = 20;

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $count = Site::query()->count();
        $status = $count === 0 ? ServerStatus::current() : null;

        return [
            'reachable' => app(AgentHealth::class)->isReachable(),
            'count' => $count,
            'more' => $count > self::LIMIT,
            'sites' => $count === 0 ? [] : $this->sites(),
            // One primary button a screen: the first warning's, when there is one.
            'primary' => $count === 0 && ($status === null || Warnings::inForce($status, MetricsReading::current()) === []),
        ];
    }

    /** @return list<array{site: Site, busy: bool, deployed: ?CarbonImmutable, checked: ?CarbonImmutable}> */
    private function sites(): array
    {
        $busy = $this->busy();

        return Site::query()
            ->with(['primaryDomain', 'certificate'])
            ->withMax(['deployments as deployed_at' => fn (Builder $query) => $query->where('status', Deployment::SUCCEEDED)], 'finished_at')
            ->withMax('securityFindings as security_checked_at', 'checked_at')
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (Site $site): array => [
                'site' => $site,
                'busy' => in_array($site->id, $busy, true),
                'deployed' => $site->deployed_at === null ? null : CarbonImmutable::parse($site->deployed_at),
                'checked' => $site->security_checked_at === null ? null : CarbonImmutable::parse($site->security_checked_at),
            ])
            ->all();
    }

    /** The sites a job works on or waits for, as Site::hasUnfinishedJob() counts them. @return list<int> */
    private function busy(): array
    {
        return AgentJob::query()
            ->whereNotIn('status', AgentJob::FINISHED)
            ->with('related')
            ->get()
            ->map(fn (AgentJob $job): ?int => match (true) {
                $job->related instanceof Site => $job->related->id,
                $job->related instanceof Certificate, $job->related instanceof Database => $job->related->site_id,
                default => null,
            })
            ->filter()
            ->values()
            ->all();
    }
}
