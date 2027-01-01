<?php

namespace App\Mcp\Tools;

use App\Mcp\LogText;
use App\Models\AiConnection;
use App\Models\GithubConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** A site's repository and deploy settings: never the webhook secret or the deploy URL. */
final class GetRepository extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->siteSchema($schema);
    }

    protected function rules(): array
    {
        return $this->siteRules();
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $repository = $this->site($input['site'])->repository;
        // One that is read through the GitHub connection has no key that counts, and no page to add one on.
        $key = $repository?->usesGithub() ? null : $repository;

        return [
            'connected' => $repository?->isConnected() ?? false,
            'source' => $repository?->isConnected() ? $repository->source : null,
            'github_account' => $repository?->isConnected() && $repository->usesGithub()
                ? GithubConnection::where('account_id', $repository->github_account_id)->value('account_login')
                : null,
            'repository' => $repository?->repository,
            'branch' => $repository?->branch,
            'public_key' => $key?->deploy_key_public,
            'key_fingerprint' => $key?->deploy_key_fingerprint,
            'key_page' => $key?->keyPageUrl(),
            'auto_deploy' => $repository?->auto_deploy,
            'run_composer' => $repository?->run_composer,
            'keep_releases' => $repository?->keep_releases,
            // A script may call a deploy URL.
            'deploy_script' => $repository === null ? null : LogText::mask((string) $repository->deploy_script),
        ];
    }
}
