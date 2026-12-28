<?php

namespace App\Mcp\Tools;

use App\Models\AiConnection;
use App\Models\Deployment;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** A site's deployments, newest first. */
final class ListDeployments extends ZimamTool
{
    private const LIMIT = 20;

    private const MAX_LIMIT = 50;

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->siteSchema($schema),
            ...$this->limitSchema($schema, self::LIMIT, self::MAX_LIMIT),
        ];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), ...$this->limitRules(self::MAX_LIMIT)];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $site = $this->site($input['site']);
        [$deployments, $more] = $this->newest($site->deployments()->latest('id'), (int) ($input['limit'] ?? self::LIMIT));

        return ['deployments' => $deployments->map(fn (Deployment $deployment): array => [
            'id' => $deployment->id,
            'commit' => $deployment->commit,
            'trigger' => $deployment->trigger,
            'status' => $deployment->status,
            'created_at' => self::time($deployment->created_at),
            'started_at' => self::time($deployment->started_at),
            'finished_at' => self::time($deployment->finished_at),
            'job' => $deployment->agent_job_id,
        ])->all(), 'more' => $more];
    }
}
