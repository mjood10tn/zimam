<?php

namespace App\Github;

use App\Actions\RefreshGithubConnection;
use App\Models\GithubConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;
use SensitiveParameter;

/**
 * Connects a GitHub account: the owner's browser posts a manifest to GitHub,
 * GitHub makes a private app in that account and sends the browser back with
 * a code, and the code is exchanged once for the app's private key.
 */
final class ManifestFlow
{
    /** Where GitHub sends the app's events, on this panel. */
    public const HOOK_PATH = 'hooks/github-app';

    /** GitHub's own limit for the whole flow. */
    private const VALID_SECONDS = 3600;

    /** GitHub's limit for an app's name, which is unique across all of GitHub. */
    private const MAX_NAME_LENGTH = 34;

    public function __construct(private readonly GithubApi $api, private readonly RefreshGithubConnection $refresh) {}

    /** Why no account can be connected, or null. The request says whether the panel has HTTPS, as in AiAccess::blocker(). */
    public function blocker(): ?string
    {
        return request()->isSecure() ? null : __('zimam.github.blocker.https');
    }

    /**
     * Opens an attempt, and gives the form that the browser posts to GitHub.
     *
     * @param  ?string  $organization  null for the owner's personal account
     * @return array{url: string, manifest: string}
     */
    public function start(?string $organization): array
    {
        if (($blocker = $this->blocker()) !== null) {
            throw new LogicException($blocker);
        }
        if ($organization !== null && ! GithubConnection::isValidLogin($organization)) {
            throw new LogicException('Not a GitHub login.');
        }
        $state = bin2hex(random_bytes(32));
        // Not in the session: a request that runs beside this one would save it back without the attempt.
        Cache::put(self::key($state), ['user' => auth()->id(), 'session' => self::sessionHash(), 'organization' => $organization], self::VALID_SECONDS);

        return [
            'url' => GithubConnection::settingsUrl($organization)."/apps/new?state={$state}",
            'manifest' => json_encode($this->manifest(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ];
    }

    /**
     * Ends the attempt that $state belongs to, and stores the app that $code stands for.
     *
     * @throws ConnectFailed when there is no connection to go on with
     */
    public function finish(#[SensitiveParameter] mixed $code, #[SensitiveParameter] mixed $state): GithubConnection
    {
        $attempt = is_string($state) ? $this->take($state) : null;
        if ($attempt === null || ! is_string($code) || $code === '') {
            throw new ConnectFailed(__('zimam.github.failed.expired'));
        }
        try {
            $app = self::appFields($this->api->send('POST', '/app-manifests/'.rawurlencode($code).'/conversions'));
        } catch (GithubError $e) {
            report($e);

            throw new ConnectFailed(__('zimam.github.failed.exchange'), GithubConnection::settingsUrl($attempt['organization']).'/apps');
        }
        $connection = $this->store($app);
        try {
            $this->refresh->setWebhookToJson($connection);
        } catch (GithubError $e) {
            // Tried again when the installation is found.
            report($e);
        }

        return $connection;
    }

    /** @return array<string, mixed> */
    private function manifest(): array
    {
        return [
            'name' => self::name(request()->getHost()),
            'url' => url('/'),
            'hook_attributes' => ['url' => url(self::HOOK_PATH), 'active' => true],
            'redirect_url' => route('github.callback'),
            'setup_url' => route('github.installed'),
            // Back to the page, too, after the owner changes the allowed repositories.
            'setup_on_update' => true,
            'public' => false,
            'request_oauth_on_install' => false,
            'default_permissions' => ['contents' => 'read', 'metadata' => 'read'],
            'default_events' => ['push'],
        ];
    }

    /** The panel's host and four random characters, since the name may be taken. The owner can change it on GitHub. */
    private static function name(string $host): string
    {
        $end = ' '.bin2hex(random_bytes(2));

        return rtrim(substr("Zimam {$host}", 0, self::MAX_NAME_LENGTH - strlen($end)), '.-').$end;
    }

    /**
     * The open attempt with this state, or null when there is none, or it is
     * another user's or another session's. It is used up before anything else
     * happens.
     *
     * @return ?array{user: int, session: string, organization: ?string}
     */
    private function take(#[SensitiveParameter] string $state): ?array
    {
        $key = self::key($state);
        $attempt = Cache::get($key);
        if ($attempt === null || $attempt['user'] !== auth()->id() || ! hash_equals($attempt['session'], self::sessionHash())) {
            return null;
        }
        // Two callbacks can both have read it: add() lets one through.
        if (! Cache::add("{$key}.used", true, self::VALID_SECONDS)) {
            return null;
        }
        Cache::forget($key);

        return $attempt;
    }

    /** Only the state's hash is kept. */
    private static function key(#[SensitiveParameter] string $state): string
    {
        return 'github.attempt.'.hash('sha256', $state);
    }

    /** The panel gives a session a new id only at a sign-in. */
    private static function sessionHash(): string
    {
        return hash('sha256', session()->getId());
    }

    /**
     * What is kept of GitHub's answer: all but the client secret. The owner is
     * whoever GitHub says, not the account that was chosen here.
     *
     * @param  array<mixed>  $answer
     * @return array<string, int|string>
     */
    private static function appFields(#[SensitiveParameter] array $answer): array
    {
        $app = [
            'app_id' => $answer['id'] ?? null,
            'client_id' => $answer['client_id'] ?? null,
            'slug' => $answer['slug'] ?? null,
            'html_url' => $answer['html_url'] ?? null,
            'account_id' => $answer['owner']['id'] ?? null,
            'account_login' => $answer['owner']['login'] ?? null,
            'account_type' => $answer['owner']['type'] ?? null,
            'private_key' => $answer['pem'] ?? null,
            'webhook_secret' => $answer['webhook_secret'] ?? null,
        ];
        foreach ($app as $field => $value) {
            if (in_array($field, ['app_id', 'account_id'], true) ? ! is_int($value) : (! is_string($value) || $value === '')) {
                throw new GithubError(GithubErrorKind::Unexpected);
            }
        }

        return $app;
    }

    /**
     * One connection per account. One that is installed stays, also when
     * GitHub can't say now whether it still is, and so does one whose key
     * GitHub refuses, since it may be installed. Any other is replaced.
     *
     * @param  array<string, int|string>  $app
     *
     * @throws ConnectFailed when the old one stays
     */
    private function store(#[SensitiveParameter] array $app): GithubConnection
    {
        $refuse = fn (string $why): ConnectFailed => new ConnectFailed(
            __("zimam.github.failed.{$why}", ['account' => $app['account_login']]),
            (new GithubConnection($app))->appUrl(),
        );
        $old = GithubConnection::firstWhere('account_id', $app['account_id']);
        if ($old !== null) {
            try {
                $this->refresh->run($old);
            } catch (GithubError $e) {
                report($e);
                if ($e->kind === GithubErrorKind::Unauthorized) {
                    throw $refuse('refused');
                }
            }
        }
        try {
            return DB::transaction(function () use ($app): GithubConnection {
                GithubConnection::where('account_id', $app['account_id'])->whereNull('installation_id')->delete();

                return GithubConnection::create($app);
            });
        } catch (UniqueConstraintViolationException) {
            throw $refuse('connected');
        }
    }
}
