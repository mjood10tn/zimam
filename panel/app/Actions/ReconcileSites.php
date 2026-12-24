<?php

namespace App\Actions;

use App\Agent\AgentClient;
use App\Agent\Commands\SiteList;
use App\Agent\Exceptions\AgentException;
use App\Models\Certificate;
use App\Models\Database;
use App\Models\Site;
use App\Models\SiteBasicAuthUser;
use App\Models\SiteCredential;
use App\Models\SiteCronJob;
use App\Models\SiteRepository;
use App\Models\SiteWorker;
use App\Support\RestoreConnection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Makes the panel's sites match the server after a restore of the panel's
 * database (D10): the server is the truth for everything the agent keeps.
 * A site only on the server is added, one only in the panel is removed with
 * its children (by the cascades, never by site.destroy), and one in both
 * takes the server's values. Panel-only data, such as the deploy history,
 * stays as restored. It writes rows only and sends no agent command.
 *
 * A site's webhook secret, deploy token and password users don't: a backup
 * must not bring back one the owner has replaced or removed since. The
 * server can't tell which are current, so they come from the panel's
 * database of just before the restore.
 *
 * Nothing changes unless site.list answered: it fails as a whole when the
 * agent can't read one site, and then so does this, so the agent puts the
 * database from before back rather than leave half a reconcile.
 */
final class ReconcileSites
{
    /** States a row passes through while its job runs: the server's state replaces them. */
    private const PASSING = [Site::PROVISIONING, Site::DELETING];

    /** @var list<string> */
    private array $changes = [];

    /** @var Collection<string, Site>|null the sites just before the restore, by name; null when nothing is compared with them */
    private ?Collection $before = null;

    /**
     * @param  string|null  $kept  the database from just before the restore; null for an undo, which puts a database back with its own secrets
     * @return list<string> what changed, as the banner lists it (D7)
     *
     * @throws AgentException when the agent's list can't be read or isn't complete
     */
    public function run(?string $kept = null): array
    {
        $listed = self::sites(app(AgentClient::class)->call(new SiteList)->data);
        $this->changes = [];
        $this->before = $kept === null ? null : self::before($kept);
        if ($kept !== null && $this->before === null) {
            $this->changes[] = __('zimam.panel_restore.change.not_compared');
        }
        DB::transaction(function () use ($listed): void {
            $byName = array_column($listed, null, 'name');
            // First what the server no longer has, so a domain or database
            // that moved to another site is free when that site takes it.
            foreach (Site::orderBy('name')->get() as $site) {
                $server = $byName[$site->name] ?? null;
                if ($server === null) {
                    $site->delete();
                    $this->changes[] = __('zimam.panel_restore.change.site_removed', ['site' => $site->name]);

                    continue;
                }
                $site->domains()->whereNotIn('hostname', [$server['domain'], ...$server['aliases']])->delete();
                $site->databases()->whereNotIn('name', $server['databases'])->delete();
            }
            foreach ($listed as $server) {
                $site = Site::where('name', $server['name'])->first();
                if ($site === null) {
                    $this->import($server);

                    continue;
                }
                // The site's own line goes before what its children add.
                $at = count($this->changes);
                if ($this->update($site, $server)) {
                    array_splice($this->changes, $at, 0, [__('zimam.panel_restore.change.site_updated', ['site' => $site->name])]);
                }
            }
        });

        return $this->changes;
    }

    /** @param array<string, mixed> $server */
    private function import(array $server): void
    {
        $site = Site::create([
            'name' => $server['name'],
            'type' => $server['type'],
            'php_version' => $server['php_version'] ?? null,
            'status' => Site::ACTIVE,
            'redirect_aliases' => $server['aliases'] === [] ? true : $server['redirect_aliases'],
            'scheduler_enabled' => $server['cron']['scheduler'] ?? false,
        ]);
        $this->changes[] = __('zimam.panel_restore.change.site_added', ['site' => $site->name]);
        $this->children($site, $server);
    }

