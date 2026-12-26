<?php

namespace App\Actions;

use App\Agent\Commands\SiteSecurity;
use App\Agent\Exceptions\AgentConflict;
use App\Models\AgentJob;
use App\Models\Certificate;
use App\Models\Site;
use App\Models\SiteBasicAuthUser;
use App\Support\IpEntry;
use SensitiveParameter;

/**
 * Submits a site's whole set of security settings as one site.security job
 * (§9.6); the outcome stores it. $state holds the Security tab's fields, and
 * a missing one is off or empty. $users carry bcrypt hashes; null sends the
 * users the site has now. $state is marked sensitive: the tab's holds the
 * passwords as typed.
 */
final class SaveSiteSecurity
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array{username: string, password_hash: string}>|null  $users
     */
    public function run(Site $site, #[SensitiveParameter] array $state, #[SensitiveParameter] ?array $users = null): AgentJob
    {
        if (($blocker = $site->jobBlocker()) !== null) {
            throw new AgentConflict($blocker);
        }
        $protect = (bool) ($state['password_protection'] ?? false);
        $sent = match (true) {
            ! $protect => [],
            $users !== null => $users,
            default => $site->basicAuthUsers()->orderBy('id')->get()
                ->map(fn (SiteBasicAuthUser $u): array => ['username' => $u->username, 'password_hash' => $u->password_hash])
                ->all(),
        };
        $command = new SiteSecurity(
            site: $site->name,
            forceHttps: $site->certificate?->status === Certificate::ISSUED && (bool) ($state['force_https'] ?? false),
            hstsMaxAge: filled($state['hsts_max_age'] ?? null) ? (int) $state['hsts_max_age'] : null,
            hstsIncludeSubdomains: filled($state['hsts_max_age'] ?? null) && (bool) ($state['hsts_include_subdomains'] ?? false),
            headersPreset: (bool) ($state['headers_preset'] ?? false),
            blockRiskyFunctions: (bool) ($state['block_risky_functions'] ?? false),
            restrictToSiteFolder: (bool) ($state['restrict_to_site_folder'] ?? false),
            ipAllow: IpEntry::lines($state['ip_allow'] ?? ''),
            ipDeny: IpEntry::lines($state['ip_deny'] ?? ''),
            passwordProtection: $protect,
            users: $sent,
        );
        $job = $this->submit->run($command, $site);
        if ($protect && $users !== null) {
            // Stored by the outcome once the agent has written htpasswd (R07-D15).
            SiteBasicAuthUser::holdForJob($job, $users);
        }
        $site->update(['last_error' => null]);

        return $job;
    }
}
