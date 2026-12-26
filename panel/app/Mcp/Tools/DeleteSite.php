<?php

namespace App\Mcp\Tools;

use App\Actions\DeleteSite as Delete;
use App\Actions\SyncMysql;
use App\Mcp\Change;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\BackupPlan;
use App\Models\Database;
use App\Models\Site;
use App\Models\SiteCredential;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** The site page's Delete, also of a site whose last delete failed. */
final class DeleteSite extends ApprovalTool
{
    public function schema(JsonSchema $schema): array
    {
        return [...$this->siteSchema($schema), 'drop_databases' => $schema->boolean()->default(false)->description(__('zimam.ai.tools.delete_site.drop_databases'))];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'drop_databases' => ['boolean:strict']];
    }

    public function check(array $input): array
    {
        $site = $this->site($input['site']);
        // The button's own conditions: it shows for these two states, and waits for the site's jobs.
        if (! in_array($site->status, [Site::ACTIVE, Site::FAILED], true)) {
            throw ValidationException::withMessages(['site' => __("zimam.sites.not_ready.{$site->status}")]);
        }
        if ($site->hasUnfinishedJob()) {
            throw ValidationException::withMessages(['site' => __('zimam.sites.busy')]);
        }
        $this->needsAgent();
        // The owner approves the loss of each one by name, so the list has to be the server's own.
        if (! app(SyncMysql::class)->runForSite($site)) {
            $this->refuse('site', 'databases_unread');
        }

        return ['site' => $site->name, 'drop_databases' => $input['drop_databases'] ?? false];
    }

    public function target(array $arguments): ?Site
    {
        return Site::where('name', $arguments['site'])->first();
    }

    public function changes(array $arguments): array
    {
        $site = $this->site($arguments['site']);
        $text = fn (string $key): Words => new Words("zimam.ai.tools.delete_site.changes.{$key}");
        $databases = self::databases($site)->orderBy('name')->pluck('name');
        $changes = [
            new Change($text('site'), $site->name, null),
            new Change($text('domains'), $site->domains()->orderByDesc('is_primary')->orderBy('hostname')->pluck('hostname')->implode("\n"), null),
            new Change($text('files'), $text('files_now'), null),
            new Change(
                $text('databases'),
                $databases->isEmpty() ? $text('databases_none') : $databases->implode("\n"),
                $text($arguments['drop_databases'] ? 'databases_deleted' : 'databases_stay'),
            ),
        ];
        foreach ([SiteCredential::MYSQL => 'mysql_user', SiteCredential::VALKEY => 'cache_user'] as $kind => $label) {
            $user = $site->credentials()->where('kind', $kind)->value('username');
            if ($user !== null) {
                $changes[] = new Change($text($label), $user, null);
            }
        }
        $plans = BackupPlan::where(fn ($query) => $query->whereHas('sites', fn ($query) => $query->whereKey($site->id))->orWhereHas('databases', fn ($query) => $query->where('site_id', $site->id)))->orderBy('key')->get();
        // The agent takes the site out of each plan, and a plan with nothing left fails at every run.
        [$only, $others] = $plans->partition(fn (BackupPlan $plan): bool => ! $plan->include_panel
            && $plan->sites()->whereKeyNot($site->id)->doesntExist()
            && $plan->databases()->where('site_id', '!=', $site->id)->doesntExist());
        foreach (['backups' => $others, 'backups_only' => $only] as $label => $plans) {
            if ($plans->isNotEmpty()) {
                $changes[] = new Change($text($label), $plans->pluck('key')->implode("\n"), $text("{$label}_after"));
            }
        }

        return $changes;
    }

    public function notes(array $arguments): array
    {
        $site = $this->site($arguments['site']);
        $keys = array_keys(array_filter([
            'undone' => true,
            'databases_block' => ! $arguments['drop_databases'] && self::databases($site)->exists(),
            'cache_stopped' => $site->credentials()->where('kind', SiteCredential::VALKEY)->exists(),
        ]));

        return array_map(fn (string $key): string => __("zimam.ai.tools.delete_site.notes.{$key}"), $keys);
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(Delete::class)->run($this->site($arguments['site']), $arguments['drop_databases']);
    }

    /** Those on the server. After check() has synced them, a failed row is one that was never made. */
    private static function databases(Site $site): HasMany
    {
        return $site->databases()->where('status', '!=', Database::FAILED);
    }
}
