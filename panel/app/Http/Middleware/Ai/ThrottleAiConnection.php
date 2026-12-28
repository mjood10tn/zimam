<?php

namespace App\Http\Middleware\Ai;

use App\Mcp\CurrentConnection;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps AI tools from making the panel slow (D9): so many requests a minute
 * for each, and two at once for all, as the panel has five processes and the
 * owner's browser needs some. The limit on write calls is in ZimamTool,
 * where the AI gets to read it.
 */
final class ThrottleAiConnection
{
    public const PER_MINUTE = 60;

    private const SLOTS = ['ai-slot-0', 'ai-slot-1'];

    /**
     * When a slot ends by itself, because its process died. A hung agent
     * holds one question for up to 37 seconds (SocketAgentClient), and no
     * tool may ask it more than three in a call, as get_health does.
     */
    private const SLOT_SECONDS = 120;

    public function __construct(private readonly CurrentConnection $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = 'ai:requests:'.$this->current->id();
        if (RateLimiter::hit($key, 60) > self::PER_MINUTE) {
            abort(429, __('zimam.ai.limits.requests'), ['Retry-After' => RateLimiter::availableIn($key)]);
        }
        foreach (self::SLOTS as $slot) {
            $lock = Cache::lock($slot, self::SLOT_SECONDS);
            if (! $lock->get()) {
                continue;
            }
            try {
                return $next($request);
            } finally {
                $lock->release();
            }
        }
        abort(429, __('zimam.ai.limits.busy'), ['Retry-After' => 1]);
    }
}
