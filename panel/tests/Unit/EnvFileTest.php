<?php

namespace Tests\Unit;

use App\Support\EnvFile;
use App\Support\MalformedEnvFile;
use Dotenv\Dotenv;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The .env editing the credentials writer relies on: every other line stays as it was. */
final class EnvFileTest extends TestCase
{
    public function testEnvFilePreservesOtherLines(): void
    {
        $text = "# Application\nAPP_NAME=Shop\n\nAPP_KEY=base64:abc=\nexport KEEP=1\nnot a pair\nDB_HOST=localhost\n";

        $env = EnvFile::parse($text)->set('DB_HOST', '127.0.0.1')->set('DB_PORT', '3306');

        $this->assertSame("# Application\nAPP_NAME=Shop\n\nAPP_KEY=base64:abc=\nexport KEEP=1\nnot a pair\nDB_HOST=127.0.0.1\nDB_PORT=3306\n", $env->toString());
    }

    public function testRoundTripWithoutChangesIsIdentical(): void
    {
        foreach (['', 'A=1', "A=1\n", "A=1\r\nB=2\r\n", "\n\nA=1\n\n", '# only a comment'] as $text) {
            $this->assertSame($text, EnvFile::parse($text)->toString());
        }
    }

    public function testMissingKeyIsAppendedAfterAFinalLineWithoutNewline(): void
    {
        $this->assertSame("A=1\nB=2\n", EnvFile::parse('A=1')->set('B', '2')->toString());
        $this->assertSame("B=2\n", EnvFile::parse('')->set('B', '2')->toString());
    }

    /** A key that appears twice is updated where it first appears, and the later copies are removed. */
    public function testDuplicateKeyIsUpdatedInPlaceAndTheRestRemoved(): void
    {
        $env = EnvFile::parse("A=1\nDB_HOST=one\nB=2\nDB_HOST=two\nC=3\n")->set('DB_HOST', '127.0.0.1');

        $this->assertSame("A=1\nDB_HOST=127.0.0.1\nB=2\nC=3\n", $env->toString());
    }

    public function testKeyWithSpacesAroundEqualsIsFound(): void
    {
        $this->assertSame("DB_HOST=x\n", EnvFile::parse("DB_HOST = old\n")->set('DB_HOST', 'x')->toString());
    }

    public function testCommentedKeyIsNotTheKey(): void
    {
        $this->assertSame("# DB_HOST=old\nDB_HOST=x\n", EnvFile::parse("# DB_HOST=old\n")->set('DB_HOST', 'x')->toString());
    }

    public function testKeepsCrLfLineEndings(): void
    {
        $this->assertSame("A=1\r\nB=2\r\n", EnvFile::parse("A=1\r\n")->set('B', '2')->toString());
    }

    /** @return array<string, array{string, string}> */
    public static function specialValues(): array
    {
        return [
            'plain' => ['abc-DEF_123', 'abc-DEF_123'],
            'empty' => ['', ''],
            'space' => ['a b', '"a b"'],
            'hash' => ['a#b', '"a#b"'],
            'double quote' => ['a"b', '"a\"b"'],
            'single quote' => ["a'b", '"a\'b"'],
            'dollar' => ['pa$word', '"pa\$word"'],
            'equals' => ['a=b', '"a=b"'],
            'trailing space' => ['ab ', '"ab "'],
            'backslash' => ['a\\b', '"a\\\\b"'],
            'both' => ['a\\"b', '"a\\\\\\"b"'],
        ];
    }

    #[DataProvider('specialValues')]
    public function testEnvFileQuotesSpecialValues(string $value, string $written): void
    {
        $this->assertSame("KEY={$written}\n", EnvFile::parse('')->set('KEY', $value)->toString());
        // What was written reads back as the value, as Laravel reads it.
        $this->assertSame(['KEY' => $value], Dotenv::parse("KEY={$written}\n"));
    }

    /** phpdotenv replaces ${VAR} in an unescaped double-quoted value; the escaped dollar sign stays a literal one. */
    public function testDollarSignIsNotInterpolated(): void
    {
        $text = EnvFile::parse("HOME_DIR=/home/s_shop\n")->set('PASS', 'a${HOME_DIR}b$HOME_DIR')->toString();

        $this->assertSame("HOME_DIR=/home/s_shop\nPASS=\"a\\\${HOME_DIR}b\\\$HOME_DIR\"\n", $text);
        $this->assertSame('a${HOME_DIR}b$HOME_DIR', Dotenv::parse($text)['PASS']);
    }

