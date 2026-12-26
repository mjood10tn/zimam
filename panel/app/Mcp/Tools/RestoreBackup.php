<?php

namespace App\Mcp\Tools;

use App\Actions\SubmitAgentCommand;
use App\Actions\SyncMysql;
use App\Agent\Commands\BackupRestore;
use App\Mcp\Change;
use App\Mcp\SiteSetup;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\BackupRun;
use App\Models\Database;
use App\Models\Site;
use App\Support\DisplayTime;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * The Restore of a backup run, and Restore over. The site is the part's own,
 * as on the page: there is no input for it, so no tool can ask for another.
 */
final class RestoreBackup extends ApprovalTool
{
    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $input): string => __("zimam.ai.tools.restore_backup.{$input}");

        return [
            'run' => $schema->integer()->required()->description($text('run')),
            'part' => $schema->string()->required()->description($text('part')),
            'database' => $schema->string()->description($text('database')),
            'overwrite' => $schema->boolean()->default(false)->description($text('overwrite')),
        ];
    }

    protected function rules(): array
    {
        return [
            'run' => ['required', 'integer'],
            'part' => ['required', 'string'],
            'database' => ['string'],
            'overwrite' => ['boolean:strict'],
        ];
    }

    public function check(array $input): array
    {
        $part = $input['part'];
        if ($part === BackupRun::PANEL_PART) {
            $this->refuse('part', 'restore.panel');
        }
        $run = BackupRun::find((int) $input['run']) ?? $this->refuse('run', 'restore.unknown_run');
        if (! in_array($part, $run->restorable(), true)) {
            $this->refuse('part', 'restore.unknown_part', ['parts' => implode(', ', $run->restorable())]);
        }
        $site = BackupRun::siteOf($part) ?? throw ValidationException::withMessages(['part' => __('zimam.backups.restore.no_site')]);
        $this->needsIdle($site);
        $this->needsAgent();
        $database = $input['database'] ?? null;
        $overwrite = $input['overwrite'] ?? false;
        // The site is kept for the page; each check finds it again from the part.
        $arguments = ['run' => $run->id, 'part' => $part, 'site' => $site->name];
        if (! str_starts_with($part, 'db-')) {
            if ($database !== null) {
                $this->refuse('database', 'restore.no_database');
            }
            if ($overwrite) {
                $this->refuse('overwrite', 'restore.no_overwrite');
            }

            return $arguments;
        }
        if ($database === null) {
            $this->refuse('database', 'restore.database_needed');
        }
        $arguments += ['database' => $database, 'overwrite' => $overwrite];
        if (! $overwrite) {
            $this->checkNew($site, $database);

            return $arguments;
        }
        // The site is the request's target, so the database's own row is kept: one made again under the name isn't it.
        $id = $this->checkExisting($site, $database);
        if (($input['database_id'] ?? $id) !== $id) {
            $this->refuse('database', 'restore.made_again');
        }

        return $arguments + ['database_id' => $id];
    }

    public function target(array $arguments): ?Site
    {
        return BackupRun::siteOf($arguments['part']);
    }

    public function changes(array $arguments): array
    {
        $run = BackupRun::findOrFail($arguments['run']);
        $site = $this->target($arguments)?->name ?? $arguments['site'];
        $same = fn (string $key, string $value): Change => Change::fact($this->text("changes.{$key}"), $value);
        $changes = [
            $this->siteChange($site),
            $same('plan', $run->plan->key),
            $same('destination', $run->plan->destination->key),
            $same('backup', "{$run->backup_id}\n".DisplayTime::format($run->started_at, 'j M Y, H:i')),
            $same('part', $arguments['part']),
        ];
        $changes[] = match (true) {
            ! isset($arguments['database']) => new Change($this->text('changes.folder'), null, "/home/s_{$site}/restores/{$run->backup_id}/"),
            $arguments['overwrite'] => new Change($this->text('changes.replaced'), $this->text('changes.data_now'), $this->text('changes.data_after'), $arguments['database']),
            default => new Change($this->text('changes.new_database'), null, $arguments['database']),
        };

        return $changes;
    }

    public function notes(array $arguments): array
    {
        $keys = match (true) {
            ! isset($arguments['database']) => ['files'],
            $arguments['overwrite'] => ['undone', 'partial', 'events'],
            default => ['new', 'events'],
        };

        return array_map(fn (string $key): Words => $this->text("notes.{$key}"), $keys);
    }

    public function danger(array $arguments): bool
    {
        return $arguments['overwrite'] ?? false;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $run = BackupRun::findOrFail($arguments['run']);
        $site = $this->site($arguments['site']);
        $this->needsIdle($site);
        // The backup may bring back the owner's data (D7).
        SiteSetup::end($site);

        return app(SubmitAgentCommand::class)->run(new BackupRestore($run->plan->key, $run->backup_id, $arguments['part'], $site->name, $arguments['database'] ?? null, $arguments['overwrite'] ?? false), $site);
    }

    /** @return int the database's row */
    private function checkExisting(Site $site, string $database): int
    {
        if (! Database::changing() && ! app(SyncMysql::class)->runForSite($site)) {
            $this->refuse('database', 'databases_unread');
        }

        return $site->databases()->where('name', $database)->where('status', Database::ACTIVE)->first()->id
            ?? $this->refuse('database', 'restore.not_active');
    }

    /** The form's rules for a new name. */
    private function checkNew(Site $site, string $database): void
    {
        $prefix = Database::prefixFor($site->name);
        if (! str_starts_with($database, $prefix)) {
            $this->refuse('database', 'restore.prefix', ['prefix' => $prefix]);
        }
        $error = preg_match(Database::SUFFIX_PATTERN, substr($database, strlen($prefix))) !== 1
            ? 'suffix'
            : (Database::nameError($database) ?? (Database::where('name', $database)->exists() ? 'taken' : null));
        if ($error !== null) {
            throw ValidationException::withMessages(['database' => __("zimam.databases.validation.{$error}")]);
        }
    }
}
