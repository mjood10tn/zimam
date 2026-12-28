<?php

namespace App\Mcp\Tools;

use App\Actions\RetrySiteSetup as Retry;
use App\Models\AiConnection;
use App\Models\Site;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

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
        return $this->onSite($input['site'], function (Site $site): array {
            if ($site->status !== Site::FAILED) {
                $this->refuse('site', 'nothing_to_retry');
            }
            if ($site->deleteFailed()) {
                $this->refuse('site', 'delete_failed');
            }
            // A second retry would wait, and giving up on it would mark the site failed.
            if ($site->hasUnfinishedJob()) {
                throw ValidationException::withMessages(['site' => __('zimam.sites.busy').' '.__('zimam.ai.follow_job')]);
            }
            $this->needsAgent();

            return $this->started(app(Retry::class)->run($site));
        });
    }
}
