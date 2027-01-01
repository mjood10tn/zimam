<?php

namespace Tests\Feature\Github;

use App\Github\ManifestFlow;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Deployments\DeploymentsTestCase;
use Tests\Support\GithubFixtures;

/** What the connection's tests share: a panel on HTTPS, a signed-in owner with 2FA, and a GitHub that is never the real one. */
abstract class GithubTestCase extends DeploymentsTestCase
{
    use GithubFixtures;

    protected const CODE = 'the-one-time-code';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'])->save();
        $this->requestOver('https');
    }

    protected function requestOver(string $scheme): void
    {
        URL::forceRootUrl("{$scheme}://panel.test");
        URL::forceScheme($scheme);
        $this->app->instance('request', Request::create("{$scheme}://panel.test"));
    }

    /**
     * GitHub's answers, by "METHOD /path". Laravel's own fake doesn't look at the method.
     *
     * @param  array<string, mixed>  $answers
     */
    protected function github(array $answers): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (ClientRequest $request) use ($answers) {
            $this->assertStringStartsWith('https://api.github.com/', $request->url());
            $answer = $answers[$request->method().' '.parse_url($request->url(), PHP_URL_PATH)] ?? null;
            $this->assertNotNull($answer, 'Unexpected call: '.$request->method().' '.$request->url());

            return is_callable($answer) ? $answer() : $answer;
        });
    }

    /**
     * What the conversion of the code answers.
     *
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    protected static function conversionAnswer(array $with = []): array
    {
        return $with + [
            'id' => 5005, 'client_id' => 'Iv23liNEW', 'slug' => 'zimam-new', 'html_url' => 'https://github.com/apps/zimam-new',
            'owner' => ['id' => 2002, 'login' => 'acme', 'type' => 'Organization'],
            'pem' => self::githubPrivateKey(), 'webhook_secret' => 'new-hook-secret', 'client_secret' => 'the-client-secret',
        ];
    }

    /**
     * One entry of GET /app/installations.
     *
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    protected static function installation(array $with = []): array
    {
        return $with + [
            'id' => 3003, 'account' => ['id' => 2002, 'login' => 'acme'], 'repository_selection' => 'selected', 'suspended_at' => null,
        ];
    }

    /** Starts an attempt in this session and returns its state. */
    protected function attempt(?string $organization = 'acme'): string
    {
        parse_str(parse_url(app(ManifestFlow::class)->start($organization)['url'], PHP_URL_QUERY), $query);

        return $query['state'];
    }

    /** With the session's cookie, as the browser sends it. */
    protected function comeBack(string $state, string $code = self::CODE): TestResponse
    {
        return $this->withCookie(config('session.cookie'), session()->getId())->get("https://panel.test/github/callback?code={$code}&state={$state}");
    }

    /** The cache key of the attempt with this state. */
    protected static function attemptKey(string $state): string
    {
        return 'github.attempt.'.hash('sha256', $state);
    }

    protected static function conversion(string $code = self::CODE): string
    {
        return "POST /app-manifests/{$code}/conversions";
    }
}
