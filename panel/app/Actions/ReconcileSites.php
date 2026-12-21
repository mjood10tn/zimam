<?php

namespace App\Actions;

use App\Agent\AgentClient;
use App\Agent\Commands\SiteList;
use App\Agent\Exceptions\AgentException;
use App\Models\Certificate;
use App\Models\Database;
use App\Models\Site;
use App\Models\SiteCredential;
use App\Models\SiteCronJob;
use App\Models\SiteRepository;
use App\Models\SiteWorker;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Makes the panel's sites match the server after a restore of the panel's
 * database (D10): the server is the truth for everything the agent keeps.
 * A site only on the server is added, one only in the panel is removed with
 * its children (by the cascades, never by site.destroy), and one in both
 * takes the server's values. Panel-only data (deploy history, webhook
 * secret, password users) stays as restored. It writes rows only and sends
 * no agent command.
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

    /**
     * @return list<string> what changed, as the banner lists it (D7)
     *
     * @throws AgentException when the agent's list can't be read or isn't complete
     */
    public function run(): array
    {
        $listed = self::sites(app(AgentClient::class)->call(new SiteList)->data);
        $this->changes = [];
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
        // The users' hashes never leave the server, so a restored panel
        // that lacks them can't send the settings back as they are.
        if ($sec['password_protection'] && ! $site->basicAuthUsers()->exists()) {
            $this->changes[] = __('zimam.panel_restore.change.password_users', ['site' => $site->name]);
        }

        return $changed;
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
     * The repository and branch from the server. A new row gets a new
     * webhook secret and deploy token, which only the panel ever had, so
     * the owner must set them at GitHub again.
     *
     * @param  array<string, mixed>  $server
     */
    private function repository(Site $site, array $server): bool
    {
        $repository = $site->repository()->first();
        if (($server['repository'] ?? '') === '') {
            return $repository?->delete() ?? false;
        }
        if ($repository === null) {
            SiteRepository::createFor($site, $server['repository'], $server['branch']);
            $this->changes[] = __('zimam.panel_restore.change.webhook_new', ['site' => $site->name]);

            return true;
        }
        $repository->fill(['repository' => $server['repository'], 'branch' => $server['branch']]);

        return $this->saved($repository);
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
