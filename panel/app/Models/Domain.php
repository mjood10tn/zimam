<?php

namespace App\Models;

use App\Agent\ServerStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One of a site's domains, ASCII and lowercase (§7.6). */
class Domain extends Model
{
    /** §5.4's domain rule, anchored with \z (global rule 14); at most 253 characters besides. */
    public const PATTERN = '/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{1,63}|xn--[a-z0-9-]{0,58}[a-z0-9])\z/';

    /**
     * Every site's names, and the panel's own: what stops answering unless it
     * is behind Cloudflare, once ports 80 and 443 are open only to it (OQ4).
     *
     * @return list<string>
     */
    public static function allServed(): array
    {
        $hosts = self::query()->orderBy('hostname')->pluck('hostname')->all();
        $panel = parse_url((string) config('app.url'), PHP_URL_HOST);
        if (is_string($panel) && $panel !== '') {
            $hosts[] = __('zimam.server_security.cloudflare.restrict_panel', ['host' => $panel]);
        }

        return $hosts;
    }

    protected $fillable = ['hostname', 'is_primary'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * What the agent gets for what the user typed: international names
     * converted with idn_to_ascii (UTS #46), then lowercased. Input that
     * can't be converted comes back lowercased as it was, for validation to
     * refuse.
     */
    public static function normalize(string $domain): string
    {
        $ascii = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

        return strtolower($ascii === false ? $domain : $ascii);
    }

    /** The www name of a main domain. */
    public static function wwwOf(string $hostname): string
    {
        return 'www.'.$hostname;
    }

    /** A long name cut in the middle: the start names the site, and the end the zone it is in. */
    public static function short(string $hostname, int $max = 32): string
    {
        return strlen($hostname) <= $max
            ? $hostname
            : substr($hostname, 0, intdiv($max, 2) - 1).'…'.substr($hostname, -intdiv($max, 2));
    }

    /**
     * Why $hostname can't be added to $site as an extra name, or null: a
     * valid name that no site uses yet, and not the panel's.
     */
    public static function newNameError(string $hostname, ?Site $site): ?string
    {
        $hostname = trim($hostname) === '' ? '' : self::normalize(trim($hostname));
        $panel = (string) (ServerStatus::current()?->data['panel_domain'] ?? '');

        return match (true) {
            ! self::isValid($hostname) => __('zimam.domains.validation.invalid'),
            $hostname === (string) $site?->primaryDomain?->hostname => __('zimam.domains.validation.main'),
            $panel !== '' && $hostname === $panel => __('zimam.domains.validation.panel'),
            self::where('hostname', $hostname)->exists() => __('zimam.domains.validation.taken'),
            default => null,
        };
    }

    public static function isValid(string $hostname): bool
    {
        return strlen($hostname) <= 253 && preg_match(self::PATTERN, $hostname) === 1;
    }
}
