<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The latest result of one security check (§7.6, §9.7), upserted by each run. */
class SecurityFinding extends Model
{
    public const PASS = 'pass';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    public const INCONCLUSIVE = 'inconclusive';

    /** §9.7's checks, in its order. */
    public const SITE_CHECKS = ['dotfiles_blocked', 'config_matches_template', 'no_world_writable_files', 'php_version_supported', 'pool_runs_as_site_user', 'home_permissions', 'certificate_valid', 'https_redirect'];

    public const SERVER_CHECKS = ['firewall_active', 'ssh_password_login', 'ssh_root_login', 'fail2ban_active', 'cloudflare_ranges_fresh', 'security_updates_pending', 'automatic_security_updates', 'reboot_required', 'stock_www_pools_removed', 'agent_socket_permissions'];

    /** The Server security section that fixes a server check (R06-D10), by check. */
    public const FIXED_IN = ['firewall_active' => 'firewall', 'ssh_password_login' => 'ssh', 'ssh_root_login' => 'ssh', 'fail2ban_active' => 'fail2ban', 'cloudflare_ranges_fresh' => 'cloudflare', 'automatic_security_updates' => 'updates', 'security_updates_pending' => 'updates', 'reboot_required' => 'updates'];

    protected $fillable = ['scope', 'site_id', 'check', 'status', 'detail', 'checked_at'];

    protected function casts(): array
    {
        return ['checked_at' => 'immutable_datetime'];
    }

    /**
     * In the order the checks are listed, not the order they were stored.
     *
     * @param  Collection<int, self>  $findings
     * @param  list<string>  $checks  SITE_CHECKS or SERVER_CHECKS
     * @return Collection<int, self>
     */
    public static function inOrder(Collection $findings, array $checks): Collection
    {
        return $findings->sortBy(fn (self $f): int => (int) array_search($f->check, $checks, true))->values();
    }

    /** What the last check said of Cloudflare's address ranges. */
    public static function cloudflareRanges(): ?string
    {
        return self::query()->where('scope', 'server')->where('check', 'cloudflare_ranges_fresh')->value('detail');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
