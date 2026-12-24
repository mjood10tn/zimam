<?php

namespace App\Actions;

use App\Agent\AgentClient;
use App\Agent\Commands\BackupRuns;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Notifications\PanelEvent;
use App\Support\Bytes;
use Carbon\CarbonImmutable;

/**
 * Copies the agent's run records into backup_runs (R05-D9). backup.runs
 * gives the records after a backup id; a record still running changes
 * later, so the poll starts just before the oldest run the panel still
 * has as running, else after the newest it has. An answer holds the oldest
 * records that fit in it, so the poll asks on until there are none left.
 * Records of plans the panel doesn't know are skipped. Each run that
 * finished notifies once.
 */
final class SyncBackupRuns
{
    public function __construct(private readonly Notify $notify) {}

    /**
     * $quiet marks the finished runs notified without telling anyone: after
     * a panel restore (D10), the panel that ran meanwhile told the owner of
     * them already.
     *
     * @return list<BackupRun> the runs that finished since the last sync, not yet notified
     */
    public function run(bool $quiet = false): array
    {
        $plans = BackupPlan::pluck('id', 'key')->all();
        if ($plans === []) {
            return [];
        }
        $running = BackupRun::where('status', BackupRun::RUNNING)->pluck('backup_id', 'id');
        $since = $running->isNotEmpty()
            ? CarbonImmutable::createFromFormat(BackupRun::ID_FORMAT, $running->min(), 'UTC')->subSecond()->format(BackupRun::ID_FORMAT)
            : BackupRun::max('backup_id');

        $finished = [];
        $seen = [];
        while (($records = app(AgentClient::class)->call(new BackupRuns(since: $since))->data['runs'] ?? []) !== []) {
            // Each answer is saved and told before the next question, which can fail.
            array_push($finished, ...$this->save($records, $plans, $quiet, $seen));
            $last = max(array_column($records, 'backup'));
            if ($since !== null && strcmp($last, $since) <= 0) {
                break;
            }
            $since = $last;
        }
        // The server keeps no record of these any more, so nothing will ever
        // finish them, and the poll would start before them every minute. The
        // parts they had were uploads of an unfinished run. If the backup is
        // whole after all, the plan's list brings it back (SyncBackupList).
        BackupRun::whereKey($running->keys()->diff($seen)->all())->where('status', BackupRun::RUNNING)->update([
            'status' => BackupRun::FAILED,
            'error' => __('zimam.backups.runs.lost'),
            'parts' => [],
            'size_bytes' => 0,
            'finished_at' => now(),
            'notified_at' => now(),
        ]);

        return $finished;
    }

    /**
     * Saves one answer's records and notifies the runs that finished.
     *
     * @param  list<array<string, mixed>>  $records
     * @param  array<string, int>  $plans  plan ids by key
     * @param  list<int>  $seen  the rows the agent has a record of, added to
     * @return list<BackupRun> the runs that finished since the last sync
     */
    private function save(array $records, array $plans, bool $quiet, array &$seen): array
    {
        $finished = [];
        foreach ($records as $record) {
            if (! isset($plans[$record['plan']])) {
                continue;
            }
            $run = BackupRun::firstOrNew(['backup_plan_id' => $plans[$record['plan']], 'backup_id' => $record['backup']]);
            $wasFinished = $run->exists && $run->status !== BackupRun::RUNNING;
            $run->fill([
                'trigger' => $record['trigger'],
                'status' => $record['status'],
                'parts' => $record['parts'],
                'size_bytes' => array_sum(array_column($record['parts'], 'bytes')),
                'error' => $record['error'] ?? null,
                'started_at' => CarbonImmutable::parse($record['started_at']),
                'finished_at' => isset($record['finished_at']) ? CarbonImmutable::parse($record['finished_at']) : null,
            ])->save();
            $seen[] = $run->id;
            if (! $wasFinished && $run->status !== BackupRun::RUNNING && $run->notified_at === null) {
                $finished[] = $run;
            }
        }
        foreach ($finished as $run) {
            if ($quiet) {
                $run->update(['notified_at' => now()]);

                continue;
            }
            $this->notify->event("backup:{$run->backup_plan_id}:{$run->backup_id}", new PanelEvent(
                'backup',
                __("zimam.notify.events.backup_{$run->status}.title", ['plan' => $run->plan->key]),
                __("zimam.notify.events.backup_{$run->status}.body", ['backup' => $run->backup_id, 'size' => Bytes::format($run->size_bytes), 'error' => (string) $run->error]),
            ));
            $run->update(['notified_at' => now()]);
        }

        return $finished;
    }
}
