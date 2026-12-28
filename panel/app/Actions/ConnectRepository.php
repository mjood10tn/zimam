<?php

namespace App\Actions;

use App\Agent\Commands\SiteRepo;
use App\Agent\Exceptions\AgentConflict;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\NoAnswer;
use App\Mcp\SiteSetup;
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
     *                         the code in between, and again after it, in case the mark went meanwhile.
     *                         It stays when no answer comes back. A busy agent refuses it: later, the
     *                         site's setup may be over.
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
}
