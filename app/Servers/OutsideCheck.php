<?php

namespace App\Servers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Tells a service outside this app that the scheduler is alive (#9347), after every pass of
 * servers:watch. The service (an Uptime Kuma "Push" monitor, or anything else that wants a GET)
 * warns when the calls stop. That covers what SchedulerAlerts can't: nothing here running at all.
 *
 * Whoever has the address can send the signal, so no message or log line ever holds it: only its host.
 */
class OutsideCheck
{
    /** Short, because the scheduler waits for it. */
    private const TIMEOUT_SECONDS = 5;

    public function host(): ?string
    {
        $url = $this->url();

        return $url === null ? null : (string) parse_url($url, PHP_URL_HOST);
    }

    /** From the scheduler: a service that's away must not disturb the watchdog, so this only logs, once an hour. */
    public function afterWatch(): void
    {
        $problem = $this->signal();

        if ($problem !== null && Cache::add('mvm:outside-check-problem', 1, 3600)) {
            Log::warning("The outside check didn't get its signal: {$problem}");
        }
    }

    /**
     * Send one signal. Returns what went wrong, null when it arrived (or no address is set).
     */
    public function signal(): ?string
    {
        $url = $this->url();

        if ($url === null) {
            return null;
        }

        $host = $this->host();

        if (! str_starts_with(strtolower($url), 'https://') || $host === '') {
            return 'MVM_OUTSIDE_CHECK_URL has to be a whole address that starts with https://.';
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)->connectTimeout(self::TIMEOUT_SECONDS)
                ->withoutRedirecting()->withUserAgent('MinecraftVPSManager (outside check)')->get($url);
        } catch (ConnectionException) {
            // Its message holds the whole address.
            return "Couldn't connect to {$host}, or it didn't answer within ".self::TIMEOUT_SECONDS.' seconds.';
        }

        return match (true) {
            ! $response->successful() => "{$host} answered HTTP {$response->status()}.",
            // Uptime Kuma says so in the body, for example for a monitor that's paused.
            $response->json('ok') === false => "{$host} didn't accept it. Check that the monitor is active.",
            default => null,
        };
    }

    private function url(): ?string
    {
        $url = config('minecraft.outside_check_url');

        return is_string($url) && $url !== '' ? $url : null;
    }
}
