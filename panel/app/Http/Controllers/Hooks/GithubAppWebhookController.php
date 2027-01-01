<?php

namespace App\Http\Controllers\Hooks;

use App\Jobs\CheckGithubConnection;
use App\Models\GithubConnection;
use App\Models\SiteRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * POST /hooks/github-app: the events of every GitHub App this panel made
 * (v1.2.0). The app is named in a header, and its secret signs the raw body;
 * nothing is parsed before that is checked. A push deploys every site that
 * uses the repository and the branch with auto-deploy on, by the rules of a
 * site's own webhook (HookGate::push). Repositories are told apart by GitHub's
 * id, so a renamed one still deploys.
 *
 * Whether the app is installed, and on what, is only ever read from GitHub's
 * API: those events queue that, and what they say is not used.
 */
final class GithubAppWebhookController
{
    /** A positive number that fits an integer. The header is the caller's text. */
    private const APP_ID_PATTERN = '/^[1-9][0-9]{0,17}\z/';

    public function __invoke(Request $request, HookGate $gate): JsonResponse
    {
        $header = (string) $request->header('X-GitHub-Hook-Installation-Target-ID', '');
        // No app has the id 0, so a malformed one goes the way of an unknown one.
        $appId = preg_match(self::APP_ID_PATTERN, $header) === 1 ? (int) $header : 0;
        $connection = GithubConnection::firstWhere('app_id', $appId);
        if (! HookGate::isSigned($request, $connection?->webhook_secret) || $connection === null) {
            $gate->refuse($request, "github-app/{$appId}");
        }
        $gate->authenticated($connection);

        return match ($request->header('X-GitHub-Event')) {
            'ping' => HookGate::answer(200, 'pong'),
            'push' => $this->push($request, $gate, $connection),
            'installation', 'installation_repositories' => $this->check($connection),
            default => HookGate::answer(202, 'ignored_event'),
        };
    }

    /** GitHub wants an answer within 10 seconds, and asking it can take longer. */
    private function check(GithubConnection $connection): JsonResponse
    {
        CheckGithubConnection::dispatch($connection->id);

        return HookGate::answer(202, 'checking');
    }

    private function push(Request $request, HookGate $gate, GithubConnection $connection): JsonResponse
    {
        if (! HookGate::isJson($request)) {
            return HookGate::answer(415, 'json_only');
        }
        $push = GithubPush::from($request);
        if ($push === null || $push->repositoryId === null) {
            return HookGate::answer(400, 'malformed');
        }
        if ($push->installationId === null || $push->installationId !== $connection->installation_id) {
            return HookGate::answer(202, 'ignored_installation');
        }
        if ($push->deleted) {
            return HookGate::answer(202, 'ignored_deleted');
        }
        if ($push->commit === null) {
            return HookGate::answer(400, 'malformed');
        }
        $repositories = $connection->repositories()
            ->where('github_repository_id', $push->repositoryId)
            ->where('branch', $push->branch)
            ->where('auto_deploy', true)
            ->with('site')
            ->get();
        if ($repositories->isEmpty()) {
            return HookGate::answer(202, 'ignored_no_site');
        }

        // 503 wins over 429, and 429 over 202. A site that started keeps its
        // delivery, so a redelivery starts only the ones that didn't.
        return match ($repositories->max(fn (SiteRepository $repository): int => $this->deploy($gate, $repository, $push))) {
            202 => HookGate::answer(202, 'every_site'),
            429 => HookGate::answer(429, 'some_limited'),
            default => HookGate::answer(503, 'some_unavailable'),
        };
    }

    /** What became of one site: 202, 429 or 503. It never throws, since the next site has its own turn. */
    private function deploy(HookGate $gate, SiteRepository $repository, GithubPush $push): int
    {
        try {
            $gate->authenticated($repository);
            $status = $gate->push($repository, $push)->getStatusCode();
        } catch (HttpExceptionInterface $e) {
            $status = $e->getStatusCode();
        } catch (Throwable $e) {
            report($e);
            $status = 503;
        }

        return in_array($status, [202, 429], true) ? $status : 503;
    }
}
