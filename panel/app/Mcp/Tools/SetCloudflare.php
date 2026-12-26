<?php

namespace App\Mcp\Tools;

use App\Actions\SubmitAgentCommand;
use App\Agent\Commands\CloudflareMode;
use App\Agent\Commands\FirewallStatus;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ReadsServer;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\Domain;
use App\Models\GuardedChange;
use App\Settings\PanelSettings;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Server security's Cloudflare form (R06-D7, D9). Whether ports 80 and 443 are
 * restricted is read from the firewall, as the agent decides from it; the mode
 * itself has no read command, so it is the panel's copy and says so.
 */
final class SetCloudflare extends ApprovalTool
{
    use ReadsServer;

    private ?bool $restricted = null;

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

        $this->restricted = $this->webRestricted() ?? throw new Halt;

        return ['enabled' => $input['enabled']] + array_intersect_key($input, ['restrict_origin' => true]);
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $enabled = app(PanelSettings::class)->cloudflare()['enabled'];
        $restricted = $this->restricted();
        $restrict = $this->restrict($arguments, $restricted);
        $open = fn (bool $restricted): Words => $this->text($restricted ? 'changes.cloudflare_only' : 'changes.anyone');
        $seen = fn (bool $on): Words => $this->text($on ? 'changes.visitor' : 'changes.connection');
        $changes = [
            new Change(new Words('zimam.server_security.cloudflare.fields.enabled'), $this->onOff($enabled), $this->onOff($arguments['enabled'])),
            new Change($this->text('changes.address'), $seen($enabled), $seen($arguments['enabled'])),
            new Change($this->text('changes.ports'), $open($restricted), $open($restrict)),
        ];
        if ($restrict && ! $restricted) {
            $changes[] = new Change($this->text('changes.stop'), null, implode("\n", Domain::allServed()));
        }

        return $changes;
    }

    public function notes(array $arguments): array
    {
        $enabled = app(PanelSettings::class)->cloudflare()['enabled'];
        $restricted = $this->restricted();
        $keys = array_keys(array_filter([
            'saved' => true,
            'reload' => true,
            'site_lists' => $arguments['enabled'] !== $enabled,
            'off' => $enabled && ! $arguments['enabled'],
            'countdown' => $this->restrict($arguments, $restricted) !== $restricted,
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
        // From check()'s own read: a second one could fail, and the countdown would be missed.
        $restricted = $this->restricted();

        return $this->restrict($arguments, $restricted) !== $restricted;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(SubmitAgentCommand::class)->run(new CloudflareMode($arguments['enabled'], $this->restrict($arguments, $this->restricted())));
    }

    /** As the agent's firewall.WebRestricted: a locked web rule that doesn't take everyone. */
    private function webRestricted(): ?bool
    {
        $status = $this->ask(new FirewallStatus);

        return $status === null ? null : array_filter($status['locked'] ?? [], fn (array $rule): bool => in_array($rule['id'], ['http', 'https'], true) && $rule['from'] !== []) !== [];
    }

    /** What check() read, else asked now. */
    private function restricted(): bool
    {
        return $this->restricted ??= $this->webRestricted() ?? throw new Halt;
    }

    /**
     * Left out, it stays as the firewall has it, and goes with the mode.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function restrict(array $arguments, bool $restricted): bool
    {
        return $arguments['enabled'] && ($arguments['restrict_origin'] ?? $restricted);
    }
}
