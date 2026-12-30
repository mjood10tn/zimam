<?php

namespace App\Models;

use App\Agent\AgentClient;
use App\Agent\AgentHealth;
use App\Agent\Commands\ZimamUpdates;
use App\Agent\Exceptions\AgentException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** One upgrade or rollback of Zimam itself (R07-D7, D9) and how it ended. */
class ZimamUpgrade extends Model
{
    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    /** Asked for on the Updates screen. */
    public const PANEL = 'panel';

    /** Started by maintenance's automatic patch (R07-D10). */
    public const AUTO = 'auto';

    /** Over SSH, as the agent names it, or by the installer, found installed: with no job (SyncAutoPatch). */
    public const OUTSIDE = 'outside';

    /** The agent's ReleaseVersion: SemVer 2.0.0's own pattern, at most 64 characters. */
    public const VERSION_PATTERN = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-((?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?(?:\+([0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?\z/';

    protected $fillable = ['from_version', 'to_version', 'trigger', 'agent_job_id', 'status', 'error_message', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }

    public function agentJob(): BelongsTo
    {
        return $this->belongsTo(AgentJob::class);
    }

    public function jobs(): MorphMany
    {
        return $this->morphMany(AgentJob::class, 'related');
    }

    /** How many upgrades the history shows. */
    public const LISTED = 10;

    /** @return array<string, mixed> zimam.updates, or nothing while the agent doesn't answer */
    public static function releases(): array
    {
        try {
            return app(AgentHealth::class)->isReachable() ? app(AgentClient::class)->call(new ZimamUpdates)->data : [];
        } catch (AgentException) {
            return [];
        }
    }

    /** The history's order: a run over SSH can be listed after a newer upgrade from the panel. */
    public function scopeNewestFirst(Builder $query): void
    {
        $query->latest('started_at')->latest('id');
    }

    /** The unfinished upgrade or rollback, if one runs. */
    public static function running(): ?self
    {
        return self::where('status', self::RUNNING)->latest('id')->first();
    }
}
