<?php

use App\Filament\Pages\Github;
use App\Http\Controllers\Github\CallbackController;
use App\Http\Middleware\NoStorePanelPages;
use App\Http\Middleware\TakeGithubCode;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

/*
 * Where GitHub sends the owner's browser back. Not exempt from the panel's IP
 * allowlist, and behind what guards every panel page: the session, the
 * sign-in and two-factor authentication. TakeGithubCode comes first, so
 * nothing after it sees the code in the address.
 */
Route::middleware([
    TakeGithubCode::class, 'web', 'panel:admin', NoStorePanelPages::class, AuthenticateSession::class, DisableBladeIconComponents::class,
    DispatchServingFilamentEvent::class, Authenticate::class, EnsureMultiFactorAuthenticationIsEnabled::class,
])->group(function (): void {
    Route::get('github/callback', CallbackController::class)->name('github.callback');
    // After an installation or a change to it. Anyone can write such an address,
    // so nothing in it is read: the page asks GitHub.
    Route::get('github/installed', fn (): RedirectResponse => redirect()->to(Github::getUrl()))->name('github.installed');
});
