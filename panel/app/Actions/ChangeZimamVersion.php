<?php

namespace App\Actions;

use App\Agent\AgentCommand;
use App\Agent\Commands\ZimamRollback;
use App\Agent\Commands\ZimamUpgrade as ZimamUpgradeCommand;
use App\Agent\Exceptions\AgentException;
use App\Models\AgentJob;
use App\Models\ZimamUpgrade;
use Filament\Support\Exceptions\Halt;

/**
 * Records the upgrade or rollback in the history, then submits its job; a
 * refusal removes the record. The caller checks ZimamUpgrade::running() and
 * that the version is offered.
 */
final class ChangeZimamVersion
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    /** @param array<string, mixed>|null $releases zimam.updates as the caller has it; null asks the agent */
    public function upgrade(string $version, ?array $releases = null): AgentJob
    {
        $releases ??= ZimamUpgrade::releases();

        return $this->start(new ZimamUpgradeCommand($version), (string) ($releases['installed'] ?? ''), $version);
    }

    /** @param array<string, mixed>|null $releases as in upgrade() */
    public function rollback(?array $releases = null): AgentJob
    {
        $releases ??= ZimamUpgrade::releases();

        return $this->start(new ZimamRollback, (string) ($releases['installed'] ?? ''), (string) ($releases['previous'] ?? ''));
    }

    private function start(AgentCommand $command, string $from, string $to): AgentJob
    {
        $upgrade = ZimamUpgrade::create([
            'from_version' => $from, 'to_version' => $to,
            'trigger' => ZimamUpgrade::PANEL, 'status' => ZimamUpgrade::RUNNING, 'started_at' => now(),
        ]);
        try {
            $job = $this->submit->run($command, $upgrade);
        } catch (AgentException|Halt $e) {
            $upgrade->delete();

            throw $e;
        }
        $upgrade->update(['agent_job_id' => $job->id]);

        return $job;
    }
}
