<?php

namespace App\Actions;

use App\Agent\AgentClient;
use App\Agent\Commands\ZimamUpdates;
use App\Agent\Commands\ZimamUpgrade as ZimamUpgradeCommand;
use App\Jobs\TrackAgentJob;
use App\Models\AgentJob;
use App\Models\ZimamUpgrade;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * An automatic patch (R07-D10) is a zimam.upgrade job maintenance submitted,
 * which the panel never asked for: this records it in the history once,
 * with a job row the panel tracks like its own, so its outcome reaches the
 * history and a failure is told (Notify).
 *
 * An upgrade over SSH or by the installer submits no job: it is listed from
 * what the server says is installed and was before.
 */
final class SyncAutoPatch
{
    /** The versions the last run saw and didn't list yet, and since when. */
    private const SEEN = 'zimam.outside_upgrade';

    /** Longer than a new release can take to pass its health check or be swapped back. */
    private const SETTLE_MINUTES = 30;

    public function __construct(private readonly AgentClient $agent) {}

    public function run(): void
    {
        $releases = $this->agent->call(new ZimamUpdates)->data;
        $seen = Cache::pull(self::SEEN);
        $last = $releases['last_auto_patch'] ?? null;
        if (is_array($last) && ! $this->recorded($last)) {
            $this->recordPatch($last);

            return;
        }
        $this->recordOutside($releases, $seen);
    }

    /**
     * Whether the history has this patch. The history outlives the job's row, and
     * the server names its last patch until the next one: a patch recorded since
     * it started is this one.
     *
     * @param  array<string, mixed>  $last  zimam.updates' last_auto_patch
     */
    private function recorded(array $last): bool
    {
        return AgentJob::where('agent_job_id', $last['job'])->exists()
            || (isset($last['started_at']) && ZimamUpgrade::where('trigger', ZimamUpgrade::AUTO)->where('created_at', '>=', CarbonImmutable::parse($last['started_at'])->utc())->exists());
    }

    /** @param array<string, mixed> $last zimam.updates' last_auto_patch */
    private function recordPatch(array $last): void
    {
        // A restored panel can meet an old patch whose job the server has already
        // deleted: tracking that would call it failed, so it is only listed.
        $started = CarbonImmutable::parse($last['started_at'] ?? now())->utc();
        if (($last['status'] ?? null) === AgentJob::SUCCEEDED && $started->isBefore(now()->subDay())) {
            ZimamUpgrade::create([
                'from_version' => $last['from'], 'to_version' => $last['to'], 'trigger' => ZimamUpgrade::AUTO,
                'status' => ZimamUpgrade::SUCCEEDED, 'started_at' => $started, 'finished_at' => $started,
            ]);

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

    /**
     * @param  array<string, mixed>  $releases  zimam.updates
     * @param  array{versions: array{string, string}, since: int}|null  $seen
     */
    private function recordOutside(array $releases, ?array $seen): void
    {
        // Null on a server never upgraded, and after a rollback.
        $from = $releases['previous'] ?? null;
        if ($from === null || ZimamUpgrade::running() !== null) {
            return;
        }
        $to = $releases['installed'];
        // Listed already, or the panel's own attempt that left this release installed.
        $newest = ZimamUpgrade::latest('id')->first();
        if ($newest?->to_version === $to || ($newest?->status === ZimamUpgrade::FAILED && $newest->from_version === $to)) {
            return;
        }
        // A new release records itself before its health check, which can still
        // swap back: only what lasts longer than that can take is listed.
        $since = ($seen['versions'] ?? null) === [$from, $to] ? $seen['since'] : now()->getTimestamp();
        if (now()->getTimestamp() - $since < self::SETTLE_MINUTES * 60) {
            Cache::forever(self::SEEN, ['versions' => [$from, $to], 'since' => $since]);

            return;
        }
        ZimamUpgrade::create([
            'from_version' => $from, 'to_version' => $to, 'trigger' => ZimamUpgrade::OUTSIDE,
            'status' => ZimamUpgrade::SUCCEEDED, 'started_at' => now(), 'finished_at' => now(),
        ]);
    }
}
