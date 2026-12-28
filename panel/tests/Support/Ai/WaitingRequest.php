<?php

namespace Tests\Support\Ai;

use App\Models\AiConnection;
use App\Models\AiRequest;
use App\Models\Site;
use App\Models\User;
use Laravel\Passport\ClientRepository;

/** A request with fields to type, for the tests that open every page of the panel: its page needs one in the address. */
final class WaitingRequest
{
    public static function create(User $user, ?Site $site = null): AiRequest
    {
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/api/mcp/auth_callback'], confidential: false);
        $tool = AiConnection::create([
            'oauth_client_id' => $client->getKey(), 'user_id' => $user->id, 'name' => 'Claude', 'return_host' => 'claude.ai',
            'permissions' => ['env' => 'write'], 'approved_at' => now(),
        ]);
        $request = $tool->requests()->make([
            'tool' => 'set_env_values', 'arguments' => ['site' => $site->name ?? 'gone', 'keys' => ['API_KEY', 'hint']],
            'status' => AiRequest::OPEN, 'expires_at' => now()->addHour(),
        ]);
        $request->target()->associate($site);
        $request->save();

        return $request;
    }
}
