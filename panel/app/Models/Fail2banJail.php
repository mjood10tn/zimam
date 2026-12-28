<?php

namespace App\Models;

use App\Support\IpEntry;
use Illuminate\Database\Eloquent\Model;

/**
 * One of Zimam's fail2ban jails (R06-D5), as fail2ban.config last applied
 * it. Until then the defaults below are what the form offers. The bounds
 * mirror the agent's JailMaxRetry, JailFindTime and JailBanTime.
 */
class Fail2banJail extends Model
{
    /** The jails the agent renders, in its order, with their defaults (seconds). */
    public const DEFAULTS = [
        'sshd' => ['enabled' => true, 'max_retry' => 5, 'find_time' => 600, 'ban_time' => 3600],
        'zimam-panel' => ['enabled' => true, 'max_retry' => 5, 'find_time' => 600, 'ban_time' => 3600],
        // Optional (R06-D5): off until the owner turns it on.
        'zimam-site-auth' => ['enabled' => false, 'max_retry' => 10, 'find_time' => 600, 'ban_time' => 600],
    ];

    public const MAX_RETRY = 50;

    public const FIND_TIME = [60, 86400];

    public const BAN_TIME = [60, 2592000];

    /** @param list<string> $entries the never-ban list: why it can't be saved, or null */
    public static function ignoreError(array $entries): ?string
    {
        if (count($entries) > IpEntry::MAX_ENTRIES) {
            return __('zimam.server_security.fail2ban.validation.too_many');
        }
        foreach ($entries as $i => $entry) {
            if (($error = IpEntry::error($entry)) !== null) {
                return __('zimam.server_security.fail2ban.validation.ignore', ['line' => $i + 1, 'error' => $error]);
            }
        }

        return null;
    }

    /** fail2ban bans single addresses, never a prefix. */
    public static function isAddress(mixed $value): bool
    {
        return is_string($value) && ! str_contains($value, '/') && IpEntry::error($value) === null;
    }

    protected $fillable = ['name', 'enabled', 'max_retry', 'find_time', 'ban_time'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'max_retry' => 'integer', 'find_time' => 'integer', 'ban_time' => 'integer'];
    }

    /**
     * Every jail's settings, stored or default, by name in the agent's order.
     *
     * @return array<string, array{enabled: bool, max_retry: int, find_time: int, ban_time: int}>
     */
    public static function settings(): array
    {
        $stored = self::query()->get()->keyBy('name');
        $out = [];
        foreach (self::DEFAULTS as $name => $default) {
            $out[$name] = isset($stored[$name]) ? $stored[$name]->only(array_keys($default)) : $default;
        }

        return $out;
    }
}
