<?php

namespace Tests\Feature\Github;

use App\Github\AppJwt;
use App\Github\GithubApi;
use App\Github\GithubErrorKind;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\GithubFixtures;
use Tests\TestCase;

final class GithubApiTest extends TestCase
{
    use GithubFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->freezeTime();
    }

    public function testJwtHasTheClaimsAndSignatureGithubAsksFor(): void
    {
        $jwt = AppJwt::for($this->githubConnection());

        [$header, $claims, $signature] = explode('.', $jwt);
        $decode = fn (string $part): string => base64_decode(strtr($part, '-_', '+/'));
        $now = now()->getTimestamp();
        $this->assertSame(['alg' => 'RS256', 'typ' => 'JWT'], json_decode($decode($header), true));
        $this->assertSame(['iat' => $now - 60, 'exp' => $now + 540, 'iss' => 'Iv23liTEST'], json_decode($decode($claims), true));
        $public = openssl_pkey_get_details(openssl_pkey_get_private(self::githubPrivateKey()))['key'];
        $this->assertSame(1, openssl_verify("{$header}.{$claims}", $decode($signature), $public, OPENSSL_ALGO_SHA256));
        $this->assertDoesNotMatchRegularExpression('/[+\/=]/', $jwt);
    }

    public function testBrokenOrUnreadableKeyIsAGithubError(): void
    {
        $broken = $this->githubConnection(['private_key' => "-----BEGIN RSA PRIVATE KEY-----\nnope\n-----END RSA PRIVATE KEY-----\n"]);
        $error = $this->failure(fn () => app(GithubApi::class)->asApp($broken, 'GET', '/app/installations'));
        $this->assertSame(GithubErrorKind::Unauthorized, $error->kind);
        $this->assertFalse($error->mayRetry());
        $this->assertStringNotContainsString('nope', (string) $error);
        $this->assertFalse(openssl_error_string());

        // Sealed with another APP_KEY.
        DB::table('github_connections')->update(['private_key' => 'not-encrypted']);
        $this->assertSame(GithubErrorKind::Unauthorized, $this->failure(fn () => AppJwt::for($broken->fresh()))->kind);
        Http::assertNothingSent();
    }

    public function testSendsAsTheAppToGithubOnly(): void
    {
        $sent = [];
        Http::fake(function ($request, array $options) use (&$sent) {
            $sent = ['request' => $request, 'options' => $options];

            return Http::response([['id' => 1]]);
        });

        $answer = app(GithubApi::class)->asApp($this->githubConnection(), 'GET', '/app/installations', ['per_page' => 100]);

        $this->assertSame([['id' => 1]], $answer);
        $request = $sent['request'];
        $this->assertSame('https://api.github.com/app/installations?per_page=100', $request->url());
        $this->assertTrue($request->hasHeader('User-Agent', 'Zimam'));
        $this->assertTrue($request->hasHeader('X-GitHub-Api-Version', '2026-03-10'));
        $this->assertTrue($request->hasHeader('Accept', 'application/vnd.github+json'));
        $this->assertMatchesRegularExpression('/^Bearer [\w-]+\.[\w-]+\.[\w-]+$/', $request->header('Authorization')[0]);
        $this->assertSame(
            [false, 5, 10, true],
            [$sent['options']['allow_redirects'], $sent['options']['connect_timeout'], $sent['options']['timeout'], $sent['options']['verify']],
        );
    }

    public function testAPathCannotChangeTheHost(): void
    {
        $error = $this->failure(fn () => app(GithubApi::class)->send('GET', '@evil.test/x', bearer: 'tok'));

        $this->assertSame(GithubErrorKind::Unexpected, $error->kind);
        Http::assertNothingSent();
    }

    /** @return iterable<string, array{int, array<string, string>, string, GithubErrorKind, ?int}> status, headers, message, kind, seconds to wait */
    public static function failures(): iterable
    {
        yield '401' => [401, [], 'Bad credentials', GithubErrorKind::Unauthorized, null];
        yield '403' => [403, ['x-ratelimit-remaining' => '4999', 'x-ratelimit-reset' => '9999999999'], 'Resource not accessible', GithubErrorKind::Forbidden, null];
        yield '404' => [404, [], 'Not Found', GithubErrorKind::NotFound, null];
        yield '422' => [422, [], 'Validation Failed', GithubErrorKind::Invalid, null];
        yield 'redirect' => [301, ['location' => 'https://evil.test/'], '', GithubErrorKind::Unexpected, null];
        yield '500' => [500, [], '', GithubErrorKind::Unreachable, null];
        yield '429 retry-after' => [429, ['retry-after' => '30'], '', GithubErrorKind::RateLimited, 30];
        yield '429 bare' => [429, [], '', GithubErrorKind::RateLimited, 60];
        yield '403 retry-after' => [403, ['retry-after' => '90'], '', GithubErrorKind::RateLimited, 90];
        yield 'secondary limit' => [403, [], 'You have exceeded a secondary rate limit.', GithubErrorKind::RateLimited, 60];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('failures')]
    public function testEachStatusBecomesTheRightError(int $status, array $headers, string $message, GithubErrorKind $kind, ?int $wait): void
    {
        Http::fake(['*' => Http::response(['message' => $message], $status, $headers)]);

        $error = $this->failure(fn () => app(GithubApi::class)->send('GET', '/x', bearer: 'tok'));

        $this->assertSame($kind, $error->kind);
        $this->assertSame($wait === null ? null : now()->getTimestamp() + $wait, $error->retryAt?->getTimestamp());
        $this->assertSame(in_array($kind, [GithubErrorKind::Unreachable, GithubErrorKind::RateLimited], true), $error->mayRetry());
    }

    /** Laravel throws its own exception, status and headers inside, when a body is cut off or stalls. */
    #[TestWith([503, GithubErrorKind::Unreachable])]
    #[TestWith([429, GithubErrorKind::RateLimited])]
    public function testACutOffAnswerKeepsItsStatus(int $status, GithubErrorKind $kind): void
    {
        Http::fake(['*' => fn () => throw new RequestException(new Response(new Psr7Response($status, ['retry-after' => '30'], 'SECRET-BODY')))]);

        $error = $this->failure(fn () => app(GithubApi::class)->send('GET', '/x', bearer: 'tok'));

        $this->assertSame($kind, $error->kind);
        $this->assertTrue($error->mayRetry());
        $this->assertSame(now()->getTimestamp() + 30, $error->retryAt->getTimestamp());
        $this->assertNull($error->getPrevious());
        $this->assertStringNotContainsString('SECRET-BODY', (string) $error);
    }

    public function testSpentRateLimitWaitsForItsReset(): void
    {
        $reset = now()->getTimestamp() + 1234;
        Http::fake(['*' => Http::response([], 403, ['x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => (string) $reset])]);

        $this->assertSame($reset, $this->failure(fn () => app(GithubApi::class)->send('GET', '/x'))->retryAt->getTimestamp());
    }

    public function testConnectionFailureAndAnswersThatAreNotJson(): void
    {
        Http::fake([
            '*/down' => fn () => throw new ConnectionException('cURL error 28: https://api.github.com/down'),
            '*/html' => Http::response('<html>'),
            '*/empty' => Http::response('', 204),
        ]);

        $this->assertSame(GithubErrorKind::Unreachable, $this->failure(fn () => app(GithubApi::class)->send('GET', '/down'))->kind);
        $this->assertSame(GithubErrorKind::Unexpected, $this->failure(fn () => app(GithubApi::class)->send('GET', '/html'))->kind);
        $this->assertSame([], app(GithubApi::class)->send('DELETE', '/empty'));
    }

    public function testAnErrorHoldsNoTokenCodeOrKey(): void
    {
        ini_set('zend.exception_ignore_args', '0');
        $connection = $this->githubConnection();
        Http::fake(['*' => Http::response(['message' => 'no', 'echo' => 'SECRET-ANSWER'], 401)]);

        $errors = [
            $this->failure(fn () => app(GithubApi::class)->send('POST', '/app-manifests/SECRET-CODE/conversions', ['k' => 'SECRET-DATA'], 'SECRET-TOKEN')),
            $this->failure(fn () => app(GithubApi::class)->asApp($connection, 'PATCH', '/app/hook/config', ['secret' => 'SECRET-HOOK'])),
        ];

        foreach ($errors as $error) {
            $this->assertNull($error->getPrevious());
            // Only the frames of the panel's own code: the test's closures and PHPUnit are not what gets logged.
            $args = array_merge([], ...array_map(
                fn (array $frame): array => str_starts_with($frame['class'] ?? '', 'App\\') ? ($frame['args'] ?? []) : [],
                $error->getTrace(),
            ));
            $this->assertNotEmpty($args);
            $held = $error->getMessage().print_r($args, true);
            foreach (['SECRET-CODE', 'SECRET-DATA', 'SECRET-TOKEN', 'SECRET-HOOK', 'SECRET-ANSWER', 'PRIVATE KEY'] as $secret) {
                $this->assertStringNotContainsString($secret, $held);
            }
        }
    }
}
