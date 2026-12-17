<?php

namespace Tests\Feature\Logs;

use App\Support\PanelLog;
use PHPUnit\Framework\TestCase;

final class PanelLogSearchTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'laravel');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    /** A search covers the whole file, so a term on the last line of a 20 MiB log is found. */
    public function testSearchFindsTheNewestLine(): void
    {
        file_put_contents($this->path, str_repeat(str_repeat('x', 63)."\n", (20 << 20) / 64).'needle'."\n");

        $result = (new PanelLog($this->path))->read(search: 'needle');

        $this->assertSame([['offset' => 20 << 20, 'text' => 'needle']], $result['lines']);
        $this->assertSame('end', $result['search_stopped']);
    }

    public function testSearchStopsAfterTenSeconds(): void
    {
        file_put_contents($this->path, str_repeat("needle\n", 100));
        $now = 0.0;
        $clock = function () use (&$now): float {
            return $now += 4.0; // every look at the clock costs 4 seconds
        };

        $result = (new PanelLog($this->path, $clock))->read(search: 'needle');

        $this->assertSame('time', $result['search_stopped']);
        $this->assertCount(3, $result['lines']); // the clock reads 4, 8, 12 and 16 s: it stops after the third line
    }

    /** Past 2,000 matches the newest are kept, and the page says the list is cut. */
    public function testSearchKeepsTheNewest2000Matches(): void
    {
        file_put_contents($this->path, implode("\n", array_map(fn ($i) => "needle $i", range(1, 5000)))."\n");

        $result = (new PanelLog($this->path))->read(search: 'needle');

        $this->assertCount(2000, $result['lines']);
        $this->assertSame('needle 3001', $result['lines'][0]['text']);
        $this->assertSame('needle 5000', $result['lines'][1999]['text']);
        $this->assertSame('newest', $result['search_stopped']);
    }

    /** One line of 40 MiB with no newline, then binary data: memory stays flat and the lines are cut to 16 KiB. */
    public function testSearchStaysFlatOnOneHugeLineAndBinaryData(): void
    {
        $h = fopen($this->path, 'wb');
        fwrite($h, 'needle');
        for ($i = 0; $i < 40; $i++) {
            fwrite($h, str_repeat('y', 1 << 20));
        }
        fwrite($h, "\n".random_bytes(1 << 20)."\nneedle after\n");
        fclose($h);

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_peak_usage(true);
        $result = (new PanelLog($this->path))->read(search: 'needle');
        $growth = memory_get_peak_usage(true) - $before;

        $this->assertLessThan(16 << 20, $growth);
        $this->assertSame(16384, strlen($result['lines'][0]['text']));
        $this->assertSame('needle after', end($result['lines'])['text']);
    }

    /** Long matching lines: at most 1 MiB of text is kept, the newest last, and memory stays flat. */
    public function testSearchKeepsAtMostOneMiBOfTheNewestMatches(): void
    {
        $h = fopen($this->path, 'wb');
        for ($i = 1; $i <= 5000; $i++) {
            fwrite($h, str_pad("needle $i ", 17000, 'z')."\n");
        }
        fclose($h);

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_peak_usage(true);
        $result = (new PanelLog($this->path))->read(search: 'needle');
        $growth = memory_get_peak_usage(true) - $before;

        $bytes = array_sum(array_map(fn ($l) => strlen($l['text']), $result['lines']));
        $this->assertLessThanOrEqual(1 << 20, $bytes);
        $this->assertGreaterThan(0, $bytes);
        $this->assertStringStartsWith('needle 5000 ', end($result['lines'])['text']);
        $this->assertSame('newest', $result['search_stopped']);
        $this->assertLessThan(8 << 20, $growth);
    }

    /** One line of many chunks, never ending: the clock is read while its rest is skipped. */
    public function testSearchStopsInTheMiddleOfAHugeLine(): void
    {
        file_put_contents($this->path, 'needle'.str_repeat('y', 100000)."\n");
        $now = 0.0;
        $clock = function () use (&$now): float {
            return $now += 4.0;
        };

        $result = (new PanelLog($this->path, $clock))->read(search: 'needle');

        $this->assertSame('time', $result['search_stopped']);
        $this->assertSame([], $result['lines']);
    }
}
