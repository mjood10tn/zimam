<?php

namespace App\Mcp\Tools;

use App\Actions\TestChannel as SendTest;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\FindsChannels;
use App\Mcp\Words;
use App\Models\AgentJob;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use SensitiveParameter;

/** The Notifications page's "Send test". */
final class TestChannel extends ApprovalTool
{
    use FindsChannels;

    public function schema(JsonSchema $schema): array
    {
        return ['channel' => $schema->integer()->required()->description(__('zimam.ai.tools.test_channel.channel'))];
    }

    protected function rules(): array
    {
        return ['channel' => ['required', 'integer']];
    }

    public function check(array $input): array
    {
        return ['channel' => $this->channel($input['channel'])->id];
    }

    public function changes(array $arguments): array
    {
        $channel = $this->channel($arguments['channel']);
        $type = new Words("zimam.notify.types.{$channel->type}");

        return [
            new Change($this->text('changes.channel'), $channel->name, $channel->name, "#{$channel->id}"),
            new Change(new Words('zimam.notify.fields.type'), $type, $type),
            new Change($this->text('changes.message'), $this->text('changes.none'), $this->text('changes.one')),
        ];
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.test')];
    }

    /**
     * The provider's answer isn't repeated: it can name the channel's address,
     * and this text is stored and given to the AI. The page shows it to the owner.
     */
    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        if (app(SendTest::class)->run($this->channel($arguments['channel'])) !== null) {
            $this->refuse('channel', 'channels.test_failed');
        }

        return null;
    }
}
