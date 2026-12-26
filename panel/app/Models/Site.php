<?php

namespace App\Models;

use App\Agent\Commands\SiteProvision;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** A site (§7.6, §9). Its files and config live on the server; the agent keeps its own state file (D15). */
class Site extends Model
{
    public const PROVISIONING = 'provisioning';

    public const ACTIVE = 'active';

    public const FAILED = 'failed';

    public const DELETING = 'deleting';

    public const STATIC = 'static';

    public const PHP = 'php';

    /** A PHP site with a shared .env and storage/ (R02-D8). */
    public const LARAVEL = 'laravel';

    /** The types a site can be created as. */
    public const TYPES = [self::PHP, self::LARAVEL, self::STATIC];

    /** §5.4's site name, anchored with \z (global rule 14). */
    /** A site name's shape without anchors, for a route constraint. */
    public const NAME_SHAPE = '[a-z][a-z0-9-]{0,22}[a-z0-9]';

    public const NAME_PATTERN = '/^'.self::NAME_SHAPE.'\z/';

    public const RESERVED_NAMES = ['zimam', 'panel', 'default', 'acme'];

    /** contract.MaxSiteAliases */
    public const MAX_ALIASES = 20;

    /** The column's default, so a site created in this request already has it. */
    protected $attributes = ['redirect_aliases' => true];

    protected $fillable = ['name', 'type', 'php_version', 'status', 'web_directory', 'template_version', 'last_error', 'scheduler_enabled', 'redirect_aliases', 'ai_setup_connection_id'];

    protected function casts(): array
    {
        return ['template_version' => 'integer', 'scheduler_enabled' => 'boolean', 'redirect_aliases' => 'boolean', 'ai_setup_connection_id' => 'integer'];
    }

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    public function primaryDomain(): HasOne
    {
        return $this->hasOne(Domain::class)->where('is_primary', true);
    }

    /** The site's extra domains (v0.9.0). */
    public function aliases(): HasMany
    {
        return $this->hasMany(Domain::class)->where('is_primary', false);
    }

    /** @return list<string> the extra domains, sorted as the agent sorts them */
    public function aliasNames(): array
    {
        $names = $this->aliases()->pluck('hostname')->all();
        sort($names, SORT_STRING);

        return $names;
    }

    /** Whether the site has a PHP version and pool: PHP and Laravel sites. */
    public function runsPhp(): bool
    {
        return in_array($this->type, [self::PHP, self::LARAVEL], true);
    }

    /** Whether the site is a Laravel app, with Laravel's log in its shared storage (R02-D8). */
    public function isLaravel(): bool
    {
        return $this->type === self::LARAVEL;
    }

    /** The GitHub repository the site deploys from (R02-D4). */
    public function repository(): HasOne
    {
        return $this->hasOne(SiteRepository::class);
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }

    /** The site's MySQL databases, as the agent last listed them. */
    public function databases(): HasMany
    {
        return $this->hasMany(Database::class);
    }

    /** The backup plans that back up the site's files (v0.5.0). */
    public function backupPlans(): BelongsToMany
    {
        return $this->belongsToMany(BackupPlan::class);
    }

    /** The site's service users: MySQL's now, Valkey's next. */
    public function credentials(): HasMany
    {
        return $this->hasMany(SiteCredential::class);
    }

    public function securitySettings(): HasOne
    {
        return $this->hasOne(SiteSecuritySetting::class);
    }

    /** The jobs whose outcome updates this site. */
    public function jobs(): MorphMany
    {
        return $this->morphMany(AgentJob::class, 'related');
    }

    /** The site.provision that creates this site, or retries it. */
    public function provisionCommand(): SiteProvision
    {
        return new SiteProvision($this->name, $this->primaryDomain->hostname, $this->type, $this->runsPhp() ? $this->php_version : null, $this->aliasNames(), $this->redirect_aliases);
    }

    /**
     * Whether the agent began to delete the site and didn't finish. Only
     * Delete can go on from there: site.provision would set it up again. A
     * delete the agent never had, cancelled or given up while it waited,
     * left the site whole.
     */
    public function deleteFailed(): bool
    {
        return $this->status === self::FAILED
            && $this->jobs()->whereIn('command', ['site.provision', 'site.destroy'])->whereNotNull('agent_job_id')->latest('id')->value('command') === 'site.destroy';
    }

    /** The password-protection users (§9.6), as bcrypt hashes. */
    public function basicAuthUsers(): HasMany
    {
        return $this->hasMany(SiteBasicAuthUser::class);
    }

    /** The latest result of each of the site's security checks (§9.7). */
    public function securityFindings(): HasMany
    {
        return $this->hasMany(SecurityFinding::class);
    }

    /** The site's queue workers, as last saved from the Workers tab. */
    public function workers(): HasMany
    {
        return $this->hasMany(SiteWorker::class);
    }

    /** The site's cron jobs, as last saved from the Schedule tab. */
    public function cronJobs(): HasMany
    {
        return $this->hasMany(SiteCronJob::class);
    }

    public function certificate(): HasOne
    {
        return $this->hasOne(Certificate::class);
    }

    /**
     * Whether a job on this site, or on its certificate, has yet to end:
     * the agent runs one per site at a time.
     */
    public function hasUnfinishedJob(): bool
    {
        return AgentJob::query()->ofSite($this)->whereNotIn('status', AgentJob::FINISHED)->exists();
    }

    /**
     * The site's log sources (§11.1): the three every site has, Laravel's log
     * for a Laravel site (R02-D8), the cron log, and the workers' journal for
     * a site that runs PHP (v0.4.0).
     *
     * @return list<string>
     */
    public function logSources(): array
    {
        return [
            'site.nginx-access', 'site.nginx-error', 'site.php-error',
            ...($this->isLaravel() ? ['site.laravel'] : []),
            // A static site may have cron jobs, so it has the log too.
            'site.cron',
            ...($this->runsPhp() ? ['site.workers'] : []),
        ];
    }

    /**
     * Why the site can't take a job now, in words that match its state, or
     * null when it can: it is active and none of its jobs is unfinished.
     */
    public function jobBlocker(): ?string
    {
        return match (true) {
            $this->status !== self::ACTIVE => __("zimam.sites.not_ready.{$this->status}"),
            $this->hasUnfinishedJob() => __('zimam.sites.busy'),
            default => null,
        };
    }

    public function canTakeJob(): bool
    {
        return $this->jobBlocker() === null;
    }

    /** The address the site answers on: HTTPS once its certificate is issued. */
    public function url(): string
    {
        $scheme = $this->certificate?->status === Certificate::ISSUED ? 'https' : 'http';

        return $scheme.'://'.$this->primaryDomain?->hostname;
    }
}
