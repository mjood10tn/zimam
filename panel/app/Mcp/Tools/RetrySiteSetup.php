<?php

namespace App\Mcp\Tools;

use App\Actions\RetrySiteSetup as Retry;
use App\Models\AiConnection;
use App\Models\Site;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The Retry button of a site whose setup failed. */
final class RetrySiteSetup extends ZimamTool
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
        $site = $this->site($input['site']);
        if ($site->status !== Site::FAILED) {
            $this->refuse('site', 'nothing_to_retry');
        }
        if ($site->deleteFailed()) {
            $this->refuse('site', 'delete_failed');
        }
        $this->needsAgent();

        return $this->started(app(Retry::class)->run($site));
    }
}
