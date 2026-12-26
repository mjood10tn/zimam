<?php

namespace App\Actions;

use App\Agent\Commands\UpdatesInstall;
use App\Agent\Exceptions\AgentException;
use App\Models\AgentJob;
use App\Models\OsUpdateRun;
use Filament\Support\Exceptions\Halt;

/** Records the run, then submits updates.install; a refusal removes the record. */
final class InstallOsUpdates
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    /** @param string $scope one of OsUpdateRun::SCOPES */
    public function run(string $scope): AgentJob
    {
        $run = OsUpdateRun::create(['scope' => $scope, 'status' => OsUpdateRun::RUNNING, 'started_at' => now()]);
        try {
            $job = $this->submit->run(new UpdatesInstall($scope), $run);
        } catch (AgentException|Halt $e) {
            $run->delete();

            throw $e;
        }
        $run->update(['agent_job_id' => $job->id]);

        return $job;
    }
}
