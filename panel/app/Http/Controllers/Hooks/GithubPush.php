<?php

namespace App\Http\Controllers\Hooks;

use Illuminate\Http\Request;

/** What Zimam reads of a push event, for a site's own webhook and for the GitHub App's. Read it only once the signature is checked. */
final class GithubPush
{
    private const BRANCH_PREFIX = 'refs/heads/';

    private const COMMIT_PATTERN = '/^[0-9a-f]{40}\z/';

    /**
     * @param  string  $delivery  GitHub's id of the delivery
     * @param  string  $body  the raw body, as it was signed
     * @param  ?string  $branch  null when something else was pushed, a tag for example
     * @param  ?string  $commit  null when the event names none that could be deployed
     * @param  ?int  $repositoryId  only the app's webhook needs it, like the installation
     * @param  ?int  $installationId  only an app's events have one
     */
    private function __construct(
        public readonly string $delivery,
        public readonly string $body,
        public readonly ?string $branch,
        public readonly bool $deleted,
        public readonly ?string $commit,
        public readonly ?int $repositoryId,
        public readonly ?int $installationId,
    ) {}

    /** Null when it is malformed. */
    public static function from(Request $request): ?self
    {
        $body = $request->getContent();
        $delivery = (string) $request->header('X-GitHub-Delivery', '');
        $payload = json_decode($body, true, 64);
        if ($delivery === '' || strlen($delivery) > 255 || ! is_array($payload) || ! is_string($payload['ref'] ?? null)) {
            return null;
        }
        $commit = $payload['after'] ?? null;
        $repositoryId = $payload['repository']['id'] ?? null;
        $installationId = $payload['installation']['id'] ?? null;

        return new self(
            $delivery,
            $body,
            str_starts_with($payload['ref'], self::BRANCH_PREFIX) ? substr($payload['ref'], strlen(self::BRANCH_PREFIX)) : null,
            ($payload['deleted'] ?? false) === true,
            is_string($commit) && preg_match(self::COMMIT_PATTERN, $commit) === 1 ? $commit : null,
            is_int($repositoryId) ? $repositoryId : null,
            is_int($installationId) ? $installationId : null,
        );
    }
}
