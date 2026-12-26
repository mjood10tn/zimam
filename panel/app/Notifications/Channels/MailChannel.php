<?php

namespace App\Notifications\Channels;

use App\Notifications\PanelEvent;
use Illuminate\Notifications\Channels\MailChannel as Base;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Laravel's mail channel, with the sign-in taken out of a transport's error
 * before anyone keeps it (v1.1.0, D9): the queue worker writes it to the
 * panel's log, which AI tools read, and to failed_jobs. The original goes
 * along nowhere, or its message would be written beside this one.
 */
final class MailChannel extends Base
{
    public function send($notifiable, Notification $notification)
    {
        try {
            return parent::send($notifiable, $notification);
        } catch (TransportExceptionInterface $e) {
            throw new TransportException(PanelEvent::reason($e), (int) $e->getCode());
        }
    }
}
