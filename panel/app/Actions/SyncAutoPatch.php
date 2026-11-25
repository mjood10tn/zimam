<?php

namespace App\Actions;

use App\Agent\AgentClient;
use App\Agent\Commands\ZimamUpdates;
use App\Agent\Commands\ZimamUpgrade as ZimamUpgradeCommand;
use App\Jobs\TrackAgentJob;
use App\Models\AgentJob;
use App\Models\ZimamUpgrade;
use Illuminate\Support\Facades\DB;

/**
 * An automatic patch (R07-D10) is a zimam.upgrade job maintenance submitted,
 * which the panel never asked for: this records it in the history once,
 * with a job row the panel tracks like its own, so its outcome reaches the
 * history and a failure is told (Notify).
 */
final class SyncAutoPatch
{
    public function __construct(private readonly AgentClient $agent) {}

    public function run(): void
    {
        $last = $this->agent->call(new ZimamUpdates)->data['last_auto_patch'] ?? null;
        if (! is_array($last) || AgentJob::where('agent_job_id', $last['job'])->exists()) {
            return;
        }
        $job = DB::transaction(function () use ($last): AgentJob {
            $upgrade = ZimamUpgrade::create([
                'from_version' => $last['from'], 'to_version' => $last['to'], 'trigger' => ZimamUpgrade::AUTO,
                'status' => ZimamUpgrade::RUNNING, 'started_at' => $last['started_at'] ?? now(),
            ]);
            $command = new ZimamUpgradeCommand($last['to']);
            $job = new AgentJob([
                'agent_job_id' => $last['job'],
                'command' => $command->name(),
                'status' => AgentJob::QUEUED,
                'runtime_max_seconds' => $command->runtimeMaxSeconds(),
                'queued_at' => now(),
                'params' => $command->params(),
            ]);
            $job->related()->associate($upgrade);
            $job->save();
            $upgrade->update(['agent_job_id' => $job->id]);

            return $job;
        });
        TrackAgentJob::dispatch($job);
    }
}
