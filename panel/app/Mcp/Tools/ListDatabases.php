<?php

namespace App\Mcp\Tools;

use App\Actions\SyncMysql;
use App\Agent\AgentHealth;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\Database;
use App\Models\ServerService;
use App\Models\Site;
use App\Models\SiteCredential;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The databases with their sizes, and which sites have a MySQL or a Valkey user. */
final class ListDatabases extends ZimamTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['site' => $schema->string()->description(__('zimam.ai.tools.list_databases.site'))];
    }

    protected function rules(): array
    {
        return ['site' => ['string']];
    }

    private static function changing(): bool
    {
        return AgentJob::where(fn ($query) => $query->where('command', 'like', 'db.%')->orWhere('command', 'like', 'mysql.%'))
            ->whereNotIn('status', AgentJob::FINISHED)->exists()
            || Database::whereIn('status', [Database::CREATING, Database::DROPPING])->exists()
            || ServerService::named(ServerService::MYSQL)?->status === ServerService::INSTALLING;
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $site = isset($input['site']) ? $this->site($input['site']) : null;
        // As the pages do on opening: the panel's rows are brought up to date, if the
        // agent answers. Not while a job works on them: its answer may be older than
        // what the job saves.
        if (app(AgentHealth::class)->isReachable() && ! self::changing()) {
            $site === null ? app(SyncMysql::class)->run() : app(SyncMysql::class)->runForSite($site);
        }
        $databases = ($site?->databases() ?? Database::query())->with('site')->orderBy('name')->get();
        $sites = Site::query()->with('credentials')->when($site, fn ($query) => $query->whereKey($site))->orderBy('name')->get();

        return [
            'databases' => $databases->map(fn (Database $database): array => [
                'name' => $database->name,
                'site' => $database->site->name,
                'size_bytes' => $database->status === Database::CREATING ? null : $database->size_bytes,
                'status' => $database->status,
            ])->all(),
            'sites' => $sites->map(fn (Site $site): array => [
                'site' => $site->name,
                'mysql_user' => $site->credentials->contains('kind', SiteCredential::MYSQL),
                'cache_user' => $site->credentials->contains('kind', SiteCredential::VALKEY),
            ])->all(),
        ];
    }
}
