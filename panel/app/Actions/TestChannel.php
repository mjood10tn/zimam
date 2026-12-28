<?php

namespace App\Actions;

use App\Models\NotificationChannel;
use App\Notifications\PanelEvent;
use Throwable;

/** Sends a test now, not queued, so the caller sees the provider's answer. */
final class TestChannel
{
    /** @return string|null why it failed, also kept on the channel; null when it was sent */
    public function run(NotificationChannel $channel): ?string
    {
        try {
            $channel->notifyNow(new PanelEvent('test', __('zimam.notify.test.title'), __('zimam.notify.test.body')));
        } catch (Throwable $e) {
            $reason = PanelEvent::reason($e);
            $channel->update(['last_error' => mb_substr($reason, 0, 1000)]);

            return $reason;
        }

        return null;
    }
}
