<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\NotificationChannel;

/** The notification tools' channel, by the id list_notification_channels gives: names can repeat. */
trait FindsChannels
{
    private function channel(mixed $id): NotificationChannel
    {
        return NotificationChannel::find((int) $id) ?? $this->refuse('channel', 'channels.unknown');
    }

    public function target(array $arguments): ?NotificationChannel
    {
        return NotificationChannel::find($arguments['channel']);
    }
}
