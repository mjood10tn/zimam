<?php

namespace App\Http\Controllers\Hooks;

use App\Models\SiteRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /hooks/github/{site}: GitHub's webhook (R02-D11, A10). The signature
 * is checked first, over the raw body, whatever its content type, so only a
 * caller holding the secret learns anything: that the content type must be
 * application/json (415), that a push was ignored (202) or malformed (400).
 * A push to the site's branch, with auto-deploy on, deploys its commit, or
 * the head when a deploy of the site already waits (StartDeployment); the
 * answer comes once the job is submitted, well inside GitHub's 10 seconds.
 * Only that push counts toward the site's deploys a minute; pings and
 * ignored events count toward the higher limit for authenticated requests.
 *
 * While the site uses the GitHub connection its pushes come through the
 * GitHub App's webhook (GithubAppWebhookController). GitHub may still have
 * this one from before, so a push here only says so, and deploys once.
 */
final class GithubWebhookController
{
    public function __invoke(Request $request, HookGate $gate, string $site): JsonResponse
    {
        $repository = $gate->repository($site);
        if (! HookGate::isSigned($request, $repository?->webhook_secret) || $repository === null) {
            $gate->refuse($request, $site);
        }
        $gate->authenticated($repository);

        if (! HookGate::isJson($request)) {
            return HookGate::answer(415, 'json_only');
        }

        return match ($request->header('X-GitHub-Event')) {
            'ping' => HookGate::answer(200, 'pong'),
            'push' => $this->push($request, $gate, $repository),
            default => HookGate::answer(202, 'ignored_event'),
        };
    }

    private function push(Request $request, HookGate $gate, SiteRepository $repository): JsonResponse
    {
        if ($repository->usesGithub()) {
            return HookGate::answer(202, 'ignored_github');
        }
        $push = GithubPush::from($request);

        return $push === null ? HookGate::answer(400, 'malformed') : $gate->push($repository, $push);
    }
}
