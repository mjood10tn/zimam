<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** One "Install updates now" and what it changed (R06-D13). */
class OsUpdateRun extends Model
{
    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const SCOPES = ['security', 'all'];

    /** How many runs the history shows. */
    public const LISTED = 10;

    protected $fillable = ['agent_job_id', 'scope', 'status', 'upgraded', 'restarted', 'reboot_required', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return ['upgraded' => 'array', 'restarted' => 'array', 'reboot_required' => 'boolean', 'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }

    /** The unfinished updates.install job, if one runs. */
    public static function installing(): ?AgentJob
    {
        return AgentJob::where('command', 'updates.install')->whereNotIn('status', AgentJob::FINISHED)->latest('id')->first();
    }

    /**
     * The services an upgrade of all packages may restart, as installed here (OQ9).
     *
     * @param  array<string, mixed>  $status  system.status's data
     */
    public static function restartingServices(array $status): string
    {
        $services = [__('zimam.server_security.updates.services.nginx'), __('zimam.server_security.updates.services.php')];
        foreach (['mysql', 'valkey'] as $name) {
            if ($status['services'][$name]['installed'] ?? false) {
                $services[] = __("zimam.server_security.updates.services.{$name}");
            }
        }
        if ($status['node']['installed'] ?? false) {
            $services[] = __('zimam.server_security.updates.services.node');
        }

        return implode(', ', $services);
    }

    public function agentJob(): BelongsTo
    {
        return $this->belongsTo(AgentJob::class);
    }

    public function jobs(): MorphMany
    {
        return $this->morphMany(AgentJob::class, 'related');
    }
}
