<?php

namespace Tests\Unit;

use App\Mcp\LogText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What an AI tool reads of a log: limits, and the tokens of setup links and deploy URLs masked (D4). */
final class LogTextTest extends TestCase
{
    private const TOKENS = [
        'request: "POST /hooks/deploy/shop/tok3n HTTP/1.1"',
        'referrer: "https://panel.test/setup/tok3n"',
    ];

    public function testBinaryBytesStayValidJson(): void
    {
        $out = LogText::tail(["ok \xC3\x28 \x00 end"]);
        $this->assertJson(json_encode($out, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString("\x00", $out['lines'][0]);
    }

    public function testOneHugeLine(): void
    {
        $out = LogText::tail([str_repeat('a', 200_000)]);
        $this->assertTrue($out['cut']);
        $this->assertLessThanOrEqual(65536, strlen(implode("\n", $out['lines'])));
        $this->assertSame(LogText::LINE_BYTES, strlen($out['lines'][0]));
    }

    public function testKeepsTheNewest(): void
    {
        $lines = array_map(fn (int $i): string => "line {$i}", range(1, 500));

        $out = LogText::tail($lines);

        $this->assertSame(array_slice($lines, -200), $out['lines']);
        $this->assertTrue($out['cut']);
        $this->assertSame(__('zimam.ai.log_note'), $out['note']);
        $this->assertSame(['line 499', 'line 500'], LogText::tail($lines, 2)['lines']);
        $this->assertFalse(LogText::tail(['one'])['cut']);
        $this->assertCount(200, LogText::tail($lines, 5000)['lines']);
    }

    public function testStaysWithin64KiB(): void
    {
        $out = LogText::tail(array_map(fn (int $i): string => "{$i} ".str_repeat('a', 2000), range(1, 100)));

        $this->assertTrue($out['cut']);
        $this->assertLessThanOrEqual(65536, strlen(implode("\n", $out['lines'])));
        $this->assertStringStartsWith('100 ', end($out['lines']));
    }

    public function testTokensAreMasked(): void
    {
        $out = LogText::tail(self::TOKENS);

        $this->assertSame([
            'request: "POST /hooks/deploy/shop/[redacted] HTTP/1.1"',
            'referrer: "https://panel.test/setup/[redacted]"',
        ], $out['lines']);
    }

    /** @return array<string, array{string, string}> */
    public static function ways(): array
    {
        return [
            'at the end of a line' => ['GET /setup/tok3n', 'GET /setup/[redacted]'],
            'before a query' => ['GET /setup/tok3n?x=1', 'GET /setup/[redacted]?x=1'],
            'in single quotes' => ["curl 'https://p/hooks/deploy/shop/tok3n'", "curl 'https://p/hooks/deploy/shop/[redacted]'"],
            'encoded' => ['next=%2Fsetup%2Ftok3n', 'next=%2Fsetup%2F[redacted]'],
            'encoded twice' => ['u=%252Fhooks%252Fdeploy%252Fshop%252Ftok3n', 'u=%252Fhooks%252Fdeploy%252Fshop%252F[redacted]'],
            'escaped as JSON' => ['{"url":"https:\/\/p\/hooks\/deploy\/shop\/tok3n"}', '{"url":"https:\/\/p\/hooks\/deploy\/shop\/[redacted]"}'],
            'in capitals' => ['GET /SETUP/TOK3N and /Hooks/Deploy/Shop/TOK3N', 'GET /SETUP/[redacted] and /Hooks/Deploy/Shop/[redacted]'],
            'several on one line' => ['/setup/tok3n /hooks/deploy/a/tok3n "/setup/tok3n"', '/setup/[redacted] /hooks/deploy/a/[redacted] "/setup/[redacted]"'],
            'extra slashes' => ['POST //hooks/deploy//shop//tok3n/more', 'POST //hooks/deploy//shop//[redacted]'],
            'without a leading slash' => ['The route setup/tok3n could not be found.', 'The route setup/[redacted] could not be found.'],
        ];
    }

    #[DataProvider('ways')]
    public function testMasksEveryWayOfWritingIt(string $line, string $masked): void
    {
        $this->assertSame($masked, LogText::mask($line));
        $this->assertSame($masked, LogText::mask($masked));
    }

    public function testMasksBeforeItCuts(): void
    {
        // The cut at 4 KiB falls in the middle of the token.
        $line = str_repeat('a', LogText::LINE_BYTES - 20).' /setup/'.str_repeat('Z', 43);

        $this->assertStringNotContainsString('Z', LogText::tail([$line])['lines'][0]);
    }

    public function testASearchCantFindAToken(): void
    {
        foreach (['tok3', 'TOK3', 'setup/t', 'shop/tok'] as $search) {
            $out = LogText::tail(self::TOKENS, search: $search);

            $this->assertSame([], $out['lines'], $search);
            $this->assertFalse($out['cut'], $search);
        }
        $this->assertCount(1, LogText::tail(self::TOKENS, search: 'REFERRER')['lines']);
    }
}
