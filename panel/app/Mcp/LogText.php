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
     * A / as a log may write it: itself, escaped in JSON (\/), or encoded in
     * a URL (%2F, or %252F when encoded twice).
     */
    private const SLASH = '(?:/|\\\\|%(?:25)*2f)+';

    /** What follows setup/ and hooks/deploy/<site>/, up to the next space, ? or quote. */
    public static function mask(string $text): string
    {
        $slash = self::SLASH;
        // No /u: a log may hold bytes that are no UTF-8, and the whole line would be lost.
        $pattern = '~(setup'.$slash.'|hooks'.$slash.'deploy'.$slash.'[^/\\\\\s?"\'%]*'.$slash.')[^\s?"\']+~i';

        // A line that the pattern couldn't work through is dropped, not shown unmasked.
        return preg_replace($pattern, '$1[redacted]', $text) ?? '';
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
        $lines = array_map(self::mask(...), array_values($lines));
        if ($search !== '') {
            $lines = array_values(array_filter($lines, fn (string $line): bool => mb_stripos($line, $search) !== false));
        }
        $max = max(1, min($max, self::MAX_LINES));
        $cut = count($lines) > $max;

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
