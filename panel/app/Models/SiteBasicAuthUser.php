<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** One password-protection user of a site (§7.6, §9.6): a username and its bcrypt hash. */
class SiteBasicAuthUser extends Model
{
    /** Usernames as the agent takes them (§5.4): no colon or newline can reach htpasswd. */
    public const USERNAME_PATTERN = '/^[A-Za-z0-9._-]{1,32}\z/';

    /** At most this many users per site (§5.4). */
    public const MAX_USERS = 20;

    /** password_hash()'s cost: $2y$12$, inside the agent's 10–14. */
    public const BCRYPT_COST = 12;

    protected $fillable = ['username', 'password_hash'];

    protected $hidden = ['password_hash'];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Keeps the users a site.security job sends until its outcome: the job's
     * params hold the hashes redacted, and the users are stored only once
     * the agent has written them (R07-D15).
     *
     * @param  list<array{username: string, password_hash: string}>  $users
     */
    public static function holdForJob(AgentJob $job, array $users): void
    {
        Cache::put(self::heldKey($job), $users, now()->addDay());
    }

    /** Replaces the site's users with the ones held for $job, which succeeded, and forgets them either way. */
    public static function storeHeld(AgentJob $job, Site $site, bool $succeeded): void
    {
        $users = Cache::pull(self::heldKey($job));
        if (! $succeeded || ! is_array($users)) {
            return;
        }
        self::replaceFor($site, $users);
    }

    /**
     * Replaces the site's users with $users.
     *
     * @param  list<array{username: string, password_hash: string}>  $users
     */
    public static function replaceFor(Site $site, array $users): void
    {
        DB::transaction(function () use ($site, $users): void {
            $site->basicAuthUsers()->delete();
            $site->basicAuthUsers()->createMany($users);
        });
    }

    private static function heldKey(AgentJob $job): string
    {
        return 'site-security-users:'.$job->getKey();
    }
}
