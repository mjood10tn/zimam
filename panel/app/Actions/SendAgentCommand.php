<?php

namespace App\Actions;

use App\Agent\AgentClient;
use App\Agent\AgentCommand;
use App\Agent\AgentJob as Accepted;
use App\Agent\Commands\AgentVersion;
use App\Agent\Commands\SiteDeploy;
use App\Agent\Exceptions\AgentBusy;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentException;
use App\Github\GithubError;
use App\Github\RepositoryAccess;
use App\Models\AgentJob;
use App\Models\SiteRepository;

/**
 * Sends a job command, the one place that gives a command an access token. A
 * deploy of a site that uses the GitHub connection gets a new one right before
 * every send. Only the copy that is sent has it: what the caller queues doesn't.
 */
final class SendAgentCommand
{
    /** The first agent that knows the GitHub fields. */
    private const MIN_AGENT = '1.2.0';

    public function __construct(private readonly AgentClient $agent, private readonly RepositoryAccess $access) {}

    /**
     * @param  ?AgentJob  $waiting  the job this is a retry of
     * @return ?Accepted null when $waiting ended while GitHub was asked: nothing was sent
     *
     * @throws GithubError when GitHub gave no token, and waiting can help
     */
    public function run(AgentCommand $command, ?AgentJob $waiting = null): ?Accepted
    {
        $repository = $command instanceof SiteDeploy
            ? SiteRepository::whereRelation('site', 'name', $command->site)->first()
            : null;
        // While the server connects the repository, the row may still say how the site deployed before, and
        // the server would refuse a deploy that fits it. A push must not be lost over that: it waits.
        if ($repository?->site->jobs()->where('command', 'site.repo')->whereNotIn('status', AgentJob::FINISHED)->exists()) {
            throw new AgentBusy(__('zimam.sites.busy'));
        }
        // Read now, not when the deploy was queued: the site may have another repository since.
        if ($repository === null || ! $repository->usesGithub() || ! $repository->isConnected()) {
            return $this->agent->submit($command);
        }
        $this->checkAgent();
        $access = $this->access->token($repository->github_account_id, $repository->github_repository_id, $repository->repository);
        $send = false;
        try {
            $send = ! $waiting?->refresh()->isFinished();
        } finally {
            // Also when the job can't be read: nothing else would give the token back.
            if (! $send) {
                $this->access->revoke($access['token']);
            }
        }
        if (! $send) {
            return null;
        }
        try {
            return $this->agent->submit($command->withAccess($access));
        } catch (AgentException $e) {
            // Without a clear answer the agent may have the token and use it: then it expires by itself.
            if (! $e->outcomeUnknown()) {
                $this->access->revoke($access['token']);
            }

            throw $e;
        }
    }

    /** An older agent refuses the GitHub fields. So this is asked before anything is asked of GitHub. */
    public function checkAgent(): void
    {
        $version = $this->agent->call(new AgentVersion)->data['version'] ?? null;
        // A development build is 0.0.0-something; any other suffix is a preview of the release it names.
        $release = is_string($version) ? explode('-', $version, 2) : [''];
        if (($release[0] !== '0.0.0' || ! isset($release[1])) && version_compare($release[0], self::MIN_AGENT, '<')) {
            throw new AgentConflict(__('zimam.github.access.old_agent'));
        }
    }
}
