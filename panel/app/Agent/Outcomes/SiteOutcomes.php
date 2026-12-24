<?php

namespace App\Agent\Outcomes;

use App\Actions\SyncMysql;
use App\Agent\AgentJobStatus;
use App\Agent\JobOutcomes;
use App\Models\AgentJob;
use App\Models\Certificate;
use App\Models\Site;
use App\Models\SiteBasicAuthUser;
use App\Models\SiteCredential;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** What site.provision's, site.domains', site.php's, site.security's and site.destroy's outcomes change in sites (§7.4, §9.2, §9.5, §9.6, §9.8). */
final class SiteOutcomes
{
    public static function register(JobOutcomes $outcomes): void
    {
        $outcomes->register('site.provision', function (AgentJob $job, AgentJobStatus $status): void {
            $site = $job->related;
            if (! $site instanceof Site) {
                return;
            }
            if ($status->status === AgentJob::SUCCEEDED) {
                $site->update([
                    'status' => Site::ACTIVE,
                    'template_version' => is_array($status->result) ? ($status->result['template_version'] ?? null) : null,
                    'last_error' => null,
                ]);
                // The result doesn't echo the list: a created site has the one that was sent.
                $result = is_array($status->result) ? $status->result : [];
                self::storeAliases($site, $result['aliases'] ?? $job->params['aliases'] ?? [], $result['redirect_aliases'] ?? $job->params['redirect_aliases'] ?? null);

                return;
            }
            $site->update([
                'status' => Site::FAILED,
                'last_error' => $status->status === AgentJob::CANCELLED ? __('zimam.sites.cancelled') : $status->message,
            ]);
        });
        // The extra names are what the agent says the site now answers on, not
        // what was asked (D4). A failed change left them as they were.
        $outcomes->register('site.domains', function (AgentJob $job, AgentJobStatus $status): void {
            $site = $job->related;
            if (! $site instanceof Site) {
                return;
            }
            if ($status->status === AgentJob::SUCCEEDED && is_array($status->result) && is_array($status->result['aliases'] ?? null)) {
                self::storeAliases($site, $status->result['aliases'], $status->result['redirect'] ?? null);
                // A reissue (or a read of the certificate on the server) says when it now ends.
                $expiresAt = $status->result['certificate_expires'] ?? null;
                if (is_string($expiresAt) && $site->certificate?->status === Certificate::ISSUED) {
                    $site->certificate->update(['expires_at' => CarbonImmutable::parse($expiresAt)]);
                }
                $site->update(['last_error' => null]);

                return;
            }
            $site->update([
                'last_error' => $status->status === AgentJob::CANCELLED ? __('zimam.domains.cancelled') : $status->message,
            ]);
        });
        // A switch that didn't finish leaves the site serving on its old
        // version (§9.5), so it stays active; only the reason is kept.
        $outcomes->register('site.php', function (AgentJob $job, AgentJobStatus $status): void {
            $site = $job->related;
            if (! $site instanceof Site) {
                return;
            }
            if ($status->status === AgentJob::SUCCEEDED && is_array($status->result) && isset($status->result['php_version'])) {
                $site->update(['php_version' => $status->result['php_version'], 'last_error' => null]);

                return;
            }
            $site->update([
                'last_error' => $status->status === AgentJob::CANCELLED ? __('zimam.sites.switch.cancelled') : $status->message,
            ]);
        });
        // The settings are stored only once the agent has applied them
        // (§9.6). A refused test puts the old files back; after a failed
        // reload the new ones stay, and the next save loads its own.
        $outcomes->register('site.security', function (AgentJob $job, AgentJobStatus $status): void {
            $site = $job->related;
            if (! $site instanceof Site) {
                return;
            }
            SiteBasicAuthUser::storeHeld($job, $site, $status->status === AgentJob::SUCCEEDED);
            if ($status->status !== AgentJob::SUCCEEDED) {
                $site->update(['last_error' => $status->status === AgentJob::CANCELLED ? __('zimam.security.cancelled') : $status->message]);

                return;
            }
            $p = $job->params;
            $site->securitySettings()->firstOrCreate()->fill([
                'force_https' => (bool) $p['force_https'],
                'hsts_max_age' => $p['hsts']['max_age'],
                'hsts_include_subdomains' => (bool) $p['hsts']['include_subdomains'],
                'headers_preset' => (bool) $p['headers_preset'],
                'block_risky_functions' => (bool) $p['block_risky_functions'],
                'restrict_to_site_folder' => (bool) $p['restrict_to_site_folder'],
                'ip_allow' => $p['ip_allow'],
                'ip_deny' => $p['ip_deny'],
                'password_protection' => (bool) $p['password_protection']['enabled'],
            ])->save();
            $site->update(['last_error' => null]);
        });
        // The site's rows go once the server has nothing of it; domains and
        // security settings follow through their cascades. A destroy that
        // didn't finish leaves the site failed, so Delete runs it again.
        $outcomes->register('site.destroy', function (AgentJob $job, AgentJobStatus $status): void {
            $site = $job->related;
            if (! $site instanceof Site) {
                return;
            }
            if ($status->status === AgentJob::SUCCEEDED) {
                $site->delete();

                return;
            }
            $site->update([
                'status' => Site::FAILED,
                'last_error' => $status->status === AgentJob::CANCELLED ? __('zimam.sites.delete.cancelled') : $status->message,
            ]);
            self::forgetRemovedUsers($site, $status);
            // Some of its databases may be gone already.
            if ($job->params['drop_databases'] ?? false) {
                DB::afterCommit(fn () => app(SyncMysql::class)->run());
            }
        });
    }

    /**
     * Makes the site's extra-name rows the agent's list. With no extra names
     * the agent reports redirect as false whatever the owner chose, so the
     * stored choice stays.
     *
     * @param  list<string>  $aliases
     */
    private static function storeAliases(Site $site, array $aliases, mixed $redirect): void
    {
        DB::transaction(function () use ($site, $aliases, $redirect): void {
            $site->aliases()->whereNotIn('hostname', $aliases)->delete();
            $have = $site->aliases()->pluck('hostname')->all();
            foreach (array_diff($aliases, $have) as $hostname) {
                $site->domains()->create(['hostname' => $hostname, 'is_primary' => false]);
            }
            if ($aliases !== [] && is_bool($redirect)) {
                $site->update(['redirect_aliases' => $redirect]);
            }
        });
    }

    /**
     * Drops the credential rows of the users a failed destroy removed. The
     * agent's result says which of the two are gone; a user that is still
     * there keeps its row, its date and its Rotate button. A destroy that was
     * cancelled before it started touched nothing. Any other answer (an agent
     * from before the field, or a run stopped without a result) can't say how
     * far the agent got, so the rows go, as they always did: a password
     * change would create the user again, and no row may offer to rotate the
     * password of a user that may be gone.
     */
    private static function forgetRemovedUsers(Site $site, AgentJobStatus $status): void
    {
        if ($status->status === AgentJob::CANCELLED && $status->startedAt === null) {
            return;
        }
        $removed = is_array($status->result) ? ($status->result['removed'] ?? null) : null;
        $query = SiteCredential::where('site_id', $site->id);
        if (is_array($removed)) {
            $gone = array_keys(array_filter([
                SiteCredential::MYSQL => ($removed['mysql_user'] ?? null) === true,
                SiteCredential::VALKEY => ($removed['valkey_user'] ?? null) === true,
            ]));
            $query->whereIn('kind', $gone);
        }
        $query->delete();
    }
}
