<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Forbids every other site to frame the panel, so a page can't trick the
 * owner into clicking through it (R07-D15). The panel sets it rather than
 * Nginx, so it also holds before the panel has a certificate.
 */
final class ForbidFraming
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");

        return $response;
    }
}
