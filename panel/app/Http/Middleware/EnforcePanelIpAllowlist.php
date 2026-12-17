<?php

namespace App\Http\Middleware;

use App\Settings\PanelSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

final class EnforcePanelIpAllowlist
{
    private const LOOPBACK = ['127.0.0.0/8', '::1'];

    public function __construct(private PanelSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        // GitHub's webhook and the deploy URL come from GitHub's or a CI's
        // addresses, and authenticate by signature or token, with a
        // throttle instead (R02-D11, OQ2). Settings says so.
        if ($request->is('hooks/*')) {
            return $next($request);
        }

        $allowlist = $this->settings->panelIpAllowlist();

        // getClientIp() is the TCP peer: no proxy is trusted (global rule 13).
        $ip = (string) $request->getClientIp();

        // The upgrade's health check asks GET /up from the server itself. It
        // returns no data, so loopback may always read it. Nothing else is
        // exempt: not HEAD, not other paths, not other addresses (v0.8.1 OQ1).
        if ($request->isMethod('GET') && $request->is('up') && IpUtils::checkIp($ip, self::LOOPBACK)) {
            return $next($request);
        }

        if ($allowlist !== [] && ! IpUtils::checkIp($ip, $allowlist)) {
            abort(403);
        }

        return $next($request);
    }
}
