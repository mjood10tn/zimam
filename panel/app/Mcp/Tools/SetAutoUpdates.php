<?php

namespace App\Mcp\Tools;

use App\Actions\SubmitAgentCommand;
use App\Agent\Commands\SystemReboot;
use App\Agent\Commands\UpdatesAuto;
use App\Agent\ServerStatus;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ReadsServer;
use App\Mcp\Words;
use App\Models\AgentJob;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** Server security's automatic updates form. What is left out stays as the server has it. */
final class SetAutoUpdates extends ApprovalTool
{
    use ReadsServer;

    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $key): string => __("zimam.ai.tools.set_auto_updates.{$key}");

        return [
            'enabled' => $schema->boolean()->required()->description($text('enabled')),
            'auto_reboot' => $schema->boolean()->description($text('auto_reboot')),
            'reboot_time' => $schema->string()->description($text('reboot_time')),
        ];
    }

    protected function rules(): array
    {
        return ['enabled' => ['required', 'boolean:strict'], 'auto_reboot' => ['boolean:strict'], 'reboot_time' => ['string']];
    }

    public function check(array $input): array
    {
        $this->needsAgent();
        $enabled = $input['enabled'];
        $time = $input['reboot_time'] ?? null;
        if ($time !== null && preg_match(SystemReboot::TIME_PATTERN, $time) !== 1) {
            throw ValidationException::withMessages(['reboot_time' => __('zimam.server_security.updates.validation.time')]);
        }
        // The form hides both while they would count for nothing (R06-D16).
        if (! $enabled && ($input['auto_reboot'] ?? false)) {
            $this->refuse('auto_reboot', 'updates.reboot_needs_updates');
        }
        $now = $this->freshStatus()->data['auto_updates'] ?? null;
        $reboot = $enabled && ($input['auto_reboot'] ?? (bool) ($now['auto_reboot'] ?? false));
        if ($time !== null && ! $reboot) {
            $this->refuse('reboot_time', 'updates.time_needs_reboot');
        }

        // The form's own default for a server that has no time yet.
        return ['enabled' => $enabled, 'auto_reboot' => $reboot] + ($reboot ? ['reboot_time' => $time ?? $now['reboot_time'] ?? '03:30'] : []);
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $now = ServerStatus::current()?->data['auto_updates'] ?? null;
        $unknown = $this->text('changes.unknown');
        $time = fn (?string $at): string|Words => $at === null ? $this->text('changes.no_time') : "{$at} ({$this->zone()})";

        return [
            new Change(new Words('zimam.server_security.updates.auto.enabled'), $now === null ? $unknown : $this->onOff($now['enabled']), $this->onOff($arguments['enabled'])),
            new Change(new Words('zimam.server_security.updates.auto.auto_reboot'), $now === null ? $unknown : $this->onOff($now['auto_reboot']), $this->onOff($arguments['auto_reboot'])),
            new Change(new Words('zimam.server_security.updates.auto.reboot_time'), $now === null ? $unknown : $time($now['reboot_time'] ?? null), $time($arguments['reboot_time'] ?? null)),
        ];
    }

    public function notes(array $arguments): array
    {
        $keys = array_keys(array_filter([
            'security' => $arguments['enabled'],
            'off' => ! $arguments['enabled'],
            'reboot' => $arguments['auto_reboot'],
            'booked' => ! $arguments['auto_reboot'],
        ]));

        return array_map(fn (string $key): Words => $this->text("notes.{$key}"), $keys);
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(SubmitAgentCommand::class)->run(new UpdatesAuto($arguments['enabled'], $arguments['auto_reboot'], $arguments['reboot_time'] ?? null));
    }
}
