<?php

namespace App\Providers;

use App\Http\Controllers\Ai\ApproveController;
use App\Mcp\CurrentConnection;
use App\Mcp\OAuth\LoopbackClientRepository;
use App\Notifications\Channels\MailChannel as RedactingMailChannel;
use App\Settings\PanelSettings;
use App\Support\AddressKey;
use App\Support\AuthFailureLog;
use App\Support\DisplayTime;
use DateInterval;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Auth\Events\Failed;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Bridge\ClientRepository;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance per request, so the display zone is read once.
        $this->app->scoped(PanelSettings::class);
        // Which AI tool this request is for: never the last request's.
        $this->app->scoped(CurrentConnection::class);
        // Passport only issues tokens to AI tools: its own pages and routes stay off (D9).
        Passport::ignoreRoutes();
        Passport::$deviceCodeGrantEnabled = false;
        $this->app->bind(ClientRepository::class, LoopbackClientRepository::class);
        // A mail server's refusal names the sign-in, which nothing may keep (D9).
        $this->app->bind(MailChannel::class, RedactingMailChannel::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // A failed password is logged for fail2ban's zimam-panel jail (R06-D6).
        Event::listen(Failed::class, fn () => app(AuthFailureLog::class)->record('password', request()->ip()));
        // Filament's tables and entries show times in the panel's display zone.
        FilamentTimezone::set(fn (): string => DisplayTime::zone());
        // Mail templates are Markdown: text from the agent or a site must not become a link or an image.
        Markdown::withSecuredEncoding();
        // What an AI tool gets (D9): short access, refreshed while in use; an
        // unapproved registration stops working after a day.
        Passport::tokensExpireIn(new DateInterval('PT1H'));
        Passport::refreshTokensExpireIn(new DateInterval('P90D'));
        Passport::statelessClientsExpireIn(new DateInterval('P1D'));
        RateLimiter::for('ai-register', fn (Request $request): Limit => Limit::perHour(10)->by(AddressKey::of($request)));
        Passport::authorizationView(fn (array $parameters): Response => app(ApproveController::class)->show($parameters));
        Passport::tokensCan(['mcp:use' => __('zimam.ai.scope')]);
    }
}
