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
        return [
            'count' => $schema->integer()->description('A number.'),
            'note' => $schema->string()->description('Text that may be empty.'),
            'tags' => $schema->array()->description('Texts that may be empty.'),
            'lines' => $schema->array()->description('Objects with a name, and a text that may be empty.'),
        ];
    }

    protected function rules(): array
    {
        return ['count' => ['integer', 'max:5'], 'note' => ['string'], 'tags' => ['array'], 'tags.*' => ['string'], 'lines' => ['array'], 'lines.*.name' => ['string'], 'lines.*.text' => ['string']];
    }

    protected function mayBeBlank(): array
    {
        return ['note', 'tags.*', 'lines.*.text'];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        return ($this->script)($input, $connection);
    }
}
