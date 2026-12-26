<?php

namespace App\Mcp\Tools;

use App\Actions\ChangeDomains;
use App\Models\AiConnection;
use App\Models\Domain;
use App\Models\Site;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

/** The Domains tab's Add: the site's whole list with one more name. */
final class AddDomain extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return [...$this->siteSchema($schema), 'domain' => $schema->string()->required()->description(__('zimam.ai.tools.add_domain.domain'))];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'domain' => ['required', 'string', 'max:253']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $id = $this->site($input['site'])->id;

        // The list is read and sent with nobody else in between.
        return $this->alone("site:{$id}", function () use ($input): array {
            $site = $this->site($input['site']);
            $this->needsIdle($site);
            $this->needsAgent();
            if ($site->aliases()->count() >= Site::MAX_ALIASES) {
                throw ValidationException::withMessages(['domain' => __('zimam.domains.validation.too_many', ['max' => Site::MAX_ALIASES])]);
            }
            $domain = trim($input['domain']);
            if (($error = Domain::newNameError($domain, $site)) !== null) {
                throw ValidationException::withMessages(['domain' => $error]);
            }

            return $this->started(app(ChangeDomains::class)->run($site, [...$site->aliasNames(), $domain]));
        });
    }
}
