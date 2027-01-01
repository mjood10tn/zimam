<?php

namespace App\Http\Controllers\Hooks;

use App\Actions\StartDeployment;
use App\Agent\Exceptions\AgentException;
use App\Models\Deployment;
use App\Models\GithubConnection;
use App\Models\Site;
use App\Models\SiteRepository;
use App\Models\WebhookDelivery;
use App\Support\AddressKey;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;
use Throwable;

/**
 * What a site's GitHub webhook, the GitHub App's webhook and the deploy URL
 * share (R02-D11).
 *
 * A caller that can't sign or doesn't hold the token gets the framework's
 * 404 whatever went wrong: no site, no repository, a bad token or signature.
 * Only after that may an answer say anything about the site. Failures count
 * against the caller's address and the site name or app it used, the same for
 * real and made-up ones. The name is the caller's choice, so failures also
 * count against the address by itself. That limit is generous, since GitHub
 * or a shared CI runner sends for many sites from one address.
 *
 * The signature or token is checked before either limit, and only a request
 * that fails it is counted or gets the 429. So a stranger can't hold back a
 * site's deliveries, not even from an address both send from. Each failing
 * request costs a lookup and at most one HMAC over a body LimitHookBody
 * capped, and guessing stays hopeless at any speed: both credentials are 32
 * random bytes the panel made (SiteRepository).
 *
 * Authenticated requests count against the site twice. Every one counts
 * toward a high limit, pings and ignored events included. Only a request
 * that is about to start a deploy counts toward the low one, six a minute
 * for all hooks together, so pushes to other branches can't use up the
 * budget of the push that deploys.
 *
 * A GitHub App sends the events of every repository the owner allowed, most
 * of which no site uses. So its requests count toward a limit of its own, and
 * a push toward the limits of the sites it is for.
 */
final class HookGate
{
    /** Deploys all hooks together may start for one site. */
    public const PER_SITE_PER_MINUTE = 6;

    /** Authenticated requests of any kind for one site. */
    public const AUTHENTICATED_PER_MINUTE = 60;

    /** Authenticated requests of any kind for one GitHub connection. */
    public const CONNECTION_PER_MINUTE = 600;

    /** Failures of one address for one site name or app. */
    public const FAILURES_PER_MINUTE = 30;

    /** Failures of one address, whatever names it used. */
    public const ADDRESS_FAILURES_PER_MINUTE = 120;

    public function __construct(private readonly StartDeployment $start) {}

    /** The site's repository by the site's name, or null; nothing about which. */
    public function repository(string $site): ?SiteRepository
    {
        return Site::where('name', $site)->first()?->repository;
    }

    /** Whether GitHub signed the body with this secret (X-Hub-Signature-256). Without one the HMAC is worked out too, so an unknown name takes as long. */
    public static function isSigned(Request $request, #[SensitiveParameter] ?string $secret): bool
    {
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret ?? random_bytes(32));

        return hash_equals($expected, (string) $request->header('X-Hub-Signature-256', ''));
    }

    public static function isJson(Request $request): bool
    {
        $type = strtolower(trim(explode(';', (string) $request->header('Content-Type', ''))[0]));

        return $type === 'application/json';
    }

    /** Answers a request that failed to authenticate: 429 when its address failed too often lately, at all or for this name, else a counted 404. */
    public function refuse(Request $request, string $name): never
    {
        self::limit($this->addressKey($request), self::ADDRESS_FAILURES_PER_MINUTE);
        self::limit($this->failureKey($request, $name), self::FAILURES_PER_MINUTE);
        RateLimiter::hit($this->addressKey($request), 60);
        RateLimiter::hit($this->failureKey($request, $name), 60);
        abort(404);
    }

    /** Counts an authenticated request of any kind against its site or its GitHub connection. */
    public function authenticated(SiteRepository|GithubConnection $for): void
    {
        [$key, $perMinute] = $for instanceof GithubConnection
            ? ['hooks:connection:'.$for->id, self::CONNECTION_PER_MINUTE]
            : ['hooks:authenticated:'.$for->site_id, self::AUTHENTICATED_PER_MINUTE];
        self::limit($key, $perMinute);
        RateLimiter::hit($key, 60);
    }

