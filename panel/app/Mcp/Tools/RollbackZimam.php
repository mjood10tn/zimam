<?php

namespace App\Mcp\Tools;

use App\Actions\ChangeZimamVersion;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ReadsReleases;
use App\Mcp\Tools\Concerns\ReadsServer;
use App\Models\AgentJob;
use SensitiveParameter;

/** The Updates page's "Roll back" (R07-D9): one step, to what the last upgrade replaced. */
final class RollbackZimam extends ApprovalTool
{
    use ReadsReleases, ReadsServer;

    public function check(array $input): array
    {
        $this->needsNoUpgrade('rollback');
        if (! ($this->fresh()['rollback_offered'] ?? false)) {
            $this->refuse('rollback', 'upgrades.no_rollback');
        }

        return [];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $releases = $this->releases();
        $auto = $this->onOff((bool) ($releases['auto_patch']['enabled'] ?? false));

        return [
            new Change($this->text('changes.version'), (string) ($releases['installed'] ?? ''), $releases['previous'] ?? null),
            new Change($this->text('changes.back'), $releases['previous'] ?? null, $this->text('changes.no_back')),
            new Change($this->text('changes.data'), $this->text('changes.data_now'), $this->text('changes.data_now')),
            new Change($this->text('changes.auto_patch'), $auto, $auto),
            new Change($this->text('changes.panel'), $this->text('changes.answers'), $this->text('changes.restarts')),
        ];
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.away'), $this->text('notes.back'), $this->text('notes.auto_patch')];
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(ChangeZimamVersion::class)->rollback($this->releases);
    }
}
