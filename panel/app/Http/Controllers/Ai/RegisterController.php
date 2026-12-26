<?php

namespace App\Http\Controllers\Ai;

use App\Mcp\OAuth\ReturnAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Passport\ClientRepository;

/**
 * Registers an AI app without storing it (D3): the id it gets holds its name
 * and return addresses, encrypted with the panel's key. The limits here keep
 * that id short enough for the sign-in link.
 */
final class RegisterController
{
    public const MAX_ADDRESSES = 5;

    public const MAX_NAME_LENGTH = 64;

    public function __invoke(Request $request, ClientRepository $clients): JsonResponse
    {
        $addresses = $request->input('redirect_uris');
        if (! is_array($addresses) || $addresses === [] || count($addresses) > self::MAX_ADDRESSES) {
            return self::refuse(__('zimam.ai.return_address.count', ['max' => self::MAX_ADDRESSES]));
        }
        $addresses = array_values($addresses);
        foreach ($addresses as $address) {
            $error = is_string($address) ? ReturnAddress::error($address) : __('zimam.ai.return_address.not_allowed');
            if ($error !== null) {
                return self::refuse($error);
            }
        }
        $name = self::name($request->input('client_name')) ?: ReturnAddress::host($addresses[0]);

        return new JsonResponse([
            'client_id' => $clients->createStatelessAuthorizationCodeGrantClient($name, $addresses),
            'client_id_issued_at' => now()->getTimestamp(),
            'client_name' => $name,
            'redirect_uris' => $addresses,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => 'mcp:use',
        ], 201);
    }

    /**
     * The app's own claim, so without control, invisible and
     * direction-changing characters, which could disguise the text around it.
     */
    private static function name(mixed $name): string
    {
        $name = is_string($name) ? preg_replace('/[\p{C}\p{Z}]+/u', ' ', mb_scrub($name)) : '';

        return trim(Str::substr(trim((string) $name), 0, self::MAX_NAME_LENGTH));
    }

    private static function refuse(string $why): JsonResponse
    {
        return new JsonResponse(['error' => 'invalid_redirect_uri', 'error_description' => $why], 400);
    }
}
