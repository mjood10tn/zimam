<?php

namespace App\Http\Controllers\Ai;

use App\Mcp\AiAccess;
use Illuminate\Http\JsonResponse;

/** How an AI app finds out where to sign in (D3). Public facts only: anyone can read them. */
final class MetadataController
{
    /** What the tokens are for. The panel has one such address, so the root path names it too. */
    public function resource(AiAccess $access): JsonResponse
    {
        return new JsonResponse([
            'resource' => $access->url(),
            'authorization_servers' => [url('/')],
            'scopes_supported' => ['mcp:use'],
        ]);
    }

    public function server(): JsonResponse
    {
        return new JsonResponse([
            'issuer' => url('/'),
            'authorization_endpoint' => route('passport.authorizations.authorize'),
            'token_endpoint' => route('passport.token'),
            'registration_endpoint' => route('mcp.oauth.register'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => ['mcp:use'],
        ]);
    }
}
