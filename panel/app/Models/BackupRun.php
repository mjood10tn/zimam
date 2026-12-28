<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One run of a plan, copied from the agent's run record (R05-D9). Once it
 * ended, its parts are the ones its backup holds: every part of the plan
 * for a succeeded run, those that didn't fail for a failed one, none when
 * it left no backup. A failed run from before v0.9.2 can list parts that
 * were deleted; the agent then refuses to restore them.
 *
 * @property list<array{part: string, bytes: int, sha256: string}> $parts
 */
class BackupRun extends Model
{
    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const TIMER = 'timer';

    public const PANEL = 'panel';

    /** A backup found on the destination that has no run record (daily sync). */
    public const UNKNOWN = 'unknown';

    /** R05-D6: the run's UTC start. */
    public const ID_PATTERN = '/^[0-9]{8}T[0-9]{6}Z\z/';

    public const ID_FORMAT = 'Ymd\THis\Z';

    /** The panel's own database part, which the agent doesn't restore (OQ8). */
    public const PANEL_PART = 'panel';

    /** The longest a run may take: TimeoutStartSec of its timer's service, and backup.run's limit. */
    public const MAX_HOURS = 6;

    /** The tail of a run's log the panel shows. */
    public const LOG_BYTES = 64 * 1024;

    protected $fillable = ['backup_plan_id', 'backup_id', 'trigger', 'status', 'size_bytes', 'parts', 'error', 'started_at', 'finished_at', 'notified_at'];

    protected function casts(): array
    {
        return [
            'parts' => 'array',
            'size_bytes' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'notified_at' => 'datetime',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(BackupPlan::class, 'backup_plan_id');
    }

    /** Failed runs that left no backup on the destination. */
    public function scopeLeftNothing(Builder $query): void
    {
        $query->where('status', self::FAILED)->whereJsonLength('parts', 0);
    }

    /**
     * The site a part restores into: a files part's own site; for a database
     * part, the site that owns the database now, or by the longest name
     * prefix when it is gone (the agent decides; R03-D1).
     */
    public static function siteOf(string $part): ?Site
    {
        if (str_starts_with($part, 'files-')) {
            return Site::where('name', substr($part, 6))->first();
        }
        $name = substr($part, 3);
        if (($database = Database::where('name', $name)->first()) !== null) {
            return $database->site;
        }

        return Site::all()
            ->filter(fn (Site $site): bool => str_starts_with($name, Database::prefixFor($site->name)))
            ->sortByDesc(fn (Site $site): int => strlen($site->name))
            ->first();
    }

    /** @return list<string> what can be restored from it now: nothing while it still runs */
    public function restorable(): array
    {
        return $this->status === self::RUNNING ? [] : $this->restorableParts();
    }

    /** Whether the run saved the panel's own database, which panel.restore can put back. */
    public function hasPanelPart(): bool
    {
        return in_array(self::PANEL_PART, array_column($this->parts ?? [], 'part'), true);
    }

    /**
     * The parts the agent can restore: databases and site files.
     *
     * @return list<string>
     */
    public function restorableParts(): array
    {
        return array_values(array_filter(array_column($this->parts, 'part'), fn (string $p): bool => $p !== self::PANEL_PART));
    }

    /**
     * The end of the run's log, /var/log/zimam/backups/<plan>/<id>.log,
     * which the panel's user reads through the zimam-agent group like job
     * logs; null when it is missing (pruned, or under the fake agent). The
     * path is built only from validated ids.
     */
    public function logTail(): ?string
    {
        $plan = $this->plan->key;
        if (! preg_match(BackupDestination::KEY_PATTERN, $plan) || ! preg_match(self::ID_PATTERN, $this->backup_id)) {
            return null;
        }
        $path = config('zimam.backup_logs')."/{$plan}/{$this->backup_id}.log";
        $size = @filesize($path);
        if ($size === false) {
            return null;
        }
        $text = @file_get_contents($path, false, null, max(0, $size - self::LOG_BYTES));

        return $text === false ? null : $text;
    }
}
