<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Moves the code and the state that GitHub sends back out of the address
 * before anything can keep it: the session stores the address of the last
 * page and, at a sign-in, the one to return to. The code can be exchanged for
 * the app's private key.
 */
final class TakeGithubCode
{
    public const ATTRIBUTE = 'github.callback';

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(self::ATTRIBUTE, [$request->query('code'), $request->query('state')]);
        $request->query->replace();
        $request->server->set('QUERY_STRING', '');
        $request->server->set('REQUEST_URI', "/{$request->path()}");

        return $next($request);
    }
}
