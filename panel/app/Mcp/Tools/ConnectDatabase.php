<?php

namespace App\Mcp\Tools;

use App\Actions\ConnectService;
use App\Actions\SyncMysql;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ConnectsAService;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\ServerService;
use App\Models\SiteCredential;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use SensitiveParameter;

/** The Database tab's new password and Write to .env, in one. */
final class ConnectDatabase extends ApprovalTool
{
    use ConnectsAService;

    private static function kind(): string
    {
        return SiteCredential::MYSQL;
    }

    public function schema(JsonSchema $schema): array
    {
        return [...$this->siteSchema($schema), 'database' => $schema->string()->description(__('zimam.ai.tools.connect_database.database'))];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'database' => ['string']];
    }

    public function check(array $input): array
    {
        $site = $this->site($input['site']);
        $this->needsIdle($site);
        $this->needsAgent();
        if (! ServerService::isInstalled(ServerService::MYSQL)) {
            $this->refuse('site', 'needs_mysql');
        }
        // As the tab does on opening, but not while a job works on the rows.
        if (! Database::changing() && ! app(SyncMysql::class)->runForSite($site)) {
            $this->refuse('database', 'connect_service.databases_unread');
        }
        $names = $site->databases()->where('status', Database::ACTIVE)->orderBy('name')->pluck('name')->all();
        $database = $input['database'] ?? (count($names) === 1 ? $names[0] : null);
        match (true) {
            $names === [] => $this->refuse('database', 'connect_service.no_database'),
            $database === null => $this->refuse('database', 'connect_service.which_database', ['names' => implode(', ', $names)]),
            ! in_array($database, $names, true) => $this->refuse('database', 'connect_service.not_its_database', ['names' => implode(', ', $names)]),
            default => null,
        };
        $this->needsWritableEnv($site);

        return ['site' => $site->name, 'database' => $database];
    }

    public function changes(array $arguments): array
    {
        return [
            $this->siteChange($arguments['site']),
            Change::fact($this->text('changes.database'), $arguments['database']),
            ...$this->connectionChanges($arguments['site']),
        ];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $site = $this->site($arguments['site']);

        return app(ConnectService::class)->run($site, self::kind(), $site->databases()->where('name', $arguments['database'])->firstOrFail());
    }
}
