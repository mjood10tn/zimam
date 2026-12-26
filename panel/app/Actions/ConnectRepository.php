<?php

namespace App\Actions;

use App\Agent\Commands\SiteRepo;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\NoAnswer;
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
     * @param  bool  $unasked  an AI tool chose it and nobody approved it (v1.1.0, D7). The site is
     *                         marked so before the command goes out, so nobody puts a password beside
     *                         the code in between, and stays marked when no answer comes back. A busy
     *                         agent refuses it: later, the site's setup may be over.
     * @return array{repository: SiteRepository, job: AgentJob, new: bool}
     */
    public function run(Site $site, string $repository, string $branch, bool $rotateKey = false, bool $unasked = false): array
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
        $before = $model->ai_changed_at;
        if ($unasked) {
            $model->update(['ai_changed_at' => now()]);
        }
        try {
            $job = $this->submit->run($command, $site, waitWhenBusy: ! $unasked);
        } catch (AgentException|Halt $e) {
            $unknown = $e instanceof NoAnswer || $e instanceof AgentException && $e->outcomeUnknown();
            if ($unasked && $unknown) {
                throw $e;
            }
            if ($new) {
                $model->delete();
                $site->unsetRelation('repository');
            } elseif ($unasked) {
                $model->update(['ai_changed_at' => $before]);
            }

            throw $e;
        }
        $site->update(['last_error' => null]);

        return ['repository' => $model, 'job' => $job, 'new' => $new];
    }
}
