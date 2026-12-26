<?php

namespace App\Mcp\Tools;

use App\Agent\AgentClient;
use App\Agent\Commands\LogsList;
use App\Agent\Commands\LogsRead;
use App\Filament\Pages\Logs;
use App\Models\AiConnection;
use App\Support\PanelLog;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

/** The log sources the Logs page and a site's Logs tab offer (§11.1), and one source's archives. */
final class ListLogs extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'site' => $schema->string()->description(__('zimam.ai.tools.list_logs.site')),
            'source' => $schema->string()->description(__('zimam.ai.tools.list_logs.source')),
        ];
    }

    protected function rules(): array
    {
        return ['site' => ['string'], 'source' => ['string']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $site = isset($input['site']) ? $this->site($input['site']) : null;
        $ids = $site === null ? array_keys(Logs::serverSources()) : $site->logSources();
        $asked = $input['source'] ?? null;
        if ($asked !== null) {
            if (! in_array($asked, $ids, true)) {
                throw ValidationException::withMessages(['source' => __('zimam.ai.unknown_source')]);
            }
            $ids = [$asked];
        }

        return ['sources' => array_map(fn (string $id): array => [
            'source' => $id,
            'label' => Logs::label($id),
            // Each file source is a question to the agent, so only the one asked for is listed: null is unknown.
            'archives' => match (true) {
                $id === PanelLog::SOURCE || (new LogsRead($id))->isJournal() => [],
                $asked === null => null,
                default => array_map(
                    fn (array $archive): array => ['name' => $archive['name'], 'size' => $archive['size'], 'modified' => self::time($archive['modified'])],
                    app(AgentClient::class)->call(new LogsList($id, $site?->name))->data['archives'] ?? [],
                ),
            },
        ], $ids)];
    }
}
