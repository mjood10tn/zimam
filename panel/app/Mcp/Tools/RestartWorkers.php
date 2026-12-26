<?php

namespace App\Mcp\Tools;

use App\Actions\SubmitAgentCommand;
use App\Agent\Commands\SiteWorkersRestart;
use App\Models\AiConnection;
use App\Models\Site;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The Workers tab's Restart, of one worker or all. */
final class RestartWorkers extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return [...$this->siteSchema($schema), 'worker' => $schema->string()->description(__('zimam.ai.tools.restart_workers.worker'))];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'worker' => ['string']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        return $this->onSite($input['site'], function (Site $site) use ($input): array {
            $this->needsIdle($site);
            if (! $site->runsPhp()) {
                $this->refuse('site', 'no_php');
            }
            if (! $site->workers()->exists()) {
                $this->refuse('site', 'no_workers');
            }
            $worker = $input['worker'] ?? null;
            if ($worker !== null && ! $site->workers()->where('worker_id', $worker)->exists()) {
                $this->refuse('worker', 'unknown_worker');
            }
            $this->needsAgent();

            return $this->started(app(SubmitAgentCommand::class)->run(new SiteWorkersRestart($site->name, $worker), $site));
        });
    }
}
