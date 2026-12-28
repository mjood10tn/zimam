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
     * $state as it is sent: a setting that needs a certificate or HSTS is off
     * without it, and the lists are one trimmed entry each. An AI tool's
     * request shows the owner what this gives.
     *
     * @param  array<string, mixed>  $state  lists as the form's text
     * @return array<string, mixed> $state, with those keys normalised
     */
    public static function normalised(Site $site, #[SensitiveParameter] array $state): array
    {
        $maxAge = (int) ($state['hsts_max_age'] ?? null) ?: null;

        return array_replace($state, [
            'force_https' => $site->certificate?->status === Certificate::ISSUED && (bool) ($state['force_https'] ?? false),
            'hsts_max_age' => $maxAge,
            'hsts_include_subdomains' => $maxAge !== null && (bool) ($state['hsts_include_subdomains'] ?? false),
            'ip_allow' => IpEntry::lines($state['ip_allow'] ?? ''),
            'ip_deny' => IpEntry::lines($state['ip_deny'] ?? ''),
        ]);
    }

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
        $state = self::normalised($site, $state);
        $command = new SiteSecurity(
            site: $site->name,
            forceHttps: $state['force_https'],
            hstsMaxAge: $state['hsts_max_age'],
            hstsIncludeSubdomains: $state['hsts_include_subdomains'],
            headersPreset: (bool) ($state['headers_preset'] ?? false),
            blockRiskyFunctions: (bool) ($state['block_risky_functions'] ?? false),
            restrictToSiteFolder: (bool) ($state['restrict_to_site_folder'] ?? false),
            ipAllow: $state['ip_allow'],
            ipDeny: $state['ip_deny'],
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