    /**
     * The server's values over the restored row's. Whether anything
     * changed.
     *
     * @param  array<string, mixed>  $server
     */
    private function update(Site $site, array $server): bool
    {
        $site->fill([
            'type' => $server['type'],
            'php_version' => $server['php_version'] ?? null,
            'scheduler_enabled' => $server['cron']['scheduler'] ?? false,
        ]);
        // With no extra domain the agent's flag means nothing; the panel's stays.
        if ($server['aliases'] !== []) {
            $site->redirect_aliases = $server['redirect_aliases'];
        }
        if (in_array($site->status, self::PASSING, true)) {
            $site->fill(['status' => Site::ACTIVE, 'last_error' => null]);
        }
        $changed = $site->isDirty();
        $site->save();

        return $this->children($site, $server) || $changed;
    }

    /**
     * The site's domains, security settings, certificate, databases and
     * MySQL user, repository, workers and cron jobs, as the server has
     * them. Whether any row changed.
     *
     * @param  array<string, mixed>  $server
     */
    private function children(Site $site, array $server): bool
    {
        $changed = false;
        foreach ([$server['domain'], ...$server['aliases']] as $hostname) {
            $domain = $site->domains()->firstOrNew(['hostname' => $hostname]);
            $domain->is_primary = $hostname === $server['domain'];
            $changed = $this->saved($domain) || $changed;
        }
        $changed = $this->security($site, $server) || $changed;
        $changed = $this->certificate($site, $server['https']) || $changed;
        foreach ($server['databases'] as $name) {
            $database = $site->databases()->firstOrNew(['name' => $name], ['size_bytes' => 0]);
            // Settled: it exists. SyncMysql reads its size next.
            $database->fill(['status' => Database::ACTIVE, 'last_error' => null]);
            $changed = $this->saved($database) || $changed;
        }
        $changed = $this->mysqlUser($site, $server['db_user']) || $changed;
        $changed = $this->repository($site, $server) || $changed;
        $changed = $this->workers($site, $server['workers']) || $changed;

        return $this->cron($site, $server['cron']['jobs'] ?? []) || $changed;
    }

    /** @param array<string, mixed> $server */
    private function security(Site $site, array $server): bool
    {
        $sec = $server['security'];
        $settings = $site->securitySettings()->firstOrNew();
        $settings->fill([
            'force_https' => $sec['force_https'],
            'hsts_max_age' => $sec['hsts']['max_age'] ?? null,
            'hsts_include_subdomains' => $sec['hsts']['include_subdomains'],
            'headers_preset' => $sec['headers_preset'],
            'block_risky_functions' => $sec['block_risky_functions'],
            'restrict_to_site_folder' => $sec['restrict_to_site_folder'],
            'ip_allow' => $sec['ip_allow'],
            'ip_deny' => $sec['ip_deny'],
            'password_protection' => $sec['password_protection'],
        ]);
        $changed = $this->saved($settings);
        $before = $this->before?->get($site->name);
        $usersKept = $before !== null && self::users($before) !== self::users($site);
        if ($usersKept) {
            SiteBasicAuthUser::replaceFor($site, self::users($before));
        }
        // The users' hashes never leave the server, so a restored panel
        // that lacks them can't send the settings back as they are.
        if ($sec['password_protection'] && ! $site->basicAuthUsers()->exists()) {
            $this->changes[] = __('zimam.panel_restore.change.password_users', ['site' => $site->name]);
        } elseif ($usersKept) {
            $this->changes[] = __('zimam.panel_restore.change.password_users_kept', ['site' => $site->name]);
        }

        return $changed;
    }

    /** @return list<array{username: string, password_hash: string}> the site's password users, always in the same order */
    private static function users(Site $site): array
    {
        return $site->basicAuthUsers->sortBy('username', SORT_STRING)->map->only(['username', 'password_hash'])->values()->all();
    }

