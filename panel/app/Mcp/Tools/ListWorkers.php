<?php

namespace App\Mcp\Tools;

use App\Mcp\LogText;
use App\Models\AiConnection;
use App\Models\SiteWorker;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** A site's queue workers, as last saved. */
final class ListWorkers extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['site' => $schema->string()->required()->description(__('zimam.ai.tools.list_workers.site'))];
    }

    protected function rules(): array
    {
        return ['site' => ['required', 'string']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $workers = $this->site($input['site'])->workers()->orderBy('id')->get();

        return ['workers' => $workers->map(function (SiteWorker $worker): array {
            $spec = $worker->spec() + ['status' => $worker->status];
            // A command may call a deploy URL.
            if (isset($spec['command'])) {
                $spec['command'] = LogText::mask($spec['command']);
            }

            return $spec;
        })->all()];
    }
}
