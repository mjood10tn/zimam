<?php

namespace App\Mcp\Tools;

use App\Actions\SubmitAgentCommand;
use App\Agent\Commands\SystemReboot;
use App\Agent\ServerStatus;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ReadsServer;
use App\Mcp\Words;
use App\Models\AgentJob;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use SensitiveParameter;

/** Server security's "Reboot now" and "Schedule reboot" (R06-D14). */
final class Reboot extends ApprovalTool
{
    use ReadsServer;

    public function schema(JsonSchema $schema): array
    {
        return ['at' => $schema->string()->required()->description(__('zimam.ai.tools.reboot.at'))];
    }

    protected function rules(): array
    {
        return ['at' => ['required', 'string']];
    }

    public function check(array $input): array
    {
        $this->needsAgent();
        if ($input['at'] !== 'now' && preg_match(SystemReboot::TIME_PATTERN, $input['at']) !== 1) {
            $this->refuse('at', 'updates.reboot_at');
        }
        $this->freshStatus();

        return ['at' => $input['at']];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $booked = ServerStatus::current()?->rebootScheduled();
        $next = $this->text('changes.now');
        if ($arguments['at'] !== 'now') {
            // The whole date, as the agent works it out: once the time has passed it is another day, and the owner reads it again.
            $at = CarbonImmutable::now($this->zone())->setTimeFromTimeString($arguments['at']);
            $next = $this->when($at->isFuture() ? $at : $at->addDay());
        }

        return [new Change($this->text('changes.reboot'), $booked === null ? $this->text('changes.none') : $this->when($booked), $next)];
    }

    public function notes(array $arguments): array
    {
        return [new Words('zimam.server_security.updates.reboot.now_description'), $this->text('notes.jobs')];
    }

    /** A booked time leaves the owner a way out, as on Server security. */
    public function danger(array $arguments): bool
    {
        return $arguments['at'] === 'now';
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        // Not queued: it would restart later than the page said, or a day later.
        return app(SubmitAgentCommand::class)->run(new SystemReboot($arguments['at']), waitWhenBusy: false);
    }
}
