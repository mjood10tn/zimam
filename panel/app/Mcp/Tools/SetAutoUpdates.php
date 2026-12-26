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

    /** @var array{auto: array<string, mixed>|null}|null the server's settings, read once: what is shown is what is sent */
    private ?array $read = null;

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
        $this->read = ['auto' => $this->freshStatus()->data['auto_updates'] ?? null];
        // Only what was given: the rest is what the server has when it runs.
        $arguments = ['enabled' => $enabled] + array_intersect_key($input, ['auto_reboot' => true, 'reboot_time' => true]);
        if ($time !== null && ! $this->filled($arguments)['auto_reboot']) {
            $this->refuse('reboot_time', 'updates.time_needs_reboot');
        }

        return $arguments;
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $now = $this->now();
        $unknown = $this->text('changes.unknown');
        $filled = $this->filled($arguments);
        $time = fn (?string $at): string|Words => $at === null ? $this->text('changes.no_time') : "{$at} ({$this->zone()})";

        return [
            new Change(new Words('zimam.server_security.updates.auto.enabled'), $now === null ? $unknown : $this->onOff($now['enabled']), $this->onOff($arguments['enabled'])),
            new Change(new Words('zimam.server_security.updates.auto.auto_reboot'), $now === null ? $unknown : $this->onOff($now['auto_reboot']), $this->onOff($filled['auto_reboot'])),
            new Change(new Words('zimam.server_security.updates.auto.reboot_time'), $now === null ? $unknown : $time($now['reboot_time'] ?? null), $time($filled['reboot_time'] ?? null)),
        ];
    }

    public function notes(array $arguments): array
    {
        $reboot = $this->filled($arguments)['auto_reboot'];
        $keys = array_keys(array_filter([
            'installs' => true,
            'security' => $arguments['enabled'],
            'off' => ! $arguments['enabled'],
            'reboot' => $reboot,
            'booked' => ! $reboot,
        ]));

        return array_map(fn (string $key): Words => $this->text("notes.{$key}"), $keys);
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $filled = $this->filled($arguments);

        return app(SubmitAgentCommand::class)->run(new UpdatesAuto($filled['enabled'], $filled['auto_reboot'], $filled['reboot_time'] ?? null));
    }

    /**
     * What check() read, else what the panel holds now.
     *
     * @return array<string, mixed>|null null when the server reports none
     */
    private function now(): ?array
    {
        $this->read ??= ['auto' => ServerStatus::current()?->data['auto_updates'] ?? null];

        return $this->read['auto'];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{enabled: bool, auto_reboot: bool, reboot_time?: string} what is sent
     */
    private function filled(array $arguments): array
    {
        $now = $this->now();
        $reboot = $arguments['enabled'] && ($arguments['auto_reboot'] ?? (bool) ($now['auto_reboot'] ?? false));

        // The form's own default for a server that has no time yet.
        return ['enabled' => $arguments['enabled'], 'auto_reboot' => $reboot]
            + ($reboot ? ['reboot_time' => $arguments['reboot_time'] ?? $now['reboot_time'] ?? '03:30'] : []);
    }
}
