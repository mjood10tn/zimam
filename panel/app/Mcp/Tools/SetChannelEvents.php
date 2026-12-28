<?php

namespace App\Mcp\Tools;

use App\Mcp\Change;
use App\Mcp\Tools\Concerns\FindsChannels;
use App\Mcp\Tools\Concerns\ReadsServer;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\NotificationChannel;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use SensitiveParameter;

/** The Notifications page's Edit: a channel's events and whether it is on. Its address and name stay. */
final class SetChannelEvents extends ApprovalTool
{
    use FindsChannels, ReadsServer;

    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $key): string => __("zimam.ai.tools.set_channel_events.{$key}");

        return [
            'channel' => $schema->integer()->required()->description($text('channel')),
            'events' => $schema->array()->required()->items($schema->string()->enum(NotificationChannel::EVENTS))->description($text('events')),
            'enabled' => $schema->boolean()->description($text('enabled')),
        ];
    }

    protected function rules(): array
    {
        return [
            'channel' => ['required', 'integer'],
            'events' => ['present', 'array', 'list'],
            'enabled' => ['boolean:strict'],
            'events.*' => ['string', 'in:'.implode(',', NotificationChannel::EVENTS)],
        ];
    }

    public function check(array $input): array
    {
        // Only what was given: the rest is the channel's own when it runs.
        return [
            'channel' => $this->channel($input['channel'])->id,
            // Each once, in the form's order.
            'events' => array_values(array_intersect(NotificationChannel::EVENTS, $input['events'])),
        ] + array_intersect_key($input, ['enabled' => true]);
    }

    public function changes(array $arguments): array
    {
        $channel = $this->channel($arguments['channel']);
        $changes = [new Change($this->text('changes.channel'), $channel->name, $channel->name, "#{$channel->id}")];
        foreach (NotificationChannel::EVENTS as $event) {
            $changes[] = new Change(new Words("zimam.notify.event_names.{$event}"), $this->onOff(in_array($event, $channel->events, true)), $this->onOff(in_array($event, $arguments['events'], true)));
        }
        $changes[] = new Change(new Words('zimam.notify.fields.state'), $this->onOff($channel->enabled), $this->onOff($arguments['enabled'] ?? $channel->enabled));

        return $changes;
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.effect')];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $this->channel($arguments['channel'])->update(array_intersect_key($arguments, ['events' => true, 'enabled' => true]));

        return null;
    }
}
