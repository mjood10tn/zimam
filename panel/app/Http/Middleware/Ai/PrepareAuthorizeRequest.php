<?php

namespace App\Http\Middleware\Ai;

use App\Http\Controllers\Ai\ApproveController;
use App\Mcp\OAuth\ReturnAddress;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the GET of /oauth/authorize, the link that opens the approval page
 * (D3). Anyone can write such a link and send it to the owner, so a link can
 * do no more than show the page or an error.
 */
final class PrepareAuthorizeRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $query = $request->query();
        $address = $query['redirect_uri'] ?? null;
        // Passport's library still takes PKCE's plain method. The encoding,
        // because the session keeps the request as JSON.
        $good = mb_check_encoding($query, 'UTF-8')
            && ($query['response_type'] ?? null) === 'code'
            && isset($query['code_challenge'])
            && ($query['code_challenge_method'] ?? null) === 'S256'
            && ($address === null || (is_string($address) && ReturnAddress::error($address) === null));
        if (! $good) {
            return self::refuse();
        }

        // Always ask: Passport skips the page for a tool that has a token
        // already. This also replaces prompt=login, which signs the owner out.
        $request->merge(['prompt' => 'consent']);
        $response = $next($request);

        // Passport refuses in JSON, or by sending the browser to the link's own address.
        return $response->isClientError() || $response->isRedirection() ? self::refuse() : $response;
    }

    private static function refuse(): Response
    {
        return ApproveController::refuse('refused', 400);
    }
}
