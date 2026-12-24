<?php

namespace App\Actions;

use App\Agent\AgentClient;
use App\Agent\Commands\BackupList;
use App\Agent\Exceptions\AgentException;
use App\Models\BackupPlan;
use App\Models\BackupRun;
use App\Settings\PanelSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Makes a plan's backup_runs match the backups that exist on its
 * destination, so a backup stays restorable from the panel as long as it
 * exists. A run whose backup is gone and which is older than the log
 * retention is deleted. A listed backup without a row is added, never
 * over an existing row, except one of a failed run that left nothing: the
 * server had lost its record, and the list shows that its backup is whole.
 *
 * Nothing changes unless the whole list was read. Two rules keep it away
 * from the minute sync (SyncBackupRuns), which reads records after the
 * newest backup id it has. The caller reads the agent's records first, so
 * every run the agent knew has its row, and a run that starts later has an
 * id from now, which is newer than anything older than a day. So only a
 * backup older than a day is imported: it can't make the minute sync skip
 * a record, and a younger one is left to it (its real record has the
 * trigger, log and notification). A row is deleted only if it existed
 * before the list was asked for, so a backup made meanwhile keeps its row.
 * A running row is never touched. Nothing is deleted when the list is
 * empty: the agent answers an empty list, not an error, for a folder or
 * bucket that is missing (a volume that isn't mounted), and retention keeps
 * at least one backup, so an empty list is never its work. The agent leaves
 * the oldest backups out of a list that doesn't fit in one answer, so a long
 * list says nothing about rows older than its oldest backup.
 */
final class SyncBackupList
{
    /** The agent's answers hold up to 768 KiB of backups, and one backup of the largest plan is under 40 KiB. */
    private const LONG_LIST = 700 * 1024;

    /** @throws AgentException when the list can't be read or is not complete */
    public function run(BackupPlan $plan): void
    {
        $askedAt = now();
        $reply = app(AgentClient::class)->call(new BackupList($plan->key))->data;
        $backups = self::backups($reply);

        $cutoff = now()->utc()->subDay()->format(BackupRun::ID_FORMAT);
        $known = $plan->runs()->whereNot(fn (Builder $q) => $q->leftNothing())->pluck('backup_id')->all();
        foreach ($backups as $backup) {
            if (strcmp($backup['backup'], $cutoff) >= 0 || in_array($backup['backup'], $known, true)) {
                continue;
            }
            if (! BackupPlan::whereKey($plan->id)->exists()) {
                return;
            }
            $plan->runs()->updateOrCreate(['backup_id' => $backup['backup']], [
                'trigger' => BackupRun::UNKNOWN,
                'status' => BackupRun::SUCCEEDED,
                'error' => null,
                'parts' => $backup['parts'],
                'size_bytes' => array_sum(array_column($backup['parts'], 'bytes')),
                'started_at' => CarbonImmutable::parse($backup['started_at']),
                'finished_at' => CarbonImmutable::parse($backup['finished_at']),
                // It finished long ago: nothing to announce.
                'notified_at' => now(),
            ]);
        }

        if ($backups === []) {
            return;
        }
        $before = now()->subDays(app(PanelSettings::class)->logRetentionDays());
        $listed = array_column($backups, 'backup');
        $plan->runs()
            ->when(strlen(json_encode($backups)) > self::LONG_LIST, fn (Builder $q) => $q->where('backup_id', '>', min($listed)))
            ->where('status', '!=', BackupRun::RUNNING)
            ->where('started_at', '<', $before)
            ->where('created_at', '<=', $askedAt)
            ->whereNotIn('backup_id', $listed)
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $reply
     * @return list<array{backup: string, started_at: string, finished_at: string, parts: list<array{part: string, bytes: int, sha256: string}>}>
     */
    private static function backups(array $reply): array
    {
        $list = $reply['backups'] ?? null;
        if (! is_array($list) || ! array_is_list($list)) {
            throw new AgentException('The backup list is not complete.');
        }
        foreach ($list as $b) {
            $ok = is_array($b)
                && is_string($b['backup'] ?? null) && preg_match(BackupRun::ID_PATTERN, $b['backup']) === 1
                && is_string($b['started_at'] ?? null) && is_string($b['finished_at'] ?? null)
                && is_array($b['parts'] ?? null) && array_is_list($b['parts']);
            foreach ($ok ? $b['parts'] : [] as $p) {
                $ok = $ok && is_array($p) && is_string($p['part'] ?? null) && is_int($p['bytes'] ?? null);
            }
            if (! $ok) {
                throw new AgentException('The backup list is not complete.');
            }
        }

        return $list;
    }
}
