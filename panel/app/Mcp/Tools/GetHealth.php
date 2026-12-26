<?php

namespace App\Mcp\Tools;

use App\Mcp\Health;
use App\Mcp\Permissions;
use App\Models\AiConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Is anything wrong (D5)? */
final class GetHealth extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['hours' => $schema->integer()->min(1)->max(168)->default(24)->description(__('zimam.ai.tools.get_health.hours'))];
    }

    protected function rules(): array
    {
        return ['hours' => ['integer', 'between:1,168']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        return Health::for(Permissions::fromArray($connection->permissions), (int) ($input['hours'] ?? 24));
    }
}
