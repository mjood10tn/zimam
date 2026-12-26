<?php

use App\Http\Controllers\Ai\ApproveController;
use App\Http\Controllers\Ai\MetadataController;
use App\Http\Controllers\Ai\RegisterController;
use App\Http\Middleware\Ai\AllowTwoGrants;
use App\Http\Middleware\Ai\AuthenticateAiConnection;
use App\Http\Middleware\Ai\EnsureAiAccessIsOn;
use App\Http\Middleware\Ai\LimitAiBody;
use App\Http\Middleware\Ai\PrepareAuthorizeRequest;
use App\Http\Middleware\Ai\ThrottleAiConnection;
use App\Http\Middleware\NoStorePanelPages;
use App\Mcp\ZimamServer;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\AuthorizationController;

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

    // The tools. The group's two checks run first: the package's own
    // middleware would answer before any that is added to its route.
    Mcp::web('mcp', ZimamServer::class)->middleware([AuthenticateAiConnection::class, ThrottleAiConnection::class]);

    // The approval page (D1). The owner's browser opens it, so it keeps the
    // IP allowlist and has what guards every panel page: the session with its
    // form check, the sign-in and two-factor authentication.
    Route::middleware([
        'web', 'panel:admin', NoStorePanelPages::class, AuthenticateSession::class, DisableBladeIconComponents::class,
        DispatchServingFilamentEvent::class, Authenticate::class, EnsureMultiFactorAuthenticationIsEnabled::class,
    ])->group(function (): void {
        Route::get('oauth/authorize', [AuthorizationController::class, 'authorize'])
            ->middleware(PrepareAuthorizeRequest::class)->name('passport.authorizations.authorize');
        Route::post('oauth/authorize', [ApproveController::class, 'connect'])->name('passport.authorizations.approve');
        Route::delete('oauth/authorize', [ApproveController::class, 'cancel'])->name('passport.authorizations.deny');
    });

    // Any other method. The router's own 405 would show that the address exists while AI access is off.
    foreach ([
        'mcp' => ['POST'],
        '.well-known/oauth-protected-resource' => ['GET', 'HEAD'],
        '.well-known/oauth-protected-resource/mcp' => ['GET', 'HEAD'],
        '.well-known/oauth-authorization-server' => ['GET', 'HEAD'],
        'oauth/register' => ['POST'],
        'oauth/token' => ['POST'],
        'oauth/authorize' => ['GET', 'HEAD', 'POST', 'DELETE'],
    ] as $path => $methods) {
        Route::match(array_values(array_diff(Router::$verbs, $methods)), $path, fn () => abort(405, '', ['Allow' => implode(', ', $methods)]));
    }
});
