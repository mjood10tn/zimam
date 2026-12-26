<?php

namespace App\Actions;

use App\Agent\Commands\SiteRepo;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentException;
use App\Models\AgentJob;
use App\Models\Site;
use App\Models\SiteRepository;
use Filament\Support\Exceptions\Halt;

/**
 * Submits site.repo (R02-D4). A first connect also makes the repository row
 * with its webhook secret and deploy token (R02-D11); a refusal removes that
 * row. The repository, branch and key are stored by the outcome.
 */
final class ConnectRepository
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    /**
     * @param  bool  $waitWhenBusy  false: a busy agent refuses it instead of getting it later
     * @return array{repository: SiteRepository, job: AgentJob, new: bool}
     */
    public function run(Site $site, string $repository, string $branch, bool $rotateKey = false, bool $waitWhenBusy = true): array
    {
        if (($blocker = $site->jobBlocker()) !== null) {
            throw new AgentConflict($blocker);
        }
        $model = $site->repository;
        $new = $model === null;
        $command = new SiteRepo($site->name, $repository, $branch, ! $new && $rotateKey);
        if ($new) {
            $model = SiteRepository::createFor($site, $repository, $branch);
        }
        try {
            $job = $this->submit->run($command, $site, $waitWhenBusy);
        } catch (AgentException|Halt $e) {
            if ($new) {
                $model->delete();
                $site->unsetRelation('repository');
            }

            throw $e;
        }
        $site->update(['last_error' => null]);

        return ['repository' => $model, 'job' => $job, 'new' => $new];
    }
}
