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

    /** Control, invisible and direction-changing characters, spaces, and the letters, marks and symbols that draw nothing. */
    private const BLANK = '\p{C}\p{Z}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{1D159}\x{E0100}-\x{E01EF}';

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
        $name = self::cleanName($request->input('client_name'));
        if ($name === '') {
            $name = ReturnAddress::host($addresses[0]);
        }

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

    /** The app's own claim, so without what could hide it or disguise the text around it. The owner's rename goes through it too. */
    public static function cleanName(mixed $name): string
    {
        $name = is_string($name) ? preg_replace('/['.self::BLANK.']+/u', ' ', mb_scrub($name)) : '';
        // Marks pile up on one letter without end, down over the host on the approval page.
        $name = preg_replace('/(\p{M}{2})\p{M}+/u', '$1', (string) $name);

        return trim(Str::substr(trim((string) $name), 0, self::MAX_NAME_LENGTH));
    }

    private static function refuse(string $why): JsonResponse
    {
        return new JsonResponse(['error' => 'invalid_redirect_uri', 'error_description' => $why], 400);
    }
}
