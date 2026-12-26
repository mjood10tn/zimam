<?php

namespace App\Mcp\Tools;

use App\Actions\CreateDatabase as Create;
use App\Models\AiConnection;
use App\Models\Database;
use App\Models\ServerService;
use App\Models\Site;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

/** The Databases page's New database, under the site's prefix. */
final class CreateDatabase extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return [...$this->siteSchema($schema), 'suffix' => $schema->string()->required()->description(__('zimam.ai.tools.create_database.suffix'))];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'suffix' => ['required', 'string']];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $site = $this->site($input['site']);
        $this->needsAgent();
        if (! ServerService::isInstalled(ServerService::MYSQL)) {
            $this->refuse('suffix', 'needs_mysql');
        }
        if ($site->status !== Site::ACTIVE) {
            throw ValidationException::withMessages(['site' => __("zimam.sites.not_ready.{$site->status}")]);
        }
        $name = Database::prefixFor($site->name).$input['suffix'];
        // newNameError() sees the whole name only, so the suffix is checked by itself.
        $error = preg_match(Database::SUFFIX_PATTERN, $input['suffix']) === 1
            ? Database::newNameError($name)
            : __('zimam.databases.validation.suffix');
        if ($error !== null) {
            throw ValidationException::withMessages(['suffix' => $error]);
        }

        return $this->started(app(Create::class)->run($site, $input['suffix'])) + ['database' => $name];
    }
}
