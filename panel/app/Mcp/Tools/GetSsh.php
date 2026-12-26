<?php

namespace App\Mcp\Tools;

use App\Agent\Commands\SshStatus;
use App\Models\AiConnection;
use App\Settings\PanelSettings;

/** What Server security shows of SSH: the server's settings, or the last the panel saved. */
final class GetSsh extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        $status = $this->ask(new SshStatus);
        $ssh = $status ?? app(PanelSettings::class)->ssh();

        return [
            'current' => $status !== null,
            'password_auth' => $ssh['password_auth'],
            'root_login' => $ssh['root_login'],
            'ports' => $ssh['ports'],
            'max_auth_tries' => $ssh['max_auth_tries'],
            'login_grace_seconds' => $ssh['login_grace_seconds'],
        ];
    }
}