    /** @return array<string, array{string}> */
    public static function lineBreaks(): array
    {
        return ['line feed' => ["a\nb"], 'carriage return' => ["a\rb"], 'nul' => ["a\0b"]];
    }

    #[DataProvider('lineBreaks')]
    public function testSetRefusesLineBreaksAndNul(string $value): void
    {
        $env = EnvFile::parse("A=1\n");

        try {
            $env->set('B', $value);
            $this->fail('a value with a line break or NUL was accepted');
        } catch (InvalidArgumentException) {
        }
        $this->assertSame("A=1\n", $env->toString());
    }

    /** An existing multi-line quoted value stays as it is, and its inner lines are not keys. */
    public function testMultiLineQuotedValueIsKeptAndNotSearched(): void
    {
        $text = "A=1\nCERT=\"-----BEGIN-----\nDB_HOST=inside\nDB_PORT=inside\n-----END-----\"\nDB_HOST=old\n";

        $env = EnvFile::parse($text);

        $this->assertSame($text, $env->toString());
        $this->assertSame(
            "A=1\nCERT=\"-----BEGIN-----\nDB_HOST=inside\nDB_PORT=inside\n-----END-----\"\nDB_HOST=new\nDB_USERNAME=u\n",
            $env->set('DB_HOST', 'new')->set('DB_USERNAME', 'u')->toString(),
        );
    }

    /** Setting the key of a multi-line value replaces all of its lines. */
    public function testSettingAMultiLineKeyReplacesItsWholeValue(): void
    {
        $text = "A=1\nCERT=\"line one\nline two\"\nB=2\n";

        $this->assertSame("A=1\nCERT=x\nB=2\n", EnvFile::parse($text)->set('CERT', 'x')->toString());
    }

    public function testClosedQuotesAndEscapedQuotesDoNotOpenAMultiLineValue(): void
    {
        $text = "A=\"one line\"\nB=\"say \\\"hi\\\"\"\nC=3\n";

        $this->assertSame("A=\"one line\"\nB=\"say \\\"hi\\\"\"\nC=4\n", EnvFile::parse($text)->set('C', '4')->toString());
    }

    /** A quote that is never closed swallows the rest of the file, so setting a key would lose it: nothing is written. */
    public function testUnterminatedQuoteIsRefusedAndTheFileIsLeftAlone(): void
    {
        $text = "A=1\nDB_PASSWORD=\"old\nAPP_KEY=base64:k\nAPP_NAME=Shop\n";
        $env = EnvFile::parse($text);

        try {
            $env->set('DB_PASSWORD', 'new');
            $this->fail('a file with an open quote was edited');
        } catch (MalformedEnvFile $e) {
            $this->assertSame('DB_PASSWORD', $e->key);
            $this->assertSame(2, $e->envLine);
        }
        $this->expectException(MalformedEnvFile::class);
        $env->toString();
    }

    /** The whole file is suspect, so a key the writer does not set is refused too. */
    public function testUnterminatedQuoteOnAnotherKeyIsRefusedToo(): void
    {
        $env = EnvFile::parse("A=\"never closed\nB=2\n");

        $this->expectException(MalformedEnvFile::class);
        $env->set('DB_HOST', '127.0.0.1');
    }

    public function testClosedMultiLineValueIsNotMalformed(): void
    {
        $text = "A=\"one\ntwo\"\nB=2\n";

        $this->assertSame("A=\"one\ntwo\"\nB=2\nC=3\n", EnvFile::parse($text)->set('C', '3')->toString());
    }

