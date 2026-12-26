<?php

namespace Tests\Support\Ai;

use App\Mcp\Tools\ZimamTool;
use App\Models\AiConnection;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** A tool that does what the test says. Its class name decides which of the catalogue's tools it stands in for. */
abstract class ScriptedTool extends ZimamTool
{
    /** @param Closure(array<string, mixed>, AiConnection): array<string, mixed> $script */
    public function __construct(private Closure $script) {}

    public function schema(JsonSchema $schema): array
    {
        return ['count' => $schema->integer()->description('A number.')];
    }

    protected function rules(): array
    {
        return ['count' => ['integer', 'max:5']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        return ($this->script)($input, $connection);
    }
}
