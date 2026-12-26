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
            'site' => $schema->string()->required()->description(__('zimam.ai.tools.list_deployments.site')),
            'limit' => $schema->integer()->min(1)->max(self::MAX_LIMIT)->default(self::LIMIT)->description(__('zimam.ai.tools.list_deployments.limit')),
        ];
    }

    protected function rules(): array
    {
        return ['site' => ['required', 'string'], 'limit' => ['integer', 'between:1,'.self::MAX_LIMIT]];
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
