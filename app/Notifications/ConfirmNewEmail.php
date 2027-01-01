<?php

namespace App\Notifications;

use App\Models\EmailChange;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the new address (#7179). It may be a stranger's after a typo, so it says nothing about the account.
 */
class ConfirmNewEmail extends Notification
{
    public function __construct(
        #[\SensitiveParameter] public readonly string $url,
    ) {}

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
            ->subject('Minecraft VPS Manager: confirm your new email address')
            ->line('Open this link while you are logged in. From then on, this is the email address you log in with.')
            ->action('Use this email address', $this->url)
            ->line('The link works for '.EmailChange::HOURS.' hours. If you did not ask for this, you can ignore this email.');
    }
}
