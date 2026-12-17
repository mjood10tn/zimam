<?php

namespace App\Support;

/**
 * The panel's own Laravel log, read by the panel itself from its storage
 * folder (§11.1), in logs.read's shape: lines with byte offsets, back from
 * the end or an offset, forward from one, or a plain-text search.
 */
final class PanelLog
{
    public const SOURCE = 'panel.laravel';

    private const WINDOW = 1 << 20;

    private const SEARCH_SECONDS = 10;

    private const SEARCH_MATCHES = 2000;

    private const LINE_BYTES = 16384;

    private const SEARCH_BYTES = 1 << 20; // the agent's limit for the text of a search

    /** @param  (\Closure(): float)|null  $clock  seconds; injected so a test can run a search past its time limit */
    public function __construct(private readonly ?string $path = null, private readonly ?\Closure $clock = null) {}

    public function path(): string
    {
        return $this->path ?? storage_path('logs/laravel.log');
    }

    /** @return array{lines: list<array{offset: int, text: string}>, back_offset: ?int, forward_offset: int, search_stopped: string} */
    public function read(string $direction = 'back', ?int $offset = null, int $limit = 200, string $search = ''): array
    {
        $path = $this->path();
        $size = is_file($path) && ! is_link($path) ? (int) filesize($path) : 0;
        if ($size === 0) {
            return ['lines' => [], 'back_offset' => null, 'forward_offset' => 0, 'search_stopped' => $search === '' ? '' : 'end'];
        }
        if ($search !== '') {
            // The search covers the whole file; the limit is time, not size (see search()).
            [$lines, $end, $stopped] = $this->search($path, $size, $search);

            return ['lines' => $lines, 'back_offset' => null, 'forward_offset' => $end, 'search_stopped' => $stopped];
        }
        if ($direction === 'forward') {
            $lines = array_slice(self::lines($path, min($offset ?? 0, $size), min($size, ($offset ?? 0) + self::WINDOW)), 0, $limit);
            $end = $lines === [] ? min($offset ?? 0, $size) : end($lines)['offset'] + strlen(end($lines)['text']) + 1;

            return ['lines' => $lines, 'back_offset' => null, 'forward_offset' => $end, 'search_stopped' => ''];
        }
        $before = min($offset ?? $size, $size);
        $start = max(0, $before - self::WINDOW);
        $lines = self::lines($path, $start, $before);
        if ($start > 0) {
            array_shift($lines); // a partial line
        }
        $lines = array_slice($lines, -$limit);

        return ['lines' => $lines, 'back_offset' => ($lines[0]['offset'] ?? 0) > 0 ? $lines[0]['offset'] : null, 'forward_offset' => $before, 'search_stopped' => ''];
    }

    /**
     * Reads the file once with fgets, front to back, up to the size it had
     * when the search began (a file that grows or rotates meanwhile is not
     * followed). Memory stays flat: a line is cut to 16 KiB and the rest of it
     * skipped, whatever it holds, and only the newest 2,000 matches, at most 1 MiB of text, are kept.
     * Stops after 10 seconds, like the agent's search.
     * shortcut: a term that crosses the 16 KiB cut of a long line may be missed; upgrade only if
     * Laravel logs with lines that long matter.
     *
     * @return array{0: list<array{offset: int, text: string}>, 1: int, 2: string} lines, where it stopped, why
     */
    private function search(string $path, int $size, string $term): array
    {
        $clock = $this->clock ?? static fn (): float => microtime(true);
        $began = $clock();
        $late = fn (): bool => $clock() - $began >= self::SEARCH_SECONDS;
        $h = fopen($path, 'rb');
        $kept = new \SplQueue;
        $bytes = 0;
        $dropped = false;
        $stopped = 'end';
        $pos = 0;
        while ($pos < $size && ($chunk = fgets($h, self::LINE_BYTES + 1)) !== false) {
            $at = $pos;
            $pos += strlen($chunk);
            // Skips the rest of a line longer than the cut, looking at the clock as it goes.
            while (! str_ends_with($chunk, "\n") && ($rest = fgets($h, self::LINE_BYTES + 1)) !== false) {
                $pos += strlen($rest);
                if (str_ends_with($rest, "\n")) {
                    $chunk .= "\n";
                } elseif ($late()) {
                    $stopped = 'time';
                    break 2;
                }
            }
            if (! str_ends_with($chunk, "\n")) {
                break; // an unfinished last line, which the other reads leave out too
            }
            $text = mb_strcut(rtrim($chunk, "\n"), 0, self::LINE_BYTES);
            if (mb_stripos($text, $term) !== false) {
                $kept->enqueue(['offset' => $at, 'text' => $text]);
                $bytes += strlen($text);
                // The oldest go first; the newest match always stays.
                while ($kept->count() > 1 && ($kept->count() > self::SEARCH_MATCHES || $bytes > self::SEARCH_BYTES)) {
                    $bytes -= strlen($kept->dequeue()['text']);
                    $dropped = true;
                }
            }
            if ($late()) {
                $stopped = 'time';
                break;
            }
        }
        fclose($h);

        return [iterator_to_array($kept, false), min($pos, $size), $dropped && $stopped === 'end' ? 'newest' : $stopped];
    }

    /**
     * The complete lines between two offsets.
     *
     * @return list<array{offset: int, text: string}>
     */
    private static function lines(string $path, int $from, int $to): array
    {
        $h = fopen($path, 'rb');
        fseek($h, $from);
        $data = $to > $from ? (string) fread($h, $to - $from) : '';
        fclose($h);
        $out = [];
        // Walks the buffer by position: cutting the rest off after each line
        // would copy it once per line, which stalls on a log of a few MiB.
        $pos = 0;
        while (($nl = strpos($data, "\n", $pos)) !== false) {
            $out[] = ['offset' => $from + $pos, 'text' => mb_strcut(substr($data, $pos, $nl - $pos), 0, self::LINE_BYTES)];
            $pos = $nl + 1;
        }

        return $out;
    }
}
