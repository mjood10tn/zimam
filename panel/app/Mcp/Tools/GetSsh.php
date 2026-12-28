<?php

namespace App\Mcp\Tools;

use App\Agent\Commands\SshStatus;
use App\Models\AiConnection;
use App\Settings\PanelSettings;

/** SSH as the server has it, else the last settings the panel saved; never a default given as known. */
final class GetSsh extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        $status = $this->ask(new SshStatus);
        $ssh = $status ?? app(PanelSettings::class)->savedSsh();

        return [
            'current' => $status !== null,
            'password_auth' => $ssh['password_auth'] ?? null,
            'root_login' => $ssh['root_login'] ?? null,
            'ports' => $ssh['ports'] ?? null,
            'max_auth_tries' => $ssh['max_auth_tries'] ?? null,
            'login_grace_seconds' => $ssh['login_grace_seconds'] ?? null,
        ];
    }
}
