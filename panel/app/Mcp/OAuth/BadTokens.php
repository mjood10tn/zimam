<?php

namespace App\Mcp\OAuth;

use App\Support\AddressKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The limit on requests with a bad token or code, per address (D9). As in
 * HookGate, only a request that failed is counted or gets the 429: AI tools
 * share their provider's addresses, so a stranger there must not hold back
 * the owner's tool.
 */
final class BadTokens
{
    public const PER_MINUTE = 60;

    /** Counts a request that failed, or answers 429 when its address had too many. */
    public static function count(Request $request): void
    {
        $key = 'ai:bad-tokens:'.AddressKey::of($request);
        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            abort(429, __('zimam.ai.limits.requests'), ['Retry-After' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);
    }
}
