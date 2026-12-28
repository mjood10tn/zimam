<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Who a per-address limit counts. An IPv6 caller usually holds a whole /64
 * and can send from any address in it, so its network is what counts.
 */
final class AddressKey
{
    public static function of(Request $request): string
    {
        $ip = (string) $request->ip();
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16) {
            $ip = bin2hex(substr($packed, 0, 8));
        }

        return sha1($ip);
    }
}
