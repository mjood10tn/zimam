<?php

namespace App\Notifications;

use App\Mcp\LogText;
use App\Models\NotificationChannel;
use App\Notifications\Channels\WebhookChannel;
use App\Settings\PanelSettings;
use App\Support\SmtpHost;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * One event the panel tells the owner about (R05-D11, R05-D12): a monitoring
 * warning, a failed job, a backup's outcome, and so on. $type is the event
 * a channel subscribes to (NotificationChannel::EVENTS). Sent on the
 * panel's queue, 3 tries with growing delays: a failed try is put back with
 * a delay instead of holding the worker, so other queued jobs keep running.
 * After the last try the channel keeps the error.
 *
 * The title and body may hold text from the agent or a site, so each
 * channel escapes them for its format.
 */
class PanelEvent extends Notification implements ShouldQueue
{
    use Queueable;

    /** Longer text is cut, under every provider's limit. */
    public const MAX_BODY = 1500;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(
        public readonly string $type,
        public readonly string $title,
        public readonly string $body,
        public readonly bool $cleared = false,
        public ?int $channelId = null,
    ) {}

    /** @return list<int> seconds before the second and third try */
    public function backoff(): array
    {
        return [60, 300];
    }

    /** @return list<string> */
    public function via(NotificationChannel $notifiable): array
    {
        $this->channelId = $notifiable->id;

        return [$notifiable->type === NotificationChannel::EMAIL ? 'mail' : WebhookChannel::class];
    }

    /** The body cut to the providers' limits. */
    public function shortBody(): string
    {
        return mb_strlen($this->body) > self::MAX_BODY ? mb_substr($this->body, 0, self::MAX_BODY).'…' : $this->body;
    }

    /**
     * Mail through the owner's SMTP server, as a mailer made for this send.
     * The host is checked again here, right before the connection, and the
     * connection goes to the checked address. Without TLS only to a private
     * address and without a login, whatever was saved.
     */
    public function toMail(NotificationChannel $notifiable): MailMessage
    {
        $smtp = app(PanelSettings::class)->smtp();
        if (($smtp['host'] ?? '') === '') {
            throw new RuntimeException(__('zimam.notify.smtp.missing'));
        }
        $hosts = app(SmtpHost::class);
        $address = $hosts->pinned($smtp['host'], (int) $smtp['port']);
        $security = $smtp['security'] ?? 'starttls';
        if ($security === 'none') {
            if (($refusal = $hosts->noTlsRefusal($address, $smtp['username'] ?? '', $smtp['password'] ?? '')) !== null) {
                throw new RuntimeException($refusal);
            }
        }
        // The queue worker lives on and keeps a mailer it has built, so without
        // this it would go on using the old settings.
        Mail::purge('zimam-notify');
        config(['mail.mailers.zimam-notify' => [
            'transport' => 'smtp',
            'scheme' => $security === 'tls' ? 'smtps' : 'smtp',
            'host' => str_contains($address, ':') ? "[{$address}]" : $address,
            'port' => (int) $smtp['port'],
            'username' => ($smtp['username'] ?? '') ?: null,
            'password' => ($smtp['password'] ?? '') ?: null,
            'timeout' => 10,
            'require_tls' => $security !== 'none',
            'auto_tls' => $security !== 'none',
        ]]);
        // The certificate must still be for the host the owner typed, not for
        // the address. PHP wants the name without brackets or a final dot, and
        // TLS allows only names, no addresses, as the server name it sends.
        $name = rtrim(trim($smtp['host'], '[]'), '.');
        $stream = Mail::mailer('zimam-notify')->getSymfonyTransport()->getStream();
        $stream->setStreamOptions(array_replace_recursive($stream->getStreamOptions(), ['ssl' => [
            'peer_name' => $name,
            'SNI_enabled' => filter_var($name, FILTER_VALIDATE_IP) === false,
        ]]));

        return (new MailMessage)
            ->mailer('zimam-notify')
            ->from($smtp['from'])
            ->subject('[Zimam] '.$this->title)
            ->line($this->shortBody());
    }

    /** A mail went out: the channel's last error is over. WebhookChannel does this itself. */
    public function afterSending(NotificationChannel $notifiable, string $channel, mixed $response): void
    {
        // No response: nothing was sent, as when the channel has no address.
        if ($channel === 'mail' && $response !== null) {
            $notifiable->update(['last_error' => null, 'last_sent_at' => now()]);
        }
    }

    /** Shorter than this is no key, and taking it out everywhere would garble the text. */
    private const MIN_SECRET = 6;

    /**
     * A mail server's error without the sign-in (v1.1.0, D9): at some
     * providers the username is the key itself. Symfony's sentence loses it
     * whatever it is; a server's own echo only when it is long enough to tell.
     */
    public static function redact(string $text): string
    {
        // Settings that can't be read must not turn a failed send into another error.
        $smtp = rescue(fn (): array => app(PanelSettings::class)->smtp(), [], false);
        $secrets = array_filter([$smtp['username'] ?? '', $smtp['password'] ?? ''], fn (string $secret): bool => strlen($secret) >= self::MIN_SECRET);

        return LogText::mask(str_replace($secrets, '[redacted]', $text));
    }

    /**
     * Why a send failed, for the owner: Symfony's text for missing TLS doesn't
     * say which setting to change. When EHLO itself failed, Symfony adds the
     * server's answer as the previous exception; that is the reason. Without
     * one, the server answered EHLO and offered no STARTTLS.
     */
    public static function reason(Throwable $e): string
    {
        if (! $e instanceof TransportExceptionInterface || ! str_contains($e->getMessage(), 'TLS required but neither')) {
            return self::redact($e->getMessage());
        }

        return self::redact($e->getPrevious()?->getMessage() ?? __('zimam.notify.smtp.no_starttls'));
    }

    /** The last try failed: the channel shows why. */
    public function failed(Throwable $e): void
    {
        if ($this->channelId !== null) {
            NotificationChannel::whereKey($this->channelId)->update(['last_error' => mb_substr(self::reason($e), 0, 1000)]);
        }
    }
}
