<?php

namespace App\Mcp\OAuth;

/**
 * Where an AI app wants its sign-in code sent (D3): https to any host, or
 * http on this computer. Its host is the one thing on the approval page that
 * the app can't make up, so an address gets one strict reading: plain ASCII,
 * no user name, no fragment, no backslash. A browser, PHP and the OAuth
 * library then all see the same host.
 */
final class ReturnAddress
{
    public const MAX_LENGTH = 255;

    private const PATTERN = '~\A(?<scheme>https?)://(?<host>\[::1\]|[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)(?::(?<port>[1-9][0-9]{0,4}))?(?:[/?][a-z0-9._\~!$&\'()*+,;=:@/?%-]*)?\z~i';

    private const LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

    /** Null when the address is allowed; otherwise why not. */
    public static function error(string $uri): ?string
    {
        if (strlen($uri) > self::MAX_LENGTH) {
            return __('zimam.ai.return_address.too_long', ['max' => self::MAX_LENGTH]);
        }
        $allowed = preg_match(self::PATTERN, $uri, $parts) === 1
            && (int) ($parts['port'] ?? 0) <= 65535
            && (strtolower($parts['scheme']) === 'https' || in_array(strtolower($parts['host']), self::LOOPBACK, true));

        return $allowed ? null : __('zimam.ai.return_address.not_allowed');
    }

    /** The host in lower case, or '' for an address that error() refuses. */
    public static function host(string $uri): string
    {
        return self::error($uri) === null && preg_match(self::PATTERN, $uri, $parts) === 1 ? strtolower($parts['host']) : '';
    }

    /** Whether Zimam knows the tool behind a host: Claude, ChatGPT or an app on the owner's own computer (D1). */
    public static function isKnown(string $host): bool
    {
        return in_array($host, ['claude.ai', 'chatgpt.com', ...self::LOOPBACK], true);
    }
}
