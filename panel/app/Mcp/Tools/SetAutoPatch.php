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
        $this->fresh();

        // Only what was given: the rest is what the server has when it runs.
        return ['enabled' => $input['enabled']]
            + array_intersect_key($input, ['window_start' => true])
            + (isset($input['window_hours']) ? ['window_hours' => (int) $input['window_hours']] : []);
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $now = $this->releases()['auto_patch'] ?? [];
        $filled = $this->filled($arguments);
        $start = fn (?string $at): ?string => $at === null ? null : "{$at} ({$this->zone()})";

        return [
            new Change(new Words('zimam.upgrades.auto.enabled'), $this->onOff((bool) ($now['enabled'] ?? false)), $this->onOff($arguments['enabled'])),
            new Change(new Words('zimam.upgrades.auto.window_start'), $start($now['window_start'] ?? null), $start($filled['window_start'])),
            new Change(new Words('zimam.upgrades.auto.window_hours'), isset($now['window_hours']) ? (string) $now['window_hours'] : null, (string) $filled['window_hours']),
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
        $filled = $this->filled($arguments);

        return app(SubmitAgentCommand::class)->run(new ZimamAutoPatch($filled['enabled'], $filled['window_start'], $filled['window_hours']));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{enabled: bool, window_start: string, window_hours: int} what is sent
     */
    private function filled(array $arguments): array
    {
        // The form's defaults for a server that names no window.
        return $arguments + array_intersect_key($this->releases()['auto_patch'] ?? [], ['window_start' => true, 'window_hours' => true])
            + ['window_start' => '03:00', 'window_hours' => 2];
    }
}
