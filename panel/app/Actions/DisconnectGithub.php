<?php

namespace App\Actions;

use App\Github\GithubApi;
use App\Github\GithubError;
use App\Github\GithubErrorKind;
use App\Models\GithubConnection;

/**
 * Forgets a GitHub account: takes the app off it on GitHub, then deletes the
 * connection with its private key, also when GitHub doesn't answer. The app's
 * registration stays on GitHub, which has no API to delete it.
 */
final class DisconnectGithub
{
    public function __construct(private readonly GithubApi $api, private readonly RefreshGithubConnection $refresh) {}

    /** @return bool false when the app may still be installed on GitHub */
    public function run(GithubConnection $connection): bool
    {
        $uninstalled = true;
        try {
            // One that isn't known here may be on GitHub all the same.
            $id = $connection->isInstalled() ? $connection->installation_id : ($this->refresh->installation($connection)['installation_id'] ?? null);
            if ($id !== null) {
                $this->api->asApp($connection, 'DELETE', "/app/installations/{$id}");
            }
        } catch (GithubError $e) {
            if ($e->kind !== GithubErrorKind::NotFound) {
                report($e);
                $uninstalled = false;
            }
        }
        $connection->delete();

        return $uninstalled;
    }
}
