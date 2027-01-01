<?php

namespace App\Actions;

use App\Github\GithubApi;
use App\Github\GithubError;
use App\Github\GithubErrorKind;
use App\Models\GithubConnection;
use Carbon\CarbonImmutable;

/**
 * Reads from GitHub how a connection stands: the only place that does. The
 * installation is the one on the account that owns the app, so nothing an
 * address or a request says can point it at another.
 */
final class RefreshGithubConnection
{
    private const PER_PAGE = 100;

    public function __construct(private readonly GithubApi $api) {}

    /**
     * Stores what GitHub answers.
     *
     * @throws GithubError when GitHub didn't say; then nothing stored has changed. A refused key is no answer
     *                     either: a wrong server clock causes one, and the app may still be installed.
     */
    public function run(GithubConnection $connection): void
    {
        $installation = $this->installation($connection);
        if ($installation === null) {
            $connection->update(['installation_id' => null, 'suspended_at' => null, 'checked_at' => now()]);

            return;
        }
        if ($connection->installation_id !== $installation['installation_id']) {
            try {
                $this->setWebhookToJson($connection);
            } catch (GithubError $e) {
                // Worth waiting for: the next run finds the installation again and asks again.
                if ($e->mayRetry()) {
                    throw $e;
                }
                report($e);
            }
        }
        $connection->update([...$installation, 'checked_at' => now()]);
    }

    /** GitHub sends an app's events as a form unless asked otherwise, and a manifest can't ask. */
    public function setWebhookToJson(GithubConnection $connection): void
    {
        $this->api->asApp($connection, 'PATCH', '/app/hook/config', ['content_type' => 'json']);
    }

    /**
     * What GitHub has now, stored nowhere. Null when the app isn't installed, or GitHub no longer knows it.
     *
     * @return ?array{installation_id: int, account_login: string, repository_selection: string, suspended_at: ?CarbonImmutable}
     *
     * @throws GithubError
     */
    public function installation(GithubConnection $connection): ?array
    {
        try {
            $all = $this->api->asApp($connection, 'GET', '/app/installations', ['per_page' => self::PER_PAGE]);
        } catch (GithubError $e) {
            return $e->kind === GithubErrorKind::NotFound ? null : throw $e;
        }
        foreach ($all as $entry) {
            if (($entry['account']['id'] ?? null) !== $connection->account_id) {
                continue;
            }
            $id = $entry['id'] ?? null;
            $login = $entry['account']['login'] ?? null;
            $selection = $entry['repository_selection'] ?? null;
            $suspended = $entry['suspended_at'] ?? null;
            if (! is_int($id) || ! is_string($login)
                || ! in_array($selection, [GithubConnection::ALL_REPOSITORIES, GithubConnection::SELECTED_REPOSITORIES], true)
                || ($suspended !== null && (! is_string($suspended) || strtotime($suspended) === false))) {
                throw new GithubError(GithubErrorKind::Unexpected);
            }

            return [
                'installation_id' => $id,
                'account_login' => $login,
                'repository_selection' => $selection,
                'suspended_at' => $suspended === null ? null : CarbonImmutable::parse($suspended)->utc(),
            ];
        }
        // shortcut: one page. A private app has at most one installation; page through only if a public app is ever supported.
        if (count($all) >= self::PER_PAGE) {
            throw new GithubError(GithubErrorKind::Unexpected);
        }

        return null;
    }
}
