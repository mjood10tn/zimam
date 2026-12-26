<?php

namespace App\Models;

use App\Agent\ServerStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** One PHP version on the server (§7.6, §8), as system.status last reported it. */
class PhpVersion extends Model
{
    public const INSTALLING = 'installing';

    public const INSTALLED = 'installed';

    public const UNINSTALLING = 'uninstalling';

    public const FAILED = 'failed';

    protected $fillable = ['version', 'status', 'is_default', 'is_panel', 'in_use', 'eol_date'];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_panel' => 'boolean',
            'in_use' => 'boolean',
            'eol_date' => 'immutable_date',
        ];
    }

    /** The php.* jobs whose outcome updates this version. */
    public function jobs(): MorphMany
    {
        return $this->morphMany(AgentJob::class, 'related');
    }

    /**
     * What can be installed: the versions the agent lists as supported today
     * (D19), less those installed or being installed or uninstalled. A failed
     * install can be tried again.
     *
     * @return array<string, string> version => the day its security fixes end
     */
    public static function installable(): array
    {
        $status = ServerStatus::current();
        if ($status === null) {
            return [];
        }
        $taken = [
            ...array_column($status->data['php']['installed'], 'version'),
            ...self::whereIn('status', [self::INSTALLED, self::INSTALLING, self::UNINSTALLING])->pluck('version'),
        ];
        $versions = [];
        foreach ($status->data['php']['available'] as $available) {
            if ($available['supported'] && ! in_array($available['version'], $taken, true)) {
                $versions[$available['version']] = $available['security_end'];
            }
        }

        return $versions;
    }

    /**
     * Whether a job or a row is changing the versions: the agent's answer may
     * then be older than what the job saves, so nothing syncs.
     */
    public static function changing(): bool
    {
        return AgentJob::where('command', 'like', 'php.%')->whereNotIn('status', AgentJob::FINISHED)->exists()
            || self::whereIn('status', [self::INSTALLING, self::UNINSTALLING])->exists();
    }

    /** A job for this version is waiting, queued or running, so its outcome will set the status. */
    public function hasUnfinishedJob(): bool
    {
        return $this->jobs()->whereNotIn('status', AgentJob::FINISHED)->exists();
    }

    /** Why this version can't be uninstalled now, or null if it can (§8.4). */
    public function uninstallBlocker(): ?string
    {
        $key = match (true) {
            $this->is_panel => 'panel',
            $this->is_default => 'default',
            $this->in_use => 'in_use',
            $this->status === self::FAILED => 'not_installed',
            $this->status !== self::INSTALLED => 'busy',
            default => null,
        };

        return $key === null ? null : __("zimam.php.uninstall.blocked.{$key}", ['version' => $this->version]);
    }
}
