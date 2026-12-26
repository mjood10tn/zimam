<?php

namespace App\Actions;

use App\Agent\Commands\SiteWorkers;
use App\Agent\Exceptions\AgentConflict;
use App\Models\AgentJob;
use App\Models\Site;
use App\Models\SiteWorker;
use Illuminate\Support\Collection;

/**
 * Submits $list as the site's whole list of queue workers (R04-D3). Once the
 * agent has it, the rows become $list, each marked applying, and a worker left
 * out is marked removing: its row goes only when the job succeeds, so a failed
 * removal leaves the still-running worker on the tab to remove again.
 */
final class SaveWorkers
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    /** @param Collection<int, SiteWorker> $list */
    public function run(Site $site, Collection $list): AgentJob
    {
        if (($blocker = $site->jobBlocker()) !== null) {
            throw new AgentConflict($blocker);
        }
        $job = $this->submit->run(new SiteWorkers($site->name, $list->map(fn (SiteWorker $w): array => $w->spec())->values()->all()), $site);
        $site->storeSubmittedList('workers', 'worker_id', $list, SiteWorker::APPLYING, SiteWorker::REMOVING);

        return $job;
    }
}
