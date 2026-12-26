<?php

namespace App\Mcp\Tools;

use App\Actions\SubmitAgentCommand;
use App\Agent\Commands\ZimamChannel;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ReadsReleases;
use App\Mcp\Words;
use App\Models\AgentJob;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use SensitiveParameter;

/** The Updates page's "Change channel" (R10-D9). */
final class SetReleaseChannel extends ApprovalTool
{
    use ReadsReleases;

    public function schema(JsonSchema $schema): array
    {
        return ['channel' => $schema->string()->enum(ZimamChannel::CHANNELS)->required()->description(__('zimam.ai.tools.set_release_channel.channel'))];
    }

    protected function rules(): array
    {
        return ['channel' => ['required', 'string', 'in:'.implode(',', ZimamChannel::CHANNELS)]];
    }

    public function check(array $input): array
    {
        $this->fresh();

        return ['channel' => $input['channel']];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $name = fn (string $channel): Words => new Words("zimam.upgrades.channel.options.{$channel}");

        return [new Change($this->text('changes.channel'), $name($this->releases()['channel'] ?? ZimamChannel::STABLE), $name($arguments['channel']))];
    }

    public function notes(array $arguments): array
    {
        return [
            new Words("zimam.upgrades.channel.help.{$arguments['channel']}"),
            $this->text('notes.check'),
            $this->text('notes.auto_patch'),
        ];
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(SubmitAgentCommand::class)->run(new ZimamChannel($arguments['channel']));
    }
}
