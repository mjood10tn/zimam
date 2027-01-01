<?php

use App\Github\Feature;
use App\Http\Middleware\EnforcePanelIpAllowlist;
use App\Http\Middleware\ForbidFraming;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use League\OAuth2\Server\Exception\OAuthServerException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // GitHub's webhooks and the deploy URL: outside the web group, so
        // they get no session, cookies or CSRF check (R02-D11). The addresses
        // AI apps use are the same (v1.1.0 D3).
        then: function (): void {
            Route::group([], __DIR__.'/../routes/hooks.php');
            Route::group([], __DIR__.'/../routes/ai-access.php');
            if (Feature::available()) {
                Route::group([], __DIR__.'/../routes/github.php');
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The panel IP allowlist (§7.2) guards every request first, the
        // setup page and Livewire's update requests included; only the
        // hooks, which authenticate by signature or token (OQ2), the six
        // addresses AI apps call (v1.1.0 D3), and GET /up from loopback, the
        // upgrade health check (v0.8.1 OQ1), are exempt.
        $middleware->prepend(EnforcePanelIpAllowlist::class);
        $middleware->append(ForbidFraming::class);
        // The client's address is the TCP peer as Nginx passes it, rewritten
        // by realip only in Cloudflare mode; no proxy header is ever read
        // (R06-D8, global rule 10).
        $middleware->remove(TrustProxies::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            // An AI app reads JSON, whatever it said it accepts. Not a 404:
            // while AI access is off, that must look like any other.
            fn (Request $request, Throwable $e) => $request->is('api/*') || $request->expectsJson()
                || (in_array($request->path(), EnforcePanelIpAllowlist::AI_PATHS, true) && ! $e instanceof NotFoundHttpException),
        );
        // Passport reports one for each bad token, so a stranger could fill the log.
        $exceptions->dontReport(OAuthServerException::class);
    })->create();
