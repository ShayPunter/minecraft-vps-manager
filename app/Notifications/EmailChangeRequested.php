<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the address the account has now (#7179).
 */
class EmailChangeRequested extends Notification
{
    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Minecraft VPS Manager: your email address is about to change')
            ->line('Somebody who is logged in to your account asked to move it to another email address. That happens when the link sent to the new address is opened.')
            ->line('If this was you, there is nothing to do here.')
            ->line('If it was not you, choose a new password now. That stops the change.')
            ->action('Choose a new password', route('security.edit'));
    }
}
