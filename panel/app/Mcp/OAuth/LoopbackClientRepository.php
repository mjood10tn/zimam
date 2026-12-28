<?php

namespace App\Mcp\OAuth;

use Laravel\Passport\Bridge\Client;
use Laravel\Passport\Bridge\ClientRepository;
use League\OAuth2\Server\Entities\ClientEntityInterface;

/**
 * Finds the app a request names, with two rules Passport lacks.
 *
 * Only an app the owner approved, so one that is stored, gets as far as
 * having a code or a refresh token read. Reading one takes 100,000 rounds of
 * key derivation, and anyone can register, so a stranger could otherwise
 * keep every panel process busy.
 *
 * It also lets an app on the owner's computer come back on another port of
 * http://localhost. Claude Code listens on a new port each time, and the
 * OAuth library ignores the port only for 127.0.0.1 and [::1] (D3).
 */
final class LoopbackClientRepository extends ClientRepository
{
    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        if (request()->routeIs('passport.token') && ! $this->clients->findActive($clientIdentifier)?->exists) {
            return null;
        }
        $client = parent::getClientEntity($clientIdentifier);
        // Only the query: that is where the sign-in names its address.
        $asked = request()->query('redirect_uri');
        if (! $client instanceof Client || ! is_string($asked) || ($path = self::localhostPath($asked)) === null) {
            return $client;
        }
        $registered = (array) $client->getRedirectUri();
        if (in_array($asked, $registered, true) || ! in_array($path, array_map(self::localhostPath(...), $registered), true)) {
            return $client;
        }

        // Passport's own class: the session holds the client, and Passport unserializes no other.
        return new Client($client->getIdentifier(), $client->getName(), [...$registered, $asked], $client->isConfidential(), $client->provider, $client->grantTypes);
    }

    /** What follows the port in an http://localhost address, or null for any other address. */
    private static function localhostPath(string $uri): ?string
    {
        return ReturnAddress::error($uri) === null && preg_match('~\Ahttp://localhost(?::\d+)?(?<path>(?:[/?].*)?)\z~', $uri, $parts) === 1
            ? $parts['path']
            : null;
    }
}
