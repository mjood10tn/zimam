<?php

namespace App\Mcp\Tools;

use App\Filament\Widgets\Warnings;
use App\Mcp\LogText;
use App\Models\AiConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** A site, with what its own page says needs attention. */
final class GetSite extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['site' => $schema->string()->required()->description(__('zimam.ai.tools.get_site.site'))];
    }

    protected function rules(): array
    {
        return ['site' => ['required', 'string']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $site = $this->site($input['site']);

        return ListSites::summary($site, $connection) + [
            // Errors of jobs stand in them, which can hold a deploy URL.
            'warnings' => array_map(fn (array $warning): array => [
                'severity' => $warning['severity'],
                'title' => $warning['title'],
                'detail' => LogText::mask($warning['detail']),
            ], Warnings::forSite($site)),
        ];
    }
}
