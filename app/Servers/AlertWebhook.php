<?php

namespace App\Servers;

use App\Models\AlertSetting;
use App\WorldStorage\Links\LinkRefused;
use App\WorldStorage\Links\PinnedHttpsFetcher;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\TransportSharing;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * The webhook alerts are posted to (#6545): the address saved in Admin → Alerts, else
 * MVM_ALERT_DISCORD_WEBHOOK. Discord gets a message, any other address a small JSON body.
 *
 * A saved address must be https at a public address, checked on every post, and the connection
 * goes to the address that was checked. Whoever has a webhook's address can post to it, so no
 * error here ever holds it: only its host.
 */
class AlertWebhook
{
    public const FROM_PAGE = 'page';

    public const FROM_ENV = 'env';

    public function __construct(private readonly PinnedHttpsFetcher $guard) {}

    /**
     * Where alerts go now, null when there's no webhook.
     *
     * @return self::FROM_*|null
     */
    public function source(): ?string
    {
        if (AlertSetting::query()->exists()) {
            return self::FROM_PAGE;
        }

        return $this->envUrl() !== null ? self::FROM_ENV : null;
    }

    /** What the page may show of it: "discord.com". */
    public function host(): ?string
    {
        try {
            $url = $this->savedUrl() ?? $this->envUrl();
        } catch (DecryptException) {
            return null;
        }

        return $url === null ? null : (string) parse_url($url, PHP_URL_HOST);
    }

    /**
     * Why an address can't be used, null when it can.
     */
    public function problemWith(string $url): ?string
    {
        try {
            $this->guard->target($url);

            return null;
        } catch (LinkRefused $e) {
            return $e->getMessage();
        }
    }

    /**
     * Post one alert. Returns what went wrong, null when it arrived (or there's no webhook).
     */
    public function send(string $title, string $message, ?string $server = null): ?string
    {
        try {
            $saved = $this->savedUrl();
        } catch (DecryptException) {
            return 'The saved webhook can\'t be read any more (APP_KEY changed). Paste it again in Admin → Alerts.';
        }

        $url = $saved ?? $this->envUrl();

        if ($url === null) {
            return null;
        }

        $host = (string) parse_url($url, PHP_URL_HOST);
        $body = $saved === null || self::isDiscord($url)
            ? ['content' => mb_substr("**{$title}**\n{$message}", 0, 2000), 'allowed_mentions' => ['parse' => []]]
            : ['title' => $title, 'message' => $message, 'server' => $server, 'time' => now()->utc()->toIso8601String()];

        try {
            // The environment's address is the operator's own, so it isn't checked.
            $status = $this->post($url, $body, $saved === null ? null : $this->guard->target($url));
        } catch (LinkRefused $e) {
            return $e->getMessage();
        } catch (ConnectionException $e) {
            // Its message holds the whole address.
            return str_contains(strtolower($e->getMessage()), 'certificate')
                ? "{$host}'s certificate isn't valid."
                : "Couldn't connect to {$host}, or it didn't answer within 10 seconds.";
        }

        return match (true) {
            $status >= 200 && $status < 300 => null,
            $status === 404 => "{$host} says there's no such webhook (HTTP 404).",
            default => "{$host} answered HTTP {$status}.",
        };
    }

    public static function isDiscord(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return preg_match('/^(?:(?:ptb|canary)\.)?discord(?:app)?\.com$/', $host) === 1
            && str_starts_with((string) parse_url($url, PHP_URL_PATH), '/api/');
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array{host: string, port: int, address: string}|null  $pin  connect to this address only
     *
     * @throws ConnectionException
     */
    protected function post(string $url, array $body, ?array $pin): int
    {
        $request = Http::timeout(10)->withoutRedirecting()->withUserAgent('MinecraftVPSManager (alerts)');

        if ($pin !== null) {
            $address = str_contains($pin['address'], ':') ? "[{$pin['address']}]" : $pin['address'];

            // Its own handler: a shared connection could go to an address nobody checked.
            $request = $request->setHandler(new CurlHandler(['transport_sharing' => TransportSharing::NONE, 'max_idle_handles' => 0]))
                ->withOptions(['proxy' => '', 'curl' => [CURLOPT_RESOLVE => ["{$pin['host']}:{$pin['port']}:{$address}"]]]);
        }

        return $request->post($url, $body)->status();
    }

    /**
     * @throws DecryptException
     */
    private function savedUrl(): ?string
    {
        return AlertSetting::query()->first()?->webhook_url;
    }

    private function envUrl(): ?string
    {
        $url = config('minecraft.alert_discord_webhook');

        return is_string($url) && $url !== '' ? $url : null;
    }
}
