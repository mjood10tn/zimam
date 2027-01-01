<?php

namespace App\Settings;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use SensitiveParameter;

/**
 * The panel's settings (§7.3 Settings, §7.6), with the defaults of §4 and
 * §11.4 until someone changes them. A default is never written back.
 */
class PanelSettings
{
    public const LOG_RETENTION_DAYS = 14;

    /** The audit log's own retention, a year (D24). */
    public const AUDIT_RETENTION_DAYS = 365;

    public const DISPLAY_TIMEZONE = 'UTC';

    public const SITE_LOG_CAP_BYTES = 5 * 1024 * 1024 * 1024;

    /** sshd's own defaults on Ubuntu 26.04, with root by key only. */
    public const SSH_DEFAULTS = ['password_auth' => true, 'root_login' => 'prohibit-password', 'ports' => [22], 'max_auth_tries' => 6, 'login_grace_seconds' => 120];

    /** The display zone, read once per request: Filament asks for it per cell. */
    private ?string $zone = null;

    public function logRetentionDays(): int
    {
        return (int) $this->get('log_retention_days', self::LOG_RETENTION_DAYS);
    }

    public function auditRetentionDays(): int
    {
        return (int) $this->get('audit_retention_days', self::AUDIT_RETENTION_DAYS);
    }

    /** Stores the log policy the agent has applied (logs.policy's outcome). */
    public function setLogPolicy(int $retentionDays, int $auditRetentionDays, int $siteLogCapBytes): void
    {
        $this->set('log_retention_days', $retentionDays);
        $this->set('audit_retention_days', $auditRetentionDays);
        $this->set('site_log_cap_bytes', $siteLogCapBytes);
    }

    public function siteLogCapBytes(): int
    {
        return (int) $this->get('site_log_cap_bytes', self::SITE_LOG_CAP_BYTES);
    }

    /** @return list<string> addresses and CIDR prefixes; empty allows every address */
    public function panelIpAllowlist(): array
    {
        return array_values(array_map('strval', (array) $this->get('panel_ip_allowlist', [])));
    }

    /** @param list<string> $entries */
    public function setPanelIpAllowlist(array $entries): void
    {
        $this->set('panel_ip_allowlist', array_values($entries));
    }

    public function displayTimezone(): string
    {
        if ($this->zone !== null) {
            return $this->zone;
        }
        $zone = (string) $this->get('display_timezone', self::DISPLAY_TIMEZONE);

        return $this->zone = in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : self::DISPLAY_TIMEZONE;
    }

    /** The zone the panel shows times in; the panel keeps storing UTC. */
    public function setDisplayTimezone(string $zone): void
    {
        if (! in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
            throw new \InvalidArgumentException('Unknown time zone.');
        }
        $this->set('display_timezone', $zone);
        $this->zone = null;
    }

    /**
     * The SMTP server notifications go through (R05-D11): host, port,
     * security (starttls, tls or none), username, password and from. Empty
     * until the owner sets it. The password is stored encrypted.
     *
     * @return array<string, mixed>
     */
    public function smtp(): array
    {
        $smtp = (array) $this->get('smtp', []);
        if (($smtp['password'] ?? '') !== '') {
            $smtp['password'] = Crypt::decryptString($smtp['password']);
        }

        return $smtp;
    }

    /** @param array<string, mixed> $smtp */
    public function setSmtp(#[SensitiveParameter] array $smtp): void
    {
        if (($smtp['password'] ?? '') !== '') {
            $smtp['password'] = Crypt::encryptString($smtp['password']);
        }
        $this->set('smtp', $smtp);
    }

    /**
     * The SSH settings last kept (R06-D4): what the SSH form falls back to
     * when the agent can't report sshd's own (ssh.status). Until the owner
     * keeps a change, Ubuntu's defaults.
     *
     * @return array{password_auth: bool, root_login: string, ports: list<int>, max_auth_tries: int, login_grace_seconds: int}
     */
    public function ssh(): array
    {
        return $this->savedSsh() ?? self::SSH_DEFAULTS;
    }

    /**
     * The saved settings, or null until the owner keeps a change.
     *
     * @return array{password_auth: bool, root_login: string, ports: list<int>, max_auth_tries: int, login_grace_seconds: int}|null
     */
    public function savedSsh(): ?array
    {
        $saved = (array) $this->get('ssh_settings', []);

        return $saved === [] ? null : $saved + self::SSH_DEFAULTS;
    }

    /** @param array<string, mixed> $settings ssh.settings's params, once kept */
    public function setSsh(array $settings): void
    {
        $this->set('ssh_settings', array_intersect_key($settings, self::SSH_DEFAULTS));
    }

    /**
     * The addresses no fail2ban jail bans, as last applied; null until the
     * owner saves the jails (the form then offers their own address).
     *
     * @return list<string>|null
     */
    public function fail2banIgnore(): ?array
    {
        $ignore = $this->get('fail2ban_ignore', null);

        return $ignore === null ? null : array_values(array_map('strval', (array) $ignore));
    }

    /** @param list<string> $entries */
    public function setFail2banIgnore(array $entries): void
    {
        $this->set('fail2ban_ignore', array_values($entries));
    }

    /**
     * Cloudflare mode as last applied (R06-D7, D9); the origin restriction
     * counts only once the owner kept it.
     *
     * @return array{enabled: bool, restrict_origin: bool}
     */
    public function cloudflare(): array
    {
        return array_map('boolval', (array) $this->get('cloudflare', []) + ['enabled' => false, 'restrict_origin' => false]);
    }

    public function setCloudflare(bool $enabled, bool $restrictOrigin): void
    {
        $this->set('cloudflare', ['enabled' => $enabled, 'restrict_origin' => $enabled && $restrictOrigin]);
    }

    /**
     * The last panel restore, for the banner after login (D7): the backup
     * (null for an undo), when, what was taken from the server, and the
     * kept file that Undo restore puts back. Each restore replaces it, so
     * Undo restore is offered until the next one.
     *
     * @return array{job: string, backup: ?string, undo: bool, date: string, changes: list<string>, kept: string}|null
     */
    public function panelRestore(): ?array
    {
        $value = $this->get('panel_restore', null);

        return is_array($value) ? $value : null;
    }

    /** @param array{job: string, backup: ?string, undo: bool, date: string, changes: list<string>, kept: string} $restore */
    public function setPanelRestore(array $restore): void
    {
        $this->set('panel_restore', $restore);
    }

    /** AI access over MCP, off until the owner turns it on (D1). */
    public function aiAccess(): bool
    {
        return (bool) $this->get('ai_access', false);
    }

    public function setAiAccess(bool $on): void
    {
        $this->set('ai_access', $on);
    }

    /** Whether an AI tool may connect a private GitHub repository to a site it is setting up without asking. */
    public function aiPrivateRepositories(): bool
    {
        return (bool) $this->get('ai_private_repositories', false);
    }

    public function setAiPrivateRepositories(bool $on): void
    {
        $this->set('ai_private_repositories', $on);
    }

    private function get(string $key, mixed $default): mixed
    {
        $setting = Setting::query()->where('key', $key)->first();

        return $setting === null ? $default : $setting->value;
    }

    private function set(string $key, mixed $value): void
    {
        Setting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
