<?php

namespace App\Actions;

use App\Agent\Commands\SiteRepo;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentValidationFailed;
use App\Agent\Exceptions\NoAnswer;
use App\Github\GithubError;
use App\Github\GithubErrorKind;
use App\Github\RepositoryAccess;
use App\Mcp\SiteSetup;
use App\Models\AgentJob;
use App\Models\Site;
use App\Models\SiteRepository;
use Filament\Support\Exceptions\Halt;

/**
 * Submits site.repo (R02-D4). A first connect also makes the repository row
 * with its webhook secret and deploy token (R02-D11); a refusal removes that
 * row. The repository, branch and key, or GitHub's ids, are stored by the
 * outcome.
 */
final class ConnectRepository
{
    public function __construct(
        private readonly SubmitAgentCommand $submit,
        private readonly SendAgentCommand $send,
        private readonly RepositoryAccess $access,
    ) {}

    /**
     * Connects the site to a repository of a connected GitHub account, by its
     * id: no key is made. A token of its own proves the access first and gives
     * the repository's name; the deploys make theirs.
     *
     * @param  string  $shown  the name the owner chose, for the messages
     * @param  bool  $switch  as run()'s
     * @return array{repository: SiteRepository, job: AgentJob, new: bool}
     */
    public function fromGithub(Site $site, int $accountId, int $repositoryId, string $shown, string $branch, bool $switch = false): array
    {
        if (($blocker = $site->jobBlocker()) !== null) {
            throw new AgentConflict($blocker);
        }
        if (! SiteRepository::isValidBranch($branch)) {
            throw new AgentConflict(__('zimam.deployments.validation.branch'));
        }
        $this->refuseOtherSource($site->repository, github: true, switch: $switch);
        $this->send->checkAgent();
        try {
            $access = $this->access->token($accountId, $repositoryId, $shown);
        } catch (GithubError $e) {
            throw new AgentConflict($e->kind === GithubErrorKind::RateLimited
                ? RepositoryAccess::waiting($e)
                : __('zimam.github.access.unreachable'));
        }
        $this->access->revoke($access['token']);

        try {
            return $this->run($site, $access['repository'], $branch, github: ['account_id' => $accountId, 'repository_id' => $access['repository_id']], switch: $switch);
        } catch (AgentValidationFailed $e) {
            // The owner typed neither the name nor the ids, so there is no field to show this at.
            throw new AgentConflict(implode("\n", $e->fields()) ?: $e->getMessage());
        }
    }

    /**
     * @param  bool  $unasked  an AI tool chose it and nobody approved it (v1.1.0, D7). The site is
     *                         marked so before the command goes out, so nobody puts a password beside
     *                         the code in between, and again after it, in case the mark went meanwhile.
     *                         It stays when no answer comes back. A busy agent refuses it: later, the
     *                         site's setup may be over.
     * @param  ?array{account_id: int, repository_id: int}  $github  set by fromGithub()
     * @param  bool  $switch  the owner chose to move the site between its deploy key and the GitHub
     *                        connection. The row, and with it the key and the webhook, only changes
     *                        once the server has.
     * @return array{repository: SiteRepository, job: AgentJob, new: bool}
     */
    public function run(Site $site, string $repository, string $branch, bool $rotateKey = false, bool $unasked = false, ?array $github = null, bool $switch = false): array
    {
        if (($blocker = $site->jobBlocker()) !== null) {
            throw new AgentConflict($blocker);
        }
        $model = $site->repository;
        $this->refuseOtherSource($model, github: $github !== null, switch: $switch);
        $new = $model === null;
        $command = new SiteRepo($site->name, $repository, $branch, ! $new && $rotateKey, $github);
        $source = $github === null ? SiteRepository::SOURCE_DEPLOY_KEY : SiteRepository::SOURCE_GITHUB_APP;
        if ($new) {
            $model = SiteRepository::createFor($site, $repository, $branch, $source);
        } elseif (! $model->isConnected()) {
            // What an earlier try that failed left. It was never in use, so it follows this one.
            $model->update(['source' => $source]);
        }
        $before = $model->ai_changed_at;
        $mark = fn () => $unasked && SiteRepository::whereKey($model->id)->update(['ai_changed_at' => now()]);
        $mark();
        try {
            $job = $this->submit->run($command, $site, waitWhenBusy: ! $unasked);
        } catch (AgentException|Halt $e) {
            if ($e instanceof NoAnswer || $e instanceof AgentException && $e->outcomeUnknown()) {
                // The server may have it, and nobody will hear so: no AI tool sets the site up any more.
                SiteSetup::end($site);
                if ($unasked) {
                    $mark();

                    throw $e;
                }
            }
            if ($new) {
                $model->delete();
                $site->unsetRelation('repository');
            } elseif ($unasked) {
                SiteRepository::whereKey($model->id)->update(['ai_changed_at' => $before]);
            }

            throw $e;
        }
        $mark();
        $site->update(['last_error' => null]);

        return ['repository' => $model, 'job' => $job, 'new' => $new];
    }

    /** site.repo without GitHub's ids takes a site off the connection, and with them off its key: never as a side effect. */
    private function refuseOtherSource(?SiteRepository $repository, bool $github, bool $switch): void
    {
        if (! $switch && $repository !== null && $repository->isConnected() && $repository->usesGithub() !== $github) {
            throw new AgentConflict(__('zimam.deployments.repository.'.($github ? 'uses_key' : 'uses_github')));
        }
    }
}
