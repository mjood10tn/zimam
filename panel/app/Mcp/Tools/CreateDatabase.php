<?php

namespace App\Mcp\Tools;

use App\Actions\CreateDatabase as Create;
use App\Actions\SyncMysql;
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
        return $this->onSite($input['site'], function (Site $site) use ($input): array {
            $this->needsAgent();
            if (! ServerService::isInstalled(ServerService::MYSQL)) {
                $this->refuse('suffix', 'needs_mysql');
            }
            if ($site->status !== Site::ACTIVE) {
                throw ValidationException::withMessages(['site' => __("zimam.sites.not_ready.{$site->status}")]);
            }
            $name = Database::prefixFor($site->name).$input['suffix'];
            // newNameError() sees the whole name only, so the suffix is checked by itself.
            if (preg_match(Database::SUFFIX_PATTERN, $input['suffix']) !== 1) {
                throw ValidationException::withMessages(['suffix' => __('zimam.databases.validation.suffix')]);
            }
            $error = Database::newNameError($name);
            // The row may be of a database removed outside the panel: ask as the
            // site's Database tab does, then look again.
            if ($error !== null && ! Database::changing()) {
                app(SyncMysql::class)->runForSite($site);
                $error = Database::newNameError($name);
            }
            if ($error !== null) {
                throw ValidationException::withMessages(['suffix' => $error]);
            }

            return $this->started(app(Create::class)->run($site, $input['suffix'])) + ['database' => $name];
        });
    }
}
