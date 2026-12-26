<?php

namespace App\Actions;

use App\Console\Commands\RunSecurityChecks as Checks;
use App\Models\AgentJob;
use App\Models\Site;

/**
 * Submits the server's checks and every active site's; the outcomes store the
 * findings. The first refusal ends it, with the jobs sent before it kept.
 */
final class RunSecurityChecks
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    /** @return AgentJob the server checks' job, the first one sent */
    public function run(): AgentJob
    {
        $jobs = [];
        foreach (Checks::commands() as $command) {
            $jobs[] = $this->submit->run($command, $command->site === null ? null : Site::query()->where('name', $command->site)->first());
        }

        return $jobs[0];
    }
}
