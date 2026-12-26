<?php

namespace App\Mcp\Tools;

use App\Actions\ManagePhp;
use App\Actions\SubmitAgentCommand;
use App\Actions\SyncPhpVersions;
use App\Agent\Commands\NodeUninstall;
use App\Agent\ServerStatus;
use App\Mcp\Change;
use App\Models\AgentJob;
use App\Models\PhpVersion;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** The Uninstall of the PHP versions and Node.js pages. MySQL and Valkey have none. */
final class UninstallSoftware extends ApprovalTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->enum(['php', 'node'])->required()->description(__('zimam.ai.tools.uninstall_software.name')),
            'version' => $schema->string()->description(__('zimam.ai.tools.uninstall_software.version')),
        ];
    }

    protected function rules(): array
    {
        // mysql and valkey pass, to be told why not.
        return ['name' => ['required', 'string', 'in:php,node,mysql,valkey'], 'version' => ['string']];
    }

    public function check(array $input): array
    {
        $name = $input['name'];
        $version = $input['version'] ?? null;
        if ($name === 'node') {
            if ($version !== null) {
                $this->refuse('version', 'software.no_version');
            }
            $this->checkNode();

            return ['name' => $name];
        }
        if ($name !== 'php') {
            $this->refuse('name', 'software.stays');
        }
        if ($version === null) {
            $this->refuse('version', 'software.version_needed');
        }
        $this->checkPhp($version);

        return ['name' => $name, 'version' => $version];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $status = ServerStatus::current();
        if ($arguments['name'] === 'php') {
            $now = array_column($status->data['php']['installed'] ?? [], 'version');

            return [new Change($this->text('changes.php'), implode("\n", $now), implode("\n", array_diff($now, [$arguments['version']])))];
        }

        return [
            new Change($this->text('changes.node'), $status->data['node']['version'] ?? null, null),
            new Change($this->text('changes.npm'), $this->text('changes.npm_now'), $this->text('changes.npm_after')),
        ];
    }

    public function notes(array $arguments): array
    {
        return $arguments['name'] === 'php' ? [$this->text('notes.php')] : [$this->text('notes.node'), $this->text('notes.node_waits')];
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return $arguments['name'] === 'php'
            ? app(ManagePhp::class)->uninstall(PhpVersion::where('version', $arguments['version'])->firstOrFail())
            : app(SubmitAgentCommand::class)->run(new NodeUninstall);
    }

    private function checkPhp(string $version): void
    {
        $this->needsAgent();
        if (! PhpVersion::changing()) {
            app(SyncPhpVersions::class)->run();
        }
        $row = PhpVersion::where('version', $version)->first() ?? $this->refuse('version', 'php_not_installed', ['version' => $version]);
        if (($blocker = $row->uninstallBlocker()) !== null) {
            throw ValidationException::withMessages(['version' => $blocker]);
        }
    }

    private function checkNode(): void
    {
        $this->needsAgent();
        $node = (ServerStatus::fresh() ?? throw new Halt)->data['node'] ?? null;
        if ($node === null) {
            throw ValidationException::withMessages(['name' => __('zimam.node.unknown')]);
        }
        if (! $node['installed']) {
            $this->refuse('name', 'software.not_installed');
        }
        if (AgentJob::whereIn('command', ['node.install', 'node.uninstall'])->whereNotIn('status', AgentJob::FINISHED)->exists()) {
            throw ValidationException::withMessages(['name' => __('zimam.node.working')]);
        }
    }
}
