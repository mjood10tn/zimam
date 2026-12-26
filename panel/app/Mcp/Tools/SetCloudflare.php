<?php

namespace App\Mcp\Tools;

use App\Actions\SubmitAgentCommand;
use App\Agent\Commands\CloudflareMode;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ReadsServer;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\Domain;
use App\Models\GuardedChange;
use App\Settings\PanelSettings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** Server security's Cloudflare form (R06-D7, D9). */
final class SetCloudflare extends ApprovalTool
{
    use ReadsServer;

    public function schema(JsonSchema $schema): array
    {
        return [
            'enabled' => $schema->boolean()->required()->description(__('zimam.ai.tools.set_cloudflare.enabled')),
            'restrict_origin' => $schema->boolean()->description(__('zimam.ai.tools.set_cloudflare.restrict_origin')),
        ];
    }

    protected function rules(): array
    {
        return ['enabled' => ['required', 'boolean:strict'], 'restrict_origin' => ['boolean:strict']];
    }

    public function check(array $input): array
    {
        $this->needsAgent();
        if (($blocker = GuardedChange::blocker()) !== null) {
            throw ValidationException::withMessages(['enabled' => $blocker]);
        }
        // The form's switch for the restriction is off and locked while the mode is off.
        if (! $input['enabled'] && ($input['restrict_origin'] ?? false)) {
            $this->refuse('restrict_origin', 'cloudflare_off');
        }

        return [
            'enabled' => $input['enabled'],
            'restrict_origin' => $input['enabled'] && ($input['restrict_origin'] ?? app(PanelSettings::class)->cloudflare()['restrict_origin']),
        ];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $now = app(PanelSettings::class)->cloudflare();
        $open = fn (bool $restricted): Words => $this->text($restricted ? 'changes.cloudflare_only' : 'changes.anyone');
        $seen = fn (bool $on): Words => $this->text($on ? 'changes.visitor' : 'changes.connection');
        $changes = [
            new Change(new Words('zimam.server_security.cloudflare.fields.enabled'), $this->onOff($now['enabled']), $this->onOff($arguments['enabled'])),
            new Change($this->text('changes.address'), $seen($now['enabled']), $seen($arguments['enabled'])),
            new Change($this->text('changes.ports'), $open($now['restrict_origin']), $open($arguments['restrict_origin'])),
        ];
        if ($arguments['restrict_origin'] && ! $now['restrict_origin']) {
            $changes[] = new Change($this->text('changes.stop'), null, implode("\n", Domain::allServed()));
        }

        return $changes;
    }

    public function notes(array $arguments): array
    {
        $now = app(PanelSettings::class)->cloudflare();
        $keys = array_keys(array_filter([
            'reload' => true,
            'site_lists' => $arguments['enabled'] !== $now['enabled'],
            'off' => $now['enabled'] && ! $arguments['enabled'],
            'countdown' => $this->guarded($arguments),
        ]));

        return array_map(fn (string $key): Words => $this->text("notes.{$key}"), $keys);
    }

    public function aboutServer(): bool
    {
        return true;
    }

    /** Only a change of the origin restriction has a countdown, as in the agent. */
    public function guarded(array $arguments): bool
    {
        return $arguments['restrict_origin'] !== app(PanelSettings::class)->cloudflare()['restrict_origin'];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(SubmitAgentCommand::class)->run(new CloudflareMode($arguments['enabled'], $arguments['restrict_origin']));
    }
}
