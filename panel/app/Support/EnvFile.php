<?php

namespace App\Support;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * A .env file as a list of entries, so a key can be set without touching
 * the rest: comments, blank lines, other keys, their order and the line
 * endings stay as they were. An entry is a line, or the lines of a
 * double-quoted value that runs over several, which are kept whole and are
 * never searched for keys. A key that appears more than once is set at its
 * first entry and removed from the later ones, as the last one would
 * otherwise win when Laravel reads the file.
 */
final class EnvFile
{
    /** @param list<list<string>> $entries */
    private function __construct(
        private array $entries,
        private readonly string $eol,
        private bool $finalNewline,
        private readonly ?MalformedEnvFile $malformed = null,
    ) {}

    public static function parse(#[SensitiveParameter] string $text): self
    {
        $eol = str_contains($text, "\r\n") ? "\r\n" : "\n";
        $lines = preg_split('/\r\n|\n/', $text);
        // Text that ends in a line ending splits into a last, empty piece.
        $finalNewline = end($lines) === '';
        if ($finalNewline) {
            array_pop($lines);
        }

        $entries = [];
        $open = null;
        $openLine = 0;
        foreach ($lines as $number => $line) {
            if ($open !== null) {
                $open[] = $line;
                if (self::quoteCount($line) >= 1) {
                    $entries[] = $open;
                    $open = null;
                }

                continue;
            }
            if (self::opensQuotedValue($line)) {
                $open = [$line];
                $openLine = $number + 1;

                continue;
            }
            $entries[] = [$line];
        }
        // A quote that is never closed swallows the rest of the file.
        $malformed = null;
        if ($open !== null) {
            $entries[] = $open;
            preg_match('/^\s*(?:export\s+)?([^=\s]+)\s*=/', $open[0], $m);
            $malformed = new MalformedEnvFile($m[1] ?? '?', $openLine);
        }

        return new self($entries, $eol, $finalNewline, $malformed);
    }

    /**
     * @throws InvalidArgumentException for a value with a line break or NUL, which no line of a
     *                                  .env can hold safely
     * @throws MalformedEnvFile when the file has an unterminated double quote
     */
    public function set(string $key, #[SensitiveParameter] string $value): self
    {
        if ($this->malformed !== null) {
            throw $this->malformed;
        }
        if (preg_match('/[\r\n\0]/', $value) === 1) {
            throw new InvalidArgumentException("The value of {$key} must not contain a line break or NUL.");
        }
        $pattern = '/^(\s*(?:export\s+)?)'.preg_quote($key, '/').'\s*=/';
        $written = false;
        $entries = [];
        foreach ($this->entries as $entry) {
            if (preg_match($pattern, $entry[0], $m) !== 1) {
                $entries[] = $entry;

                continue;
            }
            if (! $written) {
                $entries[] = [$m[1].$key.'='.self::quote($value)];
                $written = true;
            }
        }
        if (! $written) {
            $entries[] = [$key.'='.self::quote($value)];
            $this->finalNewline = true;
        }
        $this->entries = $entries;

        return $this;
    }

    /**
     * The names the file sets, for a list that must never hold a value. So it
     * refuses more than set() does: every entry has to be blank, a comment or
     * NAME=, and a quote that a value opens has to close in its entry. parse()
     * follows only " over several lines, so the last line of a private key in
     * single quotes, which ends in ==, would otherwise read as a name.
     *
     * A value without quotes that was wrapped, or pasted under its name, can
     * leave a piece of itself where a name stands, so these are refused too:
     *  - a value that starts with "=";
     *  - an empty value, when the name has a lower-case letter, or a digit and
     *    no underscore, as base64 and base32 tails do;
     *  - any entry right under an unquoted value that ends in ; & ? , or a
     *    backslash. Not "=": Laravel's APP_KEY ends in it;
     *  - a name with a lower-case letter whose value holds ; or &.
     *
     * @return list<string> each once, in the file's order
     *
     * @throws MalformedEnvFile with the line, which the caller may tell; the line's text it may not
     */
    public function keys(): array
    {
        $keys = [];
        $line = 1;
        $goesOn = false;
        foreach ($this->entries as $entry) {
            $continues = $goesOn;
            $goesOn = false;
            $first = ltrim($entry[0]);
            if ($first !== '' && $first[0] !== '#') {
                if (preg_match('/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_.]*)\s*=(.*)$/s', $first, $m) !== 1) {
                    throw new MalformedEnvFile('?', $line);
                }
                $value = ltrim(implode("\n", [$m[2], ...array_slice($entry, 1)]));
                $quote = $value[0] ?? '';
                // A backslash escapes only inside double quotes.
                $rest = $quote === '"' ? str_replace(['\\\\', '\\"'], '', substr($value, 1)) : substr($value, 1);
                if (in_array($quote, ['"', "'", '`'], true) && ! str_contains($rest, $quote)) {
                    throw new MalformedEnvFile($m[1], $line);
                }
                $quoted = in_array($quote, ['"', "'", '`'], true);
                $lower = preg_match('/[a-z]/', $m[1]) === 1;
                $tail = $lower || (preg_match('/\d/', $m[1]) === 1 && ! str_contains($m[1], '_'));
                if ($continues
                    || $quote === '='
                    || ($tail && $value === '')
                    || ($lower && strpbrk($value, ';&') !== false)) {
                    throw new MalformedEnvFile('?', $line);
                }
                $goesOn = ! $quoted && preg_match('/[;&?,\\\\]\s*$/', $value) === 1;
                $keys[$m[1]] = true;
            }
            $line += count($entry);
        }

        // A quote that parse() found open and that no line above told on.
        if ($this->malformed !== null) {
            throw $this->malformed;
        }

        return array_map(strval(...), array_keys($keys));
    }

    /** @throws MalformedEnvFile when the file has an unterminated double quote */
    public function toString(): string
    {
        if ($this->malformed !== null) {
            throw $this->malformed;
        }
        $lines = array_merge(...$this->entries ?: [[]]);

        return implode($this->eol, $lines).($lines !== [] && $this->finalNewline ? $this->eol : '');
    }

    /** The unescaped double quotes of a line, as phpdotenv counts them when it looks for a value's end. */
    private static function quoteCount(string $line): int
    {
        return preg_match_all('/(?<!\\\\)"/', str_replace('\\\\', '', $line));
    }

    /** A line like KEY="text that goes on: its quote isn't closed on the same line. */
    private static function opensQuotedValue(string $line): bool
    {
        $at = strpos($line, '="');
        if ($at === false) {
            return false;
        }
        $hash = strpos($line, '#');
        if ($hash !== false && $hash < $at) {
            return false;
        }

        return self::quoteCount($line) === 1;
    }

    /**
     * A value that a parser could misread is double-quoted, with backslash,
     * quote and dollar sign escaped: phpdotenv takes \$ as a literal dollar
     * sign, so ${VAR} in a value is not replaced by another variable.
     */
    private static function quote(#[SensitiveParameter] string $value): string
    {
        if ($value === '' || ! preg_match('/[\s#"\'$=\\\\]/', $value)) {
            return $value;
        }

        return '"'.str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value).'"';
    }
}
