<?php

namespace App\Mcp\Tools;

use App\Actions\InstallOsUpdates as Install;
use App\Agent\ServerStatus;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ReadsServer;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\OsUpdateRun;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Server security's "Install updates now". The server counts the pending
 * updates and doesn't name them, so the owner reads the counts.
 */
final class InstallOsUpdates extends ApprovalTool
{
    use ReadsServer;

    public function schema(JsonSchema $schema): array
    {
        return ['scope' => $schema->string()->enum(OsUpdateRun::SCOPES)->required()->description(__('zimam.ai.tools.install_os_updates.scope'))];
    }

    protected function rules(): array
    {
        return ['scope' => ['required', 'string', 'in:'.implode(',', OsUpdateRun::SCOPES)]];
    }

    public function check(array $input): array
    {
        $this->needsAgent();
        if (OsUpdateRun::installing() !== null) {
            throw ValidationException::withMessages(['scope' => __('zimam.server_security.updates.install.running')]);
        }
        $this->freshStatus();

        return ['scope' => $input['scope']];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $all = $arguments['scope'] === 'all';
        $status = ServerStatus::current()?->data ?? [];
        $waiting = $status['updates'][$all ? 'total' : 'security'] ?? null;
        $scope = new Words("zimam.server_security.updates.install.scopes.{$arguments['scope']}");
        $auto = $status['auto_updates'] ?? null;
        $reboot = match (true) {
            $auto === null => $this->text('changes.reboot_unknown'),
            $auto['enabled'] && $auto['auto_reboot'] => ($auto['reboot_time'] ?? '')." ({$this->zone()})",
            default => $this->text('changes.reboot_off'),
        };

        return [
            new Change($this->text('changes.scope'), $scope, $scope),
            new Change(
                $this->text($all ? 'changes.all_waiting' : 'changes.security_waiting'),
                $waiting === null ? new Words('zimam.server_security.updates.counts_unknown') : (string) $waiting,
                $this->text('changes.installed'),
            ),
            new Change($this->text('changes.services'), $this->text('changes.running'), $all ? OsUpdateRun::restartingServices($status) : $this->text('changes.libraries')),
            new Change($this->text('changes.reboot'), $reboot, $reboot),
        ];
    }

    public function notes(array $arguments): array
    {
        $keys = [$arguments['scope'], 'list', 'reboot'];

        return array_map(fn (string $key): Words => $this->text("notes.{$key}"), $keys);
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(Install::class)->run($arguments['scope']);
    }
}
