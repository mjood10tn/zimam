<?php

namespace App\Http\Controllers\Ai;

use App\Filament\Actions\ConfirmsPassword;
use App\Mcp\AiAccess;
use App\Mcp\OAuth\ReturnAddress;
use App\Mcp\Permissions;
use App\Models\AiConnection;
use App\Models\User as Owner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Bridge\Client;
use Laravel\Passport\Bridge\ClientRepository;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Bridge\User;
use Laravel\Passport\ClientRepository as Clients;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page where the owner decides what a connecting AI tool may do (D1).
 * Passport checks the request and keeps it in the session. Which tool this
 * is and where the owner goes next are read from there, never from the form.
 */
final class ApproveController
{
    /** The address of the page, to come back to after a wrong password. */
    private const ADDRESS = 'ai.authorize_address';

    /** @param array<string, mixed> $parameters what Passport gives its page */
    public function show(array $parameters): Response
    {
        $request = request();
        $client = $parameters['client'];
        $host = self::returnHost(self::pending($request));
        $tool = AiConnection::connected()->firstWhere('oauth_client_id', $client->getKey());
        $cameBack = $request->session()->get(self::ADDRESS) === $request->fullUrl();
        $request->session()->put(self::ADDRESS, $request->fullUrl());

        return response()->view('ai.authorize', [
            'name' => $client->name,
            'host' => $host,
            'known' => ReturnAddress::isKnown($host),
            'authToken' => $parameters['authToken'],
            'boxes' => match (true) {
                // The boxes before a wrong password, also when none was
                // ticked. Not those of another tool, opened at that moment.
                $cameBack && $request->session()->hasOldInput('permissions') => Permissions::fromForm((array) $request->old('permissions')),
                // What the owner took away since must not come back by itself.
                $tool !== null => Permissions::fromArray($tool->permissions),
                default => Permissions::defaults(),
            },
        ]);
    }

    public function connect(Request $request, AiAccess $access, Clients $clients, ClientRepository $bridge, ApproveAuthorizationController $passport, ResponseInterface $response): Response
    {
        $asked = self::asked($request);
        if ($asked === null) {
            return self::refuse('out_of_date', 409);
        }
        $error = ConfirmsPassword::error($request->input('password'));
        if ($error !== null) {
            return self::back($request, 'password', $error);
        }

        return DB::transaction(function () use ($request, $access, $clients, $bridge, $passport, $response, $asked): Response {
            // Asked again: turned off since the middleware asked, it would leave this tool connected.
            abort_unless($access->enabled(), 404);
            // So too after an account recovery: the password above was checked against the one read before it.
            if (Owner::whereKey($request->user()->getKey())->value('password') !== $request->user()->getAuthPassword()) {
                return self::refuse('out_of_date', 409);
            }
            // Looked up again: it may have expired or been disconnected while the page was open.
            $client = $clients->findActive($asked->getClient()->getIdentifier());
            if ($client === null) {
                return self::refuse('out_of_date', 409);
            }
            $others = AiConnection::connected()->where('oauth_client_id', '!=', $client->getKey())->count();
            if ($others >= AiAccess::MAX_TOOLS) {
                return self::back($request, 'tools', __('zimam.ai.connect.too_many', ['max' => AiAccess::MAX_TOOLS]));
            }

            // Stored only now (D3). The request then names the stored client:
            // for one that isn't, Passport compares the return address with
            // the registered ones again, and a new localhost port fails.
            $stored = $bridge->persistClientEntity($asked->getClient());
            $asked->setClient($stored);
            $request->session()->put('authRequest', serialize($asked));

            $boxes = Permissions::fromForm((array) $request->input('permissions'));
            // A tool that connects again keeps the name the owner may have given it.
            $tool = AiConnection::firstOrNew(
                ['oauth_client_id' => $stored->getIdentifier()],
                ['name' => $stored->getName(), 'permissions' => []],
            );
            $tool->fill([
                'user_id' => $request->user()->getKey(),
                'return_host' => self::returnHost($asked),
                'approved_at' => now(),
                'disconnected_at' => null,
            ])->save();
            $access->setPermissions($tool, $boxes);
            $access->revokeTokens($tool);

            return $passport->approve($request, $response);
        });
    }

    /** Cancel: the tool hears that the owner refused, and nothing was stored. */
    public function cancel(Request $request, DenyAuthorizationController $passport, ResponseInterface $response): Response
    {
        return self::asked($request) === null ? self::refuse('out_of_date', 409) : $passport->deny($request, $response);
    }

    /** The page without its form, saying why. */
    public static function refuse(string $why, int $status): Response
    {
        return response()->view('ai.authorize', ['refused' => __("zimam.ai.connect.{$why}")], $status);
    }

    /**
     * The request the form is about, or null when the form isn't the last
     * page that was opened. Passport compares too, but it ends the other
     * page's request when they differ.
     */
    private static function asked(Request $request): ?AuthorizationRequest
    {
        $sent = $request->input('auth_token');
        $token = $request->session()->get('authToken');

        return is_string($sent) && is_string($token) && hash_equals($token, $sent) ? self::pending($request) : null;
    }

    /** Read as Passport's controllers read it. */
    private static function pending(Request $request): ?AuthorizationRequest
    {
        $asked = unserialize((string) $request->session()->get('authRequest'), ['allowed_classes' => [
            AuthorizationRequest::class, Client::class, Scope::class, User::class,
        ]]);

        return $asked instanceof AuthorizationRequest ? $asked : null;
    }

    /** Where this request goes back to. Without an address it has one only when the app registered one. */
    private static function returnHost(AuthorizationRequest $asked): string
    {
        return ReturnAddress::host($asked->getRedirectUri() ?? Arr::first((array) $asked->getClient()->getRedirectUri()));
    }

    /** Back to the page with the boxes alone: the session table isn't encrypted, so the password never goes there. */
    private static function back(Request $request, string $about, string $error): RedirectResponse
    {
        return redirect($request->session()->get(self::ADDRESS))
            ->withInput(['permissions' => (array) $request->input('permissions')])
            ->withErrors([$about => $error]);
    }
}
