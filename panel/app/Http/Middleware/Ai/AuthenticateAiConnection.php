<?php

namespace App\Http\Middleware\Ai;

use App\Mcp\CurrentConnection;
use App\Mcp\OAuth\BadTokens;
use App\Models\AiConnection;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\AccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets in the tools the owner connected (D3). Each request checks the token
 * and the connection's row, so Disconnect works at once.
 */
final class AuthenticateAiConnection
{
    public function __construct(private readonly CurrentConnection $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        // An app without a token yet: the 401 tells it where to get one. It
        // is no bad token, and isn't counted. The app shares its provider's
        // addresses, so a stranger's bad tokens must not keep it from connecting.
        abort_if(blank($request->bearerToken()), 401);

        $connection = $this->connection();
        if ($connection === null) {
            BadTokens::count($request);
            abort(401);
        }

        // At most once a minute, so reading doesn't mean writing each time.
        if ($connection->last_used_at === null || $connection->last_used_at->lte(now()->subMinute())) {
            $connection->update(['last_used_at' => now(), 'last_used_ip' => $request->ip()]);
        }
        // The owner is who acts, so the jobs are created by the owner.
        Auth::shouldUse('ai');
        $this->current->set($connection);

        return $next($request);
    }

    /** The connection of the request's token, or null when either is no longer good. */
    private function connection(): ?AiConnection
    {
        $user = Auth::guard('ai')->user();
        $token = $user?->currentAccessToken();
        if (! $token instanceof AccessToken || ! $token->can('mcp:use')) {
            return null;
        }

        return AiConnection::connected()
            ->where('oauth_client_id', $token->oauth_client_id)
            ->where('user_id', $user->getKey())
            ->first();
    }
}