    /** Counts a request that is about to start a deploy against its site; call it right before deploy(). */
    public function throttle(SiteRepository $repository): void
    {
        if (($wait = $this->countDeploy($repository)) !== null) {
            abort(429, '', ['Retry-After' => $wait]);
        }
    }

    /**
     * throttle() for a caller that words the refusal itself, the AI's deploy
     * tool: it shares the hooks' six a minute (D9). Counts the deploy and
     * returns null, or the seconds until there is room, counting nothing.
     */
    public function countDeploy(SiteRepository $repository): ?int
    {
        $key = 'hooks:site:'.$repository->site_id;
        if (RateLimiter::tooManyAttempts($key, self::PER_SITE_PER_MINUTE)) {
            return RateLimiter::availableIn($key);
        }
        RateLimiter::hit($key, 60);

        return null;
    }

    private static function limit(string $key, int $perMinute): void
    {
        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            abort(429, '', ['Retry-After' => RateLimiter::availableIn($key)]);
        }
    }

    /** Deploys an authenticated push to one site, or says why not. */
    public function push(SiteRepository $repository, GithubPush $push): JsonResponse
    {
        if ($push->deleted) {
            return self::answer(202, 'ignored_deleted');
        }
        if ($push->branch !== $repository->branch) {
            return self::answer(202, 'ignored_branch');
        }
        if (! $repository->auto_deploy) {
            return self::answer(202, 'ignored_auto_deploy');
        }
        if ($push->commit === null) {
            return self::answer(400, 'malformed');
        }
        if (! $repository->isConnected()) {
            return self::answer(409, 'not_connected');
        }

        // A redelivery of one already deployed is answered and dropped. The
        // delivery id is a header the signature doesn't cover, so the same
        // signed body under another id is a duplicate too: GitHub's own
        // redelivery keeps the id, and a replay can't change the body.
        if (WebhookDelivery::keptWithoutSite($repository->site_id, $push->delivery, $push->body)) {
            return self::answer(202, 'duplicate');
        }
        $seen = [];
        try {
            DB::transaction(function () use (&$seen, $push, $repository): void {
                foreach (WebhookDelivery::keys($repository->site_id, $push->delivery, $push->body) as $key) {
                    $seen[] = WebhookDelivery::create(['delivery_id' => $key, 'site_id' => $repository->site_id, 'received_at' => now()])->id;
                }
            });
        } catch (UniqueConstraintViolationException) {
            return self::answer(202, 'duplicate');
        }
        try {
            // Counted here, not before: only this request starts a deploy.
            $this->throttle($repository);
            $response = $this->deploy($repository, Deployment::WEBHOOK, $push->commit);
        } catch (Throwable $e) {
            // Nothing was deployed, so GitHub's redelivery may try again.
            WebhookDelivery::destroy($seen);

            throw $e;
        }
        if ($response->getStatusCode() !== 202) {
            WebhookDelivery::destroy($seen);
        }

        return $response;
    }

    /**
     * Starts the deploy and answers for it. There's no one to show a
     * notification to here, so the agent being away or refusing is answered
     * with a status the caller (GitHub's delivery log, a script) can read.
     */
    public function deploy(SiteRepository $repository, string $trigger, ?string $commit = null): JsonResponse
    {
        if (! $repository->isConnected()) {
            return self::answer(409, 'not_connected');
        }
        try {
            $deployment = $this->start->run($repository->site, $trigger, $commit);
        } catch (Halt) {
            return self::answer(503, 'unavailable');
        } catch (AgentException $e) {
            report($e);

            return self::answer(502, 'refused');
        }

        return self::answer(202, match (true) {
            $deployment->status !== Deployment::WAITING => 'deploying',
            $repository->usesGithub() => 'queued',
            default => 'waiting',
        });
    }

    public static function answer(int $status, string $key): JsonResponse
    {
        return new JsonResponse(['message' => __("zimam.hooks.{$key}")], $status);
    }

    private function failureKey(Request $request, string $name): string
    {
        return 'hooks:failures:'.sha1($request->ip().'|'.$name);
    }

    private function addressKey(Request $request): string
    {
        return 'hooks:address:'.AddressKey::of($request);
    }
}
