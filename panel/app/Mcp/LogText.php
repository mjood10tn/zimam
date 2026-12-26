<?php

namespace App\Mcp;

/**
 * Every log an AI tool reads goes through here (D4): the tokens in setup links
 * and deploy URLs are masked, as the panel's Nginx error log can hold both,
 * and what is left is valid text within the answer's limits (D9).
 */
final class LogText
{
    public const MAX_LINES = 200;

    public const MAX_BYTES = 64 * 1024;

    public const LINE_BYTES = 4 * 1024;

    /**
     * A / as a log may write it: itself, a backslash (\/ and \u002f in JSON),
     * an HTML reference, or encoded in a URL (%2F, or %252F when twice). The
     * quantifiers here and below are possessive: a long run of one of these
     * would otherwise use up PCRE's stack, or take time that grows with its
     * square.
     */
    private const SLASH = '(?:/|\\\\++(?:u002f|/)?|&#x0*+2f;|&#0*+47;|%(?:25)*+2f)';

    /** What follows setup/ and hooks/deploy/<site>/, up to the next space, ? or quote; a mail server's username. */
    public static function mask(string $text): string
    {
        // A line that the pattern couldn't work through is left out, and says so.
        return self::masked($text) ?? __('zimam.ai.log_line_dropped');
    }

    /** Null when the pattern failed. */
    private static function masked(string $text): ?string
    {
        $slashes = self::SLASH.'++';
        // The router decodes a path, so the site's part may hold any %.
        $site = '(?:(?!'.self::SLASH.')[^\s?"\'])*+';
        // After deploy comes one slash, then either more slashes (the site is empty
        // or unclear, so the rest is masked: deploy//tok3n/more) or the site and a
        // slash before the token (deploy/shop/tok3n keeps shop, D4). The two cannot
        // start at the same character, so the match stays linear.
        $before = self::word('setup').$slashes
            .'|'.self::word('hooks').$slashes.self::word('deploy').self::SLASH
            .'(?>'.self::SLASH.'++|'.$site.$slashes.')?+';

        // The mail server's username, which can be a key, as Symfony names it after a
        // refused sign-in: also in entries a log got before MailChannel took it out.
        $text = preg_replace('~(SMTP server with username \\\\*+")[^\r\n]{0,320}?(\\\\*+" using the following)~', '$1[redacted]$2', $text);
        if ($text === null) {
            return null;
        }

        // No /u: a log may hold bytes that are no UTF-8, and the whole line would be lost.
        return preg_replace('~('.$before.')[^\s?"\']++~i', '$1[redacted]', $text);
    }

    /** $word, each letter as itself or percent-encoded once or more, as the router reads it. */
    private static function word(string $word): string
    {
        return implode('', array_map(
            fn (string $letter): string => sprintf('(?:%s|%%(?:25)*+(?:%02x|%02x))', $letter, ord($letter), ord(strtoupper($letter))),
            str_split($word),
        ));
    }

    /**
     * The newest lines of a log, the oldest first. The order matters: a token
     * is masked before a line can be cut in the middle of it, and before a
     * search looks, which could otherwise find it letter by letter.
     *
     * @param  list<string>  $lines
     * @return array{note: string, lines: list<string>, cut: bool}
     */
    public static function tail(array $lines, int $max = self::MAX_LINES, string $search = ''): array
    {
        $dropped = false;
        $lines = array_map(function (string $line) use (&$dropped): string {
            $masked = self::masked($line);
            $dropped = $dropped || $masked === null;

            return $masked ?? __('zimam.ai.log_line_dropped');
        }, array_values($lines));
        if ($search !== '') {
            $lines = array_values(array_filter($lines, fn (string $line): bool => mb_stripos($line, $search) !== false));
        }
        $max = max(1, min($max, self::MAX_LINES));
        $cut = $dropped || count($lines) > $max;

        $kept = [];
        $bytes = 0;
        foreach (array_reverse(array_slice($lines, -$max)) as $line) {
            // Control characters would take six bytes each in the answer; the tab stays.
            $line = preg_replace('/[^\P{Cc}\t]/u', ' ', mb_scrub($line, 'UTF-8')) ?? '';
            if (strlen($line) > self::LINE_BYTES) {
                $line = mb_strcut($line, 0, self::LINE_BYTES, 'UTF-8');
                $cut = true;
            }
            $bytes += strlen($line) + 1;
            if ($bytes > self::MAX_BYTES) {
                $cut = true;
                break;
            }
            $kept[] = $line;
        }

        return ['note' => __('zimam.ai.log_note'), 'lines' => array_reverse($kept), 'cut' => $cut];
    }
}
