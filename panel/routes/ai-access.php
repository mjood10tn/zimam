<?php

use App\Http\Controllers\Ai\MetadataController;
use App\Http\Controllers\Ai\RegisterController;
use App\Http\Middleware\Ai\AllowTwoGrants;
use App\Http\Middleware\Ai\EnsureAiAccessIsOn;
use App\Http\Middleware\Ai\LimitAiBody;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Controllers\AccessTokenController;

/*
 * The addresses AI apps use (D3). Outside the web group, like the hooks: an
 * AI app has no session, cookies or CSRF token. Not Mcp::oauthRoutes(): its
 * metadata answers on any path, and its registration takes plain http to any
 * host. The names are the ones laravel/mcp and Passport look for.
 */
Route::middleware([EnsureAiAccessIsOn::class, LimitAiBody::class])->group(function (): void {
    Route::get('.well-known/oauth-protected-resource', [MetadataController::class, 'resource']);
    // laravel/mcp's 401 header fills in {path}.
    Route::get('.well-known/oauth-protected-resource/{path}', [MetadataController::class, 'resource'])
        ->where('path', 'mcp')->name('mcp.oauth.protected-resource.nested');
    Route::get('.well-known/oauth-authorization-server', [MetadataController::class, 'server']);
    Route::post('oauth/register', RegisterController::class)->middleware('throttle:ai-register')->name('mcp.oauth.register');
    Route::post('oauth/token', [AccessTokenController::class, 'issueToken'])->middleware(AllowTwoGrants::class)->name('passport.token');

    // The owner's browser, so it keeps the IP allowlist. The approval page takes this place.
    Route::get('oauth/authorize', fn () => abort(501))->name('passport.authorizations.authorize');

    // Any other method. The router's own 405 would show that the address exists while AI access is off.
    foreach ([
        '.well-known/oauth-protected-resource' => ['GET', 'HEAD'],
        '.well-known/oauth-protected-resource/mcp' => ['GET', 'HEAD'],
        '.well-known/oauth-authorization-server' => ['GET', 'HEAD'],
        'oauth/register' => ['POST'],
        'oauth/token' => ['POST'],
        'oauth/authorize' => ['GET', 'HEAD'],
    ] as $path => $methods) {
        Route::match(array_values(array_diff(Router::$verbs, $methods)), $path, fn () => abort(405, '', ['Allow' => implode(', ', $methods)]));
    }
});
