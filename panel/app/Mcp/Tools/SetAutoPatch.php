<?php

namespace App\Mcp\Tools;

use App\Actions\SubmitAgentCommand;
use App\Agent\Commands\ZimamAutoPatch;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ReadsReleases;
use App\Mcp\Tools\Concerns\ReadsServer;
use App\Mcp\Words;
use App\Models\AgentJob;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** The Updates page's automatic patch form (R07-D10). A window input left out stays as it is. */
final class SetAutoPatch extends ApprovalTool
{
    use ReadsReleases, ReadsServer;

    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $key): string => __("zimam.ai.tools.set_auto_patch.{$key}");

        return [
            'enabled' => $schema->boolean()->required()->description($text('enabled')),
            'window_start' => $schema->string()->description($text('window_start')),
            'window_hours' => $schema->integer()->min(ZimamAutoPatch::MIN_HOURS)->max(ZimamAutoPatch::MAX_HOURS)->description($text('window_hours')),
        ];
    }

    protected function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean:strict'],
            'window_start' => ['string'],
            'window_hours' => ['integer', 'between:'.ZimamAutoPatch::MIN_HOURS.','.ZimamAutoPatch::MAX_HOURS],
        ];
    }

    public function check(array $input): array
    {
        if (isset($input['window_start']) && preg_match(ZimamAutoPatch::TIME_PATTERN, $input['window_start']) !== 1) {
            throw ValidationException::withMessages(['window_start' => __('zimam.upgrades.auto.time')]);
        }
        $now = $this->fresh()['auto_patch'] ?? [];

        // The form's defaults for a server that names no window.
        return [
            'enabled' => $input['enabled'],
            'window_start' => $input['window_start'] ?? $now['window_start'] ?? '03:00',
            'window_hours' => (int) ($input['window_hours'] ?? $now['window_hours'] ?? 2),
        ];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $now = $this->releases()['auto_patch'] ?? [];
        $start = fn (?string $at): ?string => $at === null ? null : "{$at} ({$this->zone()})";

        return [
            new Change(new Words('zimam.upgrades.auto.enabled'), $this->onOff((bool) ($now['enabled'] ?? false)), $this->onOff($arguments['enabled'])),
            new Change(new Words('zimam.upgrades.auto.window_start'), $start($now['window_start'] ?? null), $start($arguments['window_start'])),
            new Change(new Words('zimam.upgrades.auto.window_hours'), isset($now['window_hours']) ? (string) $now['window_hours'] : null, (string) $arguments['window_hours']),
        ];
    }

    public function notes(array $arguments): array
    {
        return $arguments['enabled']
            ? [new Words('zimam.upgrades.auto.description'), $this->text('notes.soon'), $this->text('notes.away')]
            : [$this->text('notes.off')];
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(SubmitAgentCommand::class)->run(new ZimamAutoPatch($arguments['enabled'], $arguments['window_start'], $arguments['window_hours']));
    }
}