    /**
     * Issued while the server has the site's certificate; gone when it
     * hasn't, unless a failed issue stays to show why. Its end date comes
     * with the next security check.
     */
    private function certificate(Site $site, bool $https): bool
    {
        $certificate = $site->certificate()->first();
        if ($https) {
            $certificate ??= $site->certificate()->make();
            $certificate->fill(['status' => Certificate::ISSUED, 'last_error' => null]);

            return $this->saved($certificate);
        }
        if ($certificate !== null && $certificate->status !== Certificate::FAILED) {
            $certificate->delete();

            return true;
        }

        return false;
    }

    private function mysqlUser(Site $site, bool $exists): bool
    {
        if (! $exists) {
            return $site->credentials()->where('kind', SiteCredential::MYSQL)->delete() > 0;
        }
        $credential = $site->credentials()->firstOrCreate(['kind' => SiteCredential::MYSQL], ['username' => SiteCredential::usernameFor($site->name)]);

        return $credential->wasRecentlyCreated;
    }

    /**
     * The repository and branch from the server. A site without a restored
     * row takes a copy of the one from just before the restore, when that has
     * the server's repository: its webhook secret, deploy token, deploy key
     * and deploy settings. Else the new row gets a new webhook secret and
     * deploy token, which only the panel ever had, so the owner must set them
     * at GitHub again. A restored row takes the secret and token
     * from just before the restore, also when the site's repository was
     * changed since the backup: that leaves them alone, so GitHub uses them
     * now. Without a kept row for the server's repository, a restored row
     * with another one gets new ones too: its own may be an earlier site's.
     *
     * @param  array<string, mixed>  $server
     */
    private function repository(Site $site, array $server): bool
    {
        $repository = $site->repository()->first();
        if (($server['repository'] ?? '') === '') {
            return $repository?->delete() ?? false;
        }
        $before = $this->before?->get($site->name)?->repository;
        if ($repository === null) {
            if ($before?->repository === $server['repository']) {
                // All the row holds but its ids and dates.
                $repository = $before->replicate(['site_id'])->fill(['branch' => $server['branch']]);
                $repository->site()->associate($site);
                $repository->save();
                $this->changes[] = __('zimam.panel_restore.change.hooks_kept', ['site' => $site->name]);
            } else {
                SiteRepository::createFor($site, $server['repository'], $server['branch']);
                $this->changes[] = __('zimam.panel_restore.change.webhook_new', ['site' => $site->name]);
            }

            return true;
        }
        $repository->fill(['repository' => $server['repository'], 'branch' => $server['branch']]);
        $changed = $repository->isDirty();
        $moved = $repository->isDirty('repository');
        if ($moved && $before?->repository !== $repository->repository) {
            $repository->regenerateWebhookSecret(save: false);
            $repository->regenerateDeployToken(save: false);
            $this->changes[] = __('zimam.panel_restore.change.webhook_changed', ['site' => $site->name]);
        } elseif ($before !== null && ($moved || $before->webhook_secret !== $repository->webhook_secret || $before->deploy_token_hash !== $repository->deploy_token_hash)) {
            $repository->webhook_secret = $before->webhook_secret;
            $repository->deploy_token_hash = $before->deploy_token_hash;
            $this->changes[] = __('zimam.panel_restore.change.hooks_kept', ['site' => $site->name]);
        }
        $repository->save();

        return $changed;
    }

