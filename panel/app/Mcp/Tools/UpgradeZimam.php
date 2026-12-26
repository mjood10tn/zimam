<?php

namespace App\Mcp\Tools;

use App\Actions\ChangeZimamVersion;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ReadsReleases;
use App\Mcp\Words;
use App\Models\AgentJob;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** The Updates page's Upgrade (R07-D7). */
final class UpgradeZimam extends ApprovalTool
{
    use ReadsReleases;

    public function schema(JsonSchema $schema): array
    {
        return ['version' => $schema->string()->required()->description(__('zimam.ai.tools.upgrade_zimam.version'))];
    }

    protected function rules(): array
    {
        return ['version' => ['required', 'string']];
    }

    public function check(array $input): array
    {
        $this->needsNoUpgrade('version');
        if (! in_array($input['version'], array_column($this->fresh()['available'] ?? [], 'version'), true)) {
            throw ValidationException::withMessages(['version' => __('zimam.upgrades.upgrade.not_offered')]);
        }

        return ['version' => $input['version']];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $installed = (string) ($this->releases()['installed'] ?? '');
        // The agent offers a way back within a minor only (R07-D8).
        $minor = fn (string $v): string => implode('.', array_slice(explode('.', $v), 0, 2));

        return [
            new Change($this->text('changes.version'), $installed, $arguments['version']),
            new Change(
                $this->text('changes.back'),
                // A kept release isn't always one the agent offers to go back to.
                ($this->releases()['rollback_offered'] ?? false) ? $this->releases()['previous'] : $this->text('changes.no_back'),
                $minor($installed) === $minor($arguments['version']) ? $installed : $this->text('changes.no_back'),
            ),
            new Change($this->text('changes.panel'), $this->text('changes.answers'), $this->text('changes.restarts')),
        ];
    }

    public function notes(array $arguments): array
    {
        return [new Words('zimam.upgrades.upgrade.description'), $this->text('notes.data'), $this->text('notes.away')];
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(ChangeZimamVersion::class)->upgrade($arguments['version'], $this->releases);
    }
}
