<?php

namespace App\Actions;

use App\Agent\Commands\SiteCron;
use App\Agent\Exceptions\AgentConflict;
use App\Models\AgentJob;
use App\Models\Site;
use App\Models\SiteCronJob;
use Illuminate\Support\Collection;

/**
 * Submits $list as the site's whole list of cron jobs (R04-D5). Once the agent
 * has it, the rows become $list, each marked applying, and a job left out is
 * marked removing: its row goes only when the job succeeds, so a failed
 * removal leaves the still-scheduled job on the tab to remove again. The
 * scheduler keeps the state the site has unless $scheduler says otherwise.
 */
final class SaveCronJobs
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    /** @param Collection<int, SiteCronJob> $list */
    public function run(Site $site, Collection $list, ?bool $scheduler = null): AgentJob
    {
        if (($blocker = $site->jobBlocker()) !== null) {
            throw new AgentConflict($blocker);
        }
        $command = new SiteCron($site->name, $scheduler ?? $site->scheduler_enabled, $list->map(fn (SiteCronJob $j): array => $j->spec())->values()->all());
        $job = $this->submit->run($command, $site);
        $site->storeSubmittedList('cronJobs', 'job_id', $list, SiteCronJob::APPLYING, SiteCronJob::REMOVING);

        return $job;
    }
}
