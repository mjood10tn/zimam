<?php

namespace App\Mcp\Tools;

use App\Actions\StartDeployment;
use App\Http\Controllers\Hooks\HookGate;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\Deployment;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The Deployments tab's Deploy now, within the hooks' six deploys a minute per site (D9). */
final class Deploy extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->siteSchema($schema);
    }

    protected function rules(): array
    {
        return $this->siteRules();
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $id = $this->site($input['site'])->id;

        return $this->alone("site:{$id}", function () use ($input): array {
            $site = $this->site($input['site']);
            $repository = $site->repository;
            if ($repository === null || ! $repository->isConnected()) {
                $this->refuse('site', 'needs_repository');
            }
            $this->needsIdle($site);
            $this->needsAgent();
            // Last: only a deploy that is about to start counts.
            if (($wait = app(HookGate::class)->countDeploy($repository)) !== null) {
                $this->refuse('site', 'too_many_deploys', ['seconds' => $wait]);
            }
            $deployment = app(StartDeployment::class)->run($site, Deployment::MANUAL);

            return $this->started(AgentJob::query()->withSubject()->findOrFail($deployment->agent_job_id)) + ['deployment' => $deployment->id];
        });
    }
}
