<?php

namespace App\Servers;

use App\Enums\Role;
use App\Models\User;
use App\Notifications\ServerAlert;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Tells a person something needs them: a VPS kept because its world couldn't be saved,
 * a server that never came online, one that's been running for hours. Mail goes to
 * MVM_ALERT_MAIL, or to every admin when that's empty; a webhook is posted too when one is
 * set (AlertWebhook, #6545). Always logged. Never throws: an alert that fails
 * must not stop the watchdog.
 */
class Alerter
{
    public function __construct(private readonly AlertWebhook $webhook) {}

    /**
     * @param  string|null  $server  the name of the server it's about
     */
    public function send(string $subject, string $message, ?string $server = null): void
    {
        Log::warning("[alert] {$subject}: {$message}");

        $configured = config('minecraft.alert_mail');
        $addresses = is_string($configured) && $configured !== ''
            ? [$configured]
            : User::query()->where('role', Role::Admin)->pluck('email')->all();

        if ($addresses !== []) {
            try {
                Notification::route('mail', $addresses)->notify(new ServerAlert($subject, $message));
            } catch (Throwable $e) {
                Log::error("Couldn't mail the alert: {$e->getMessage()}");
            }
        }

        try {
            $error = $this->webhook->send($subject, $message, $server);
        } catch (Throwable $e) {
            // Only the kind: a message could hold the webhook's address, which is a secret.
            $error = 'Unexpected '.$e::class.'.';
        }

        if ($error !== null) {
            Log::error("Couldn't post the alert to the webhook: {$error}");
        }
    }
}
