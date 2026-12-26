<?php

namespace App\Mcp\Tools;

use App\Actions\RunSecurityChecks as Checks;
use App\Models\AgentJob;
use App\Models\AiConnection;

/** The Security checks page's button. */
final class RunSecurityChecks extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        return $this->alone('checks', function (): array {
            // Each run is a job per site, and a site with one takes no other work.
            $running = AgentJob::where('command', 'security.check')->whereNotIn('status', AgentJob::FINISHED)->latest('id')->value('id');
            if ($running !== null) {
                $this->refuse('job', 'checks_running', ['job' => $running]);
            }
            $this->needsAgent();

            return $this->started(app(Checks::class)->run());
        });
    }
}
