<?php

namespace App\Github;

use App\Models\GithubConnection;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;
use Throwable;

/**
 * The only code that talks to GitHub. The host is fixed, redirects are not
 * followed, the limits are short (one queue worker waits on every call), and
 * every failure is a GithubError.
 */
final class GithubApi
{
    private const HOST = 'https://api.github.com';

    private const API_VERSION = '2026-03-10';

    /** GitHub asks for at least a minute when a rate limit names no time. */
    private const DEFAULT_WAIT_SECONDS = 60;

    /**
     * A call as the app itself, signed with its private key.
     *
     * @param  array<string, mixed>  $data  the query for GET, else the JSON body
     * @return array<mixed>
     */
    public function asApp(GithubConnection $connection, string $method, string $path, #[SensitiveParameter] array $data = []): array
    {
        return $this->send($method, $path, $data, AppJwt::for($connection));
    }

    /**
     * A call with an installation token, or with none (the manifest code's exchange).
     *
     * @param  string  $path  from the leading slash; the caller encodes what it puts in it
     * @param  array<string, mixed>  $data  the query for GET, else the JSON body
     * @return array<mixed> empty when GitHub answers with no body
     */
    public function send(string $method, #[SensitiveParameter] string $path, #[SensitiveParameter] array $data = [], #[SensitiveParameter] ?string $bearer = null): array
    {
        // Anything but a path could move the call, and its token, to another host.
        if (! str_starts_with($path, '/')) {
            throw new GithubError(GithubErrorKind::Unexpected);
        }
        try {
            $request = Http::withOptions(['verify' => true])
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(10)
                ->withUserAgent('Zimam')
                ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => self::API_VERSION]);
            if ($bearer !== null) {
                $request->withToken($bearer);
            }
            $response = $request->send($method, self::HOST.$path, $data === [] ? [] : [$method === 'GET' ? 'query' : 'json' => $data]);
        } catch (RequestException $e) {
            // Thrown when the body is cut off or stalls; it still has the status and headers.
            throw $this->error($e->response);
        } catch (ConnectionException) {
            throw new GithubError(GithubErrorKind::Unreachable);
        } catch (Throwable) {
            throw new GithubError(GithubErrorKind::Unexpected);
        }
        if (! $response->successful()) {
            throw $this->error($response);
        }
        if ($response->body() === '') {
            return [];
        }
        $answer = json_decode($response->body(), true);
        if (! is_array($answer)) {
            throw new GithubError(GithubErrorKind::Unexpected);
        }

        return $answer;
    }

    private function error(#[SensitiveParameter] Response $response): GithubError
    {
        $status = $response->status();
        $retryAfter = $response->header('retry-after');
        $message = $response->json('message');
        $message = is_string($message) ? strtolower($message) : '';
        if ($status === 403 || $status === 429) {
            $limitSpent = $response->header('x-ratelimit-remaining') === '0';
            if ($status === 429 || $retryAfter !== '' || $limitSpent || str_contains($message, 'rate limit')) {
                $reset = $response->header('x-ratelimit-reset');

                return new GithubError(GithubErrorKind::RateLimited, match (true) {
                    ctype_digit($retryAfter) => CarbonImmutable::now()->addSeconds((int) $retryAfter),
                    $limitSpent && ctype_digit($reset) => CarbonImmutable::createFromTimestamp((int) $reset),
                    default => CarbonImmutable::now()->addSeconds(self::DEFAULT_WAIT_SECONDS),
                });
            }
        }

        return new GithubError(match (true) {
            $status >= 500 => GithubErrorKind::Unreachable,
            $status === 401 => GithubErrorKind::Unauthorized,
            $status === 403 => GithubErrorKind::Forbidden,
            $status === 404 => GithubErrorKind::NotFound,
            $status === 422 => GithubErrorKind::Invalid,
            default => GithubErrorKind::Unexpected,
        }, $status >= 500 && ctype_digit($retryAfter) ? CarbonImmutable::now()->addSeconds((int) $retryAfter) : null);
    }
}
