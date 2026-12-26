<?php

namespace App\Mcp\Tools;

use App\Actions\SubmitAgentCommand;
use App\Agent\Commands\SystemRebootCancel;
use App\Agent\ServerStatus;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ReadsServer;
use App\Models\AgentJob;
use SensitiveParameter;

/** Server security's "Cancel reboot", offered while one is booked. */
final class CancelReboot extends ApprovalTool
{
    use ReadsServer;

    public function check(array $input): array
    {
        $this->needsAgent();
        if ($this->freshStatus()->rebootScheduled() === null) {
            $this->refuse('reboot', 'updates.no_reboot');
        }

        return [];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $booked = ServerStatus::current()?->rebootScheduled();

        return [new Change($this->text('changes.reboot'), $booked === null ? $this->text('changes.none') : $this->when($booked), $this->text('changes.none'))];
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.again')];
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(SubmitAgentCommand::class)->run(new SystemRebootCancel);
    }
}
