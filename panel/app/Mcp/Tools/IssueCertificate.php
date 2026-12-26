<?php

namespace App\Mcp\Tools;

use App\Actions\IssueCertificate as Issue;
use App\Models\AiConnection;
use App\Models\Certificate;
use App\Models\Site;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The site's Issue certificate button, there only while the site has none or the last try failed. */
final class IssueCertificate extends ZimamTool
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
            $this->needsIdle($site);
            if (! in_array($site->certificate?->status, [null, Certificate::FAILED], true)) {
                $this->refuse('site', 'has_certificate');
            }
            $this->needsAgent();

            return $this->started(app(Issue::class)->run($site));
        });
    }
}
