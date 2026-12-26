<?php

namespace App\Http\Middleware\Ai;

use App\Mcp\AiAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Hides every AI address while AI access is off, and over plain HTTP, where tokens must not travel (D3). */
final class EnsureAiAccessIsOn
{
    public function __construct(private readonly AiAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->isSecure() && $this->access->enabled(), 404);

        return $next($request);
    }
}
