<?php

namespace App\Http\Middleware\Ai;

use App\Mcp\OAuth\BadTokens;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards /oauth/token: only the sign-in code and its refresh token get
 * tokens (D3), and what fails counts as a bad token (D9). Passport always
 * turns the client credentials grant on, so it is refused here.
 */
final class AllowTwoGrants
{
    private const GRANTS = ['authorization_code', 'refresh_token'];

    public function handle(Request $request, Closure $next): Response
    {
        // The same reading of the body that Passport gets. Laravel's input() also looks in the query.
        $grant = ((array) app(ServerRequestInterface::class)->getParsedBody())['grant_type'] ?? null;
        $response = in_array($grant, self::GRANTS, true) ? $next($request) : new JsonResponse([
            'error' => 'unsupported_grant_type',
            'error_description' => __('zimam.ai.grants'),
        ], 400);
        if ($response->isClientError()) {
            BadTokens::count($request);
        }

        return $response;
    }
}
