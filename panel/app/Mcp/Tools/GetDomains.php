<?php

namespace App\Mcp\Tools;

use App\Models\AiConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** A site's Domains tab. */
final class GetDomains extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['site' => $schema->string()->required()->description(__('zimam.ai.tools.get_domains.site'))];
    }

    protected function rules(): array
    {
        return ['site' => ['required', 'string']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $site = $this->site($input['site']);
        $certificate = $site->certificate;

        return [
            'main' => $site->primaryDomain?->hostname,
            'extra' => $site->aliasNames(),
            // Whether the extra names redirect to the main one, or serve the site.
            'redirect' => $site->redirect_aliases,
            'certificate' => $certificate === null ? null : ['status' => $certificate->status, 'expires_at' => self::time($certificate->expires_at)],
        ];
    }
}
