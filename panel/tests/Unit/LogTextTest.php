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
            'extra slashes' => ['POST //hooks/deploy//shop//tok3n/more', 'POST //hooks/deploy//[redacted]'],
            'without a leading slash' => ['The route setup/tok3n could not be found.', 'The route setup/[redacted] could not be found.'],
            'a letter of the site encoded' => ['POST /hooks/deploy/sh%6fp/tok3n', 'POST /hooks/deploy/sh%6fp/[redacted]'],
            'a letter of hooks encoded' => ['POST /hook%73/deploy/shop/tok3n', 'POST /hook%73/deploy/shop/[redacted]'],
            'a letter of setup encoded' => ['GET /%73etup/tok3n', 'GET /%73etup/[redacted]'],
            'a letter encoded twice' => ['GET /se%2574up/tok3n', 'GET /se%2574up/[redacted]'],
            'every letter encoded' => ['/%68%6F%6f%6B%73/%64%65%70%6c%6f%79/shop/tok3n', '/%68%6F%6f%6B%73/%64%65%70%6c%6f%79/shop/[redacted]'],
            'JSON unicode slashes' => ['"\u002fsetup\u002ftok3n"', '"\u002fsetup\u002f[redacted]"'],
            'HTML hex slashes' => ['&#x2F;hooks&#x2F;deploy&#x2F;shop&#x2F;tok3n', '&#x2F;hooks&#x2F;deploy&#x2F;shop&#x2F;[redacted]'],
            'HTML decimal slashes' => ['&#47;setup&#047;tok3n', '&#47;setup&#047;[redacted]'],
            'empty site' => ['/hooks/deploy//tok3n', '/hooks/deploy//[redacted]'],
            'empty site, three slashes' => ['/hooks/deploy///tok3n', '/hooks/deploy///[redacted]'],
            'doubled slashes before the token' => ['/hooks//deploy//shop//tok3n', '/hooks//deploy//[redacted]'],
            'empty site, slash after the token' => ['/hooks/deploy//tok3n/', '/hooks/deploy//[redacted]'],
            'empty site, text after the token' => ['/hooks/deploy//tok3n/more', '/hooks/deploy//[redacted]'],
            'empty site, space after the token' => ['POST /hooks/deploy//tok3n/ HTTP/1.1', 'POST /hooks/deploy//[redacted] HTTP/1.1'],
            'empty site, site after the slashes' => ['/hooks/deploy//shop/tok3n/', '/hooks/deploy//[redacted]'],
            'site keeps its name' => ['/hooks/deploy/shop/tok3n', '/hooks/deploy/shop/[redacted]'],
            'encoded slash before an empty site' => ['/hooks/deploy/%2Ftok3n', '/hooks/deploy/%2F[redacted]'],
            'JSON slashes around an empty site' => ['\/hooks\/deploy\/\/tok3n', '\/hooks\/deploy\/\/[redacted]'],
            'JSON slashes around a site' => ['\/hooks\/deploy\/shop\/tok3n', '\/hooks\/deploy\/shop\/[redacted]'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function hostile(): array
    {
        return [
            'slashes' => [str_repeat('/', 250_000)],
            'backslashes' => [str_repeat('\\', 250_000)],
            'encoded slashes' => [str_repeat('%252f', 50_000)],
            'JSON slashes' => [str_repeat('\\u002f', 50_000)],
        ];
    }

    #[DataProvider('hostile')]
    public function testALongRunOfSlashesDoesNotHideTheToken(string $run): void
    {
        foreach (["GET /setup{$run}tok3n", "GET /hooks{$run}deploy{$run}shop{$run}tok3n"] as $line) {
            $this->assertStringEndsWith('[redacted]', LogText::mask($line));
        }
    }

    public function testLongHostileLinesTakeLittleTime(): void
    {
        $lines = [
            str_repeat('setup/', 100_000),
            'hooks/deploy/'.str_repeat('%', 500_000),
            'hooks/deploy/'.str_repeat('a&#', 200_000),
            str_repeat('%'.str_repeat('25', 100), 2_000),
            str_repeat('hooks/', 100_000).str_repeat('\\', 200_000),
        ];
        $started = microtime(true);
        foreach ($lines as $line) {
            $this->assertNotSame(__('zimam.ai.log_line_dropped'), LogText::mask($line));
        }
        $this->assertLessThan(2.0, microtime(true) - $started);
    }

    public function testALineThePatternCantReadSaysSoInsteadOfVanishing(): void
    {
        $jit = ini_set('pcre.jit', '0');
        $limit = ini_set('pcre.backtrack_limit', '1');
        try {
            $out = LogText::tail(['GET /setup/tok3n']);
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }

        $this->assertSame([[__('zimam.ai.log_line_dropped')], true], [$out['lines'], $out['cut']]);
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
