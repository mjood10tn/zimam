<?php

namespace App\Mcp\OAuth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use phpseclib3\Crypt\RSA;
use RuntimeException;

/** The key pair that signs access tokens. Made in a web request, so not by passport:keys. */
final class SigningKeys
{
    /** Makes both keys, once. A pair already there stays: replacing it would sign out every tool. */
    public static function ensure(): void
    {
        $private = Passport::keyPath('oauth-private.key');
        $public = Passport::keyPath('oauth-public.key');

        // Locked, so two requests never leave one half of each pair.
        Cache::lock('zimam.ai.keys', 120)->block(60, function () use ($private, $public): void {
            clearstatcache();
            if (is_file($private) && is_file($public)) {
                return;
            }
            // phpseclib 3 or 4, whichever Composer installed, as Passport's KeysCommand does.
            $rsa = class_exists(RSA::class) ? RSA::class : \phpseclib4\Crypt\RSA::class;
            $key = $rsa::createKey(4096);
            self::write($private, (string) $key);
            self::write($public, (string) $key->getPublicKey());
        });
    }

    /** Written whole under another name, then renamed, and never readable by another user. */
    private static function write(string $path, #[\SensitiveParameter] string $key): void
    {
        $temporary = $path.'.'.Str::random(8);
        $mask = umask(0077);
        try {
            // 0600: league's CryptKey raises an error for a public key with 0644.
            if (file_put_contents($temporary, $key) === false || ! chmod($temporary, 0600) || ! rename($temporary, $path)) {
                throw new RuntimeException("Could not write {$path}.");
            }
        } finally {
            // Still there only when the chmod or the rename failed: it holds the key.
            if (is_file($temporary)) {
                unlink($temporary);
            }
            umask($mask);
        }
    }
}
