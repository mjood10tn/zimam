<?php

namespace App\Http\Middleware\Ai;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Refuses a body over 256 KiB from an AI app (D9), and a request that Passport can't read. */
final class LimitAiBody
{
    public const MAX_BYTES = 256 * 1024;

    public function handle(Request $request, Closure $next): Response
    {
        // The declared length too: PHP leaves a multipart body out of getContent().
        $size = max((int) $request->server('CONTENT_LENGTH'), strlen($request->getContent()));
        abort_if($size > self::MAX_BYTES, 413);

        // Passport can't read a request with a broken query, an impossible port
        // or an upload that PHP refused. It would fail with a 500 and a log
        // entry each time, which any stranger could cause.
        $readable = mb_check_encoding((string) $request->server('QUERY_STRING'), 'UTF-8')
            && $request->getPort() <= 65535
            && $request->files->count() === 0;
        abort_unless($readable, 400);

        return $next($request);
    }
}
