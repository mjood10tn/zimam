<?php

namespace App\Mcp\Tools;

use App\Mcp\LogText;
use App\Models\AiConnection;
use App\Models\NotificationChannel;
use App\Notifications\PanelEvent;
use Illuminate\Support\Arr;

/** The notification channels, without the addresses and tokens they send with. */
final class ListNotificationChannels extends ZimamTool
{
    protected function run(array $input, AiConnection $connection): array
    {
        return ['channels' => NotificationChannel::query()->orderBy('name')->get()->map(fn (NotificationChannel $channel): array => [
            'id' => $channel->id,
            'name' => $channel->name,
            'type' => $channel->type,
            'events' => $channel->events,
            'enabled' => $channel->enabled,
            'last_error' => self::error($channel),
        ])->all()];
    }

    /**
     * Why the last message didn't go out, without what it was sent with: a
     * failed request's message names its URL, and the URL holds the token.
     */
    private static function error(NotificationChannel $channel): ?string
    {
        if ($channel->last_error === null) {
            return null;
        }
        $secrets = array_values(array_filter(Arr::only($channel->settings, ['webhook_url', 'bot_token', 'chat_id', 'to']), fn (mixed $value): bool => is_string($value) && $value !== ''));
        // A webhook's path is the secret part, and a message may name it alone.
        $path = parse_url((string) ($channel->settings['webhook_url'] ?? ''), PHP_URL_PATH);
        if (is_string($path) && strlen($path) > 1) {
            $secrets[] = $path;
        }
        // PanelEvent's part is for rows stored before it took the mail sign-in out.
        $text = str_replace($secrets, '[redacted]', PanelEvent::redact($channel->last_error));

        // Also a URL that was cut or written another way: its host only.
        return LogText::mask(preg_replace('~(https?://)(?:[^/\s@"\']*@)?([^/\s"\'?#]+)[^\s"\']*~i', '$1$2/[redacted]', $text) ?? '');
    }
}