    /** @return array<string, array{string, int}> a text whose names can't be listed safely, and the line to tell */
    public static function unlistable(): array
    {
        return [
            'a key in single quotes over lines' => ["A=1\nKEY='-----BEGIN KEY-----\nMIIEowIBAAKC\nc2VjcmV0==\n-----END KEY-----'\n", 2],
            'in backticks' => ["KEY=`one\nc2VjcmV0==`\n", 1],
            'a wrapped value: the second line ends in ==' => ["A=1\nKEY=c2VjcmV0c2VjcmV0c2VjcmV0c2VjcmV0c2VjcmV0\nc2VjcmV0c2VjcmV0c2Vjcm==\n", 3],
            'a value that starts with =' => ["KEY= =c2VjcmV0\n", 1],
            'a wrapped value: the second line ends in =' => ["KEY=c2VjcmV0c2VjcmV0c2VjcmV0c2VjcmV0c2VjcmV0\nc2VjcmV0c2VjcmV0c2Vjcm=\n", 2],
            'a secret on the line under an empty name' => ["KEY=\nc2VjcmV0c2VjcmV0=\n", 2],
            'a last chunk of capitals and digits' => ["KEY=c2VjcmV0\nAB1=\n", 2],
            'a value wrapped narrow' => ["KEY=c2VjcmV0c2Vj\n\nc2VjcmV0c2Vj=\n", 3],
            'an empty name with a digit and no underscore' => ["S3=\n", 1],
            'wrapped after ;' => ["CONN=c2VjcmV0;\nSuffix=core\n", 2],
            'wrapped after &' => ["URL=https://x?sig=c2VjcmV0&\nSE=2027\n", 2],
            'wrapped after ?' => ["URL=https://c2VjcmV0?\nSV=1\n", 2],
            'wrapped after ,' => ["HOSTS=c2VjcmV0,\nNODE=two\n", 2],
            'wrapped after a backslash' => ["KEY=c2VjcmV0\\\nABC=more\n", 2],
            'a continuation with ; in it' => ["CONN=Key\nc2VjcmV0=;EndpointSuffix=core\n", 2],
            'a continuation with & in it' => ["URL=x\nc2VjcmV0=1&se=2\n", 2],
            'a line without =' => ["A=1\n\n# note\nc2VjcmV0\n", 4],
            'a name that is none' => ["A=1\n c2Vj+cmV0==\n", 2],
            'a double quote never closed' => ["A=1\nKEY=\"c2VjcmV0\n", 2],
            'a single quote never closed' => ["KEY= 'c2VjcmV0\n", 1],
            'a quote after spaces, over lines' => ["KEY= \"one\nc2VjcmV0==\"\n", 1],
            'counted after a value over lines' => ["A=\"one\ntwo\nthree\"\nc2VjcmV0\n", 4],
        ];
    }

    #[DataProvider('unlistable')]
    public function testKeysAreRefusedWithTheirLine(string $text, int $line): void
    {
        try {
            EnvFile::parse($text)->keys();
            $this->fail('No exception.');
        } catch (MalformedEnvFile $e) {
            $this->assertSame($line, $e->envLine);
            $this->assertStringNotContainsString('c2Vj', $e->getMessage());
        }
    }

    /** Laravel's own file, with what an install fills in: a padded key and empty settings. */
    public function testKeysListsAnOrdinaryLaravelFile(): void
    {
        $text = file_get_contents(__DIR__.'/../../.env.example')."APP_KEY=base64:c2VjcmV0c2VjcmV0c2VjcmV0c2VjcmV0c2VjcmV0c2U=\nDB_PASSWORD=\nAWS_S3_BUCKET=\nmail_from=shop\n";
        preg_match_all('/^([A-Za-z_][A-Za-z0-9_]*)=/m', $text, $names);
        $names = array_values(array_unique($names[1]));

        $this->assertGreaterThan(30, count($names));
        $this->assertSame($names, EnvFile::parse($text)->keys());
    }

    public function testKeysNamesEachSettingOnce(): void
    {
        $text = "# A=no\n\nAPP_NAME=Shop\nexport B_2 = 'two'\nKEY=\"-----BEGIN\nc2VjcmV0==\nX=not a name\n-----END\"\nC=it's\nD=\"a \\\" b\" # \"\nEMPTY=\nAPP_NAME=again\n";

        $this->assertSame(['APP_NAME', 'B_2', 'KEY', 'C', 'D', 'EMPTY'], EnvFile::parse($text)->keys());
        $this->assertSame([], EnvFile::parse('')->keys());
    }
}
