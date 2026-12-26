<?php

namespace App\Mcp\Tools;

use App\Agent\AgentClient;
use App\Agent\Commands\SiteReleases;
use App\Models\AiConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The releases a site keeps, as the agent lists them (site.releases). */
final class ListReleases extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['site' => $schema->string()->required()->description(__('zimam.ai.tools.list_releases.site'))];
    }

    protected function rules(): array
    {
        return ['site' => ['required', 'string']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $site = $this->site($input['site']);
        // As the Deployments tab: without a repository there is nothing to ask for.
        $connected = $site->repository?->isConnected() ?? false;
        $data = $connected ? app(AgentClient::class)->call(new SiteReleases($site->name))->data : [];

        return [
            'connected' => $connected,
            'releases' => array_map(fn (array $release): array => [
                'id' => $release['id'],
                'commit' => $release['commit'] ?? null,
                'created_at' => self::time($release['created'] ?? null),
                'active' => $release['active'],
            ], $data['releases'] ?? []),
            'missing' => $data['missing'] ?? [],
            'unlisted' => $data['unlisted'] ?? [],
        ];
    }
}
