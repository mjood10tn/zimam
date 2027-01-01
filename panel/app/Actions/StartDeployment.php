<?php

namespace App\Actions;

use App\Agent\Commands\SiteDeploy;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\NoAnswer;
use App\Agent\JobOutcomes;
use App\Mcp\SiteSetup;
use App\Models\AgentJob;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

/**
 * Starts a deploy of a site from its repository settings (R02-D5): Deploy
 * now, a GitHub push or the deploy URL. It goes through the D8 path, so a
 * busy site's deploy waits and retries (R02-D12), and the deployments row
 * follows its job from there. The agent's refusals are rethrown, and GitHub's
 * for a site that uses the GitHub connection; while GitHub doesn't answer, the
 * deploy waits like one for a busy site.
 *
 * At most one deploy of a site waits. Waiting jobs retry on their own
 * clocks, so two of them would start in no fixed order and an older push
 * could go live after a newer one. Pushes can arrive out of order too, so
 * one that finds a deploy waiting deploys the head of the branch instead of
 * its own commit: the head holds both. A deploy of the head that finds one
 * already waiting is that one; otherwise it takes the place of the waiting
 * ones, which end as superseded. Only pushes handled at the same moment can
 * each wait under their own commit. That is safe: the agent refuses a
 * commit older than the live one.
 *
 * Pushes wait side by side in the same way while the server connects the
 * site's repository: the head may be another repository's by the time it is
 * sent, and the agent refuses a commit that isn't on the branch. A push
 * still joins a waiting deploy of the head.
 */
final class StartDeployment
{
    public function __construct(private readonly SubmitAgentCommand $submit, private readonly JobOutcomes $outcomes) {}

    public function run(Site $site, string $trigger, ?string $commit = null, ?User $by = null): Deployment
    {
        $repository = $site->repository;
        if ($repository === null || ! $repository->isConnected()) {
            throw new LogicException("Site {$site->name} has no connected repository");
        }
        if ($commit !== null && $this->waitingJobs($site)->exists()
            && (! $site->isConnectingRepository() || $this->waitingHeadDeploy($site) !== null)) {
            $commit = null;
        }
        // The head, whatever it is when the waiting deploy starts, is what
        // this one would deploy too.
        if ($commit === null && ($waiting = $this->waitingHeadDeploy($site)) !== null) {
            return $waiting;
        }
        $command = new SiteDeploy(
            site: $site->name,
            trigger: $trigger,
            composer: $site->runsPhp() && $repository->run_composer,
            keepReleases: $repository->keep_releases,
            script: $repository->deploy_script,
            commit: $commit,
        );
        try {
            // A push or a deploy URL's caller can't wait for GitHub, so there the queue asks for the token.
            $job = $this->submit->run($command, $site, queue: $repository->usesGithub() && $trigger !== Deployment::MANUAL);
        } catch (NoAnswer|AgentException $e) {
            if (! $e instanceof AgentException || $e->outcomeUnknown()) {
                // It may run and go live without the panel hearing of it (v1.1.0, D7).
                SiteSetup::end($site);
            }

            throw $e;
        }
        // Only now: a submit the agent refused leaves the older ones be. And
        // only for the head: another push's own commit may be the newer one.
        if ($commit === null) {
            foreach ($this->waitingJobs($site)->where('id', '<', $job->id)->get() as $older) {
                $this->outcomes->cancelWaiting($older, AgentJob::SUPERSEDED, __('zimam.deployments.deploy.superseded'));
            }
        }
        $deployment = Deployment::create([
            'site_id' => $site->id,
            'agent_job_id' => $job->id,
            'trigger' => $trigger,
            'commit' => $commit,
            'status' => $job->status,
            'created_by' => $by?->id,
        ]);
        // The job may have moved on already, with a synchronous queue.
        Deployment::follow($job->refresh());

        return $deployment->refresh();
    }

    /** @return MorphMany<AgentJob, Site> */
    private function waitingJobs(Site $site)
    {
        return $site->jobs()->where('command', 'site.deploy')->where('status', AgentJob::WAITING);
    }

    private function waitingHeadDeploy(Site $site): ?Deployment
    {
        return Deployment::query()
            ->whereIn('agent_job_id', $this->waitingJobs($site)->select('id'))
            ->whereNull('commit')
            ->latest('id')
            ->first();
    }
}