    /** @param list<array<string, mixed>> $workers WorkerSpecs */
    private function workers(Site $site, array $workers): bool
    {
        $changed = $site->workers()->whereNotIn('worker_id', array_column($workers, 'id'))->delete() > 0;
        foreach ($workers as $spec) {
            $row = $site->workers()->firstOrNew(['worker_id' => $spec['id']]);
            $custom = $spec['kind'] === SiteWorker::CUSTOM;
            // A custom worker whose script the agent couldn't find: the
            // restored command is the best there is, and without one the
            // panel can't send the worker back.
            $command = $custom ? (($spec['command'] ?? '') !== '' ? $spec['command'] : $row->command) : null;
            if ($custom && ($command ?? '') === '') {
                $this->changes[] = __('zimam.panel_restore.change.worker_unread', ['site' => $site->name, 'worker' => $spec['id']]);
                // A restored row without a command can't stand for it either.
                $changed = ($row->exists && $row->delete()) || $changed;

                continue;
            }
            $row->fill([
                'kind' => $spec['kind'],
                'processes' => $spec['processes'],
                'memory_mb' => ($spec['memory_mb'] ?? 0) ?: SiteWorker::DEFAULT_MEMORY_MB,
                'connection' => $spec['connection'] ?? null,
                'queues' => ($spec['queues'] ?? []) === [] ? null : $spec['queues'],
                'tries' => $spec['tries'] ?? null,
                'timeout' => $spec['timeout'] ?? null,
                'sleep' => $spec['sleep'] ?? null,
                'max_time' => $spec['max_time'] ?? null,
                'backoff' => $spec['backoff'] ?? null,
                'command' => $command,
                'status' => SiteWorker::ACTIVE,
            ]);
            $changed = $this->saved($row) || $changed;
        }

        return $changed;
    }

    /** @param list<array<string, mixed>> $jobs CronJobSpecs */
    private function cron(Site $site, array $jobs): bool
    {
        $changed = $site->cronJobs()->whereNotIn('job_id', array_column($jobs, 'id'))->delete() > 0;
        foreach ($jobs as $spec) {
            $row = $site->cronJobs()->firstOrNew(['job_id' => $spec['id']]);
            // A paused job has no script on the server, so its command is
            // the restored row's, if there is one.
            $command = ($spec['command'] ?? '') !== '' ? $spec['command'] : $row->command;
            if (($command ?? '') === '') {
                $this->changes[] = __('zimam.panel_restore.change.cron_unread', ['site' => $site->name, 'job' => $spec['id']]);
                $changed = ($row->exists && $row->delete()) || $changed;

                continue;
            }
            $row->fill(['schedule' => $spec['schedule'], 'command' => $command, 'enabled' => $spec['enabled'], 'status' => SiteCronJob::ACTIVE]);
            $changed = $this->saved($row) || $changed;
        }

        return $changed;
    }

    /**
     * The sites with their repository and password users as the panel had
     * them just before the restore, by name: a site made again since the
     * backup has another id. Null when that database can't be read, a
     * webhook secret that doesn't decrypt included.
     *
     * @return Collection<string, Site>|null
     */
    private static function before(string $path): ?Collection
    {
        try {
            return Site::on(RestoreConnection::open($path, readOnly: true))->with(['repository', 'basicAuthUsers'])->get()
                ->each(fn (Site $site) => $site->repository?->webhook_secret)
                ->keyBy('name');
        } catch (Throwable) {
            return null;
        } finally {
            DB::purge(RestoreConnection::NAME);
        }
    }

    /** Saves the row; whether it was new or changed. */
    private function saved(Model $row): bool
    {
        $changed = ! $row->exists || $row->isDirty();
        $row->save();

        return $changed;
    }

    /**
     * site.list's sites, checked for what the reconcile relies on: a name,
     * a main domain, and lists where lists go.
     *
     * @param  array<string, mixed>  $reply
     * @return list<array<string, mixed>>
     *
     * @throws AgentException
     */
    private static function sites(array $reply): array
    {
        $list = $reply['sites'] ?? null;
        if (! is_array($list) || ! array_is_list($list)) {
            throw new AgentException('The site list is not complete.');
        }
        foreach ($list as $site) {
            $ok = is_array($site)
                && is_string($site['name'] ?? null) && preg_match(Site::NAME_PATTERN, $site['name']) === 1
                && is_string($site['domain'] ?? null) && is_string($site['type'] ?? null)
                && is_bool($site['https'] ?? null) && is_bool($site['db_user'] ?? null) && is_array($site['security'] ?? null);
            foreach (['aliases', 'databases', 'workers'] as $key) {
                $ok = $ok && is_array($site[$key] ?? null) && array_is_list($site[$key]);
            }
            if (! $ok) {
                throw new AgentException('The site list is not complete.');
            }
        }

        return $list;
    }
}
