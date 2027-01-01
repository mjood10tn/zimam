<?php

namespace App\Github;

use App\Models\GithubConnection;
use Illuminate\Contracts\Encryption\DecryptException;

/** The short-lived RS256 token a GitHub App signs to speak as itself. */
final class AppJwt
{
    public static function for(GithubConnection $connection): string
    {
        try {
            // @: a broken key must not become a warning whose trace holds it.
            $key = @openssl_pkey_get_private($connection->private_key);
        } catch (DecryptException) {
            $key = false;
        }
        // GitHub allows 10 minutes; 60 seconds back covers a clock that runs fast.
        $now = now()->getTimestamp();
        $unsigned = self::encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']))
            .'.'.self::encode(json_encode(['iat' => $now - 60, 'exp' => $now + 540, 'iss' => $connection->client_id]));
        $signed = $key !== false && @openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256);
        // OpenSSL keeps its errors in a queue that a later, unrelated call would read.
        while (openssl_error_string() !== false) {
        }
        if (! $signed) {
            throw new GithubError(GithubErrorKind::Unauthorized);
        }

        return $unsigned.'.'.self::encode($signature);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
