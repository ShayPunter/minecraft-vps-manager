<?php

namespace App\Waker;

use App\Dns\Dns;
use App\Enums\RunStatus;
use App\Enums\Visibility;
use App\Http\ClientIp;
use App\Models\Server;
use App\Models\ServerRun;
use App\Servers\BootEstimate;
use App\Servers\ServerLauncher;
use App\Servers\StartRefused;
use App\Servers\Whitelists;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * What the waker tells players (#5620), from the server the typed address names.
 *
 * Server list: the server's name, then a line saying how it is ("Asleep. Join to start
 * it."), its icon, and the state ("Asleep", "Starting") where the player count usually is:
 * the version name is shown, in red, whenever its protocol isn't the client's, so it gets -1.
 *
 * Joining starts a stopped server that wakes on join, within JoinStarts' limits (#7200), the cap
 * and this class's per-IP limit. With the whitelist on, only for a name that's on it.
 *
 * Anyone can ask, and names are easy to guess: a server that isn't public is never named here,
 * and neither is its IP address (#7200). Its players find both on the website.
 */
class WakerReplies implements Replies
{
    /** Join attempts that may start a server, per IP per minute (like the website's Start). */
    public const STARTS_PER_MINUTE = 5;

    private const STARTING = [RunStatus::Provisioning, RunStatus::Booting, RunStatus::Starting];

    public function __construct(
        private readonly Dns $dns,
        private readonly ServerLauncher $launcher,
        private readonly Favicons $favicons,
    ) {}

    public function status(string $host): array
    {
        $server = $this->serverFor($host);

        if ($server === null) {
            return self::entry('No server here', 'No server has this address.', 'Nothing at this address');
        }

        if ($server->visibility !== Visibility::Public) {
            return self::entry('Private', 'Join to start it, or see how it is on the website.', 'Private server');
        }

        $run = $server->activeRun()->first();

        $usual = $run === null ? $this->usualStart($server) : null;

        [$state, $line] = match (true) {
            $run === null => ['Asleep', 'Asleep. Join to start it'.($usual !== null ? " (ready in {$usual})" : '').'.'],
            in_array($run->status, self::STARTING, true) => ['Starting', 'Starting: '.$this->timeLeft($server, $run)],
            $run->status === RunStatus::Online => ['Online', $this->ownRecord($run)
                ? "It's up! Refresh in a minute to see it."
                : 'Up at '.$this->ipAddress($run).'. Join that address.'],
            default => ['Stopping', 'Saving and stopping. Try again in a few minutes.'],
        };

        return self::entry($state, $line, $server->name, $this->favicons->get($server));
    }

    public function join(string $host, ?string $player, string $ip): string
    {
        $server = $this->serverFor($host);

        if ($server === null) {
            return 'There is no server at this address.';
        }

        $public = $server->visibility === Visibility::Public;
        $name = $public ? $server->name : 'This server';
        $run = $server->activeRun()->first();

        if ($run !== null) {
            return match (true) {
                in_array($run->status, self::STARTING, true) => "{$name} is starting: ".$this->timeLeft($server, $run).' Join again then.',
                $run->status === RunStatus::Online => $this->ownRecord($run)
                    ? "{$name} is up! Your computer still has its old address: wait a minute and join again."
                    : ($public
                        ? "{$name} is up at ".$this->ipAddress($run).'. Join that address.'
                        : "{$name} is up. Its address is on the website: ".config('app.url')),
                default => "{$name} is saving its world and stopping. Join again in a few minutes to start it.",
            };
        }

        // Minecraft would turn them away once it runs. The name is only what the client says, so
        // the daily limit holds as well.
        if (! Whitelists::lets($server, $player)) {
            return "You aren't on this server's whitelist, so joining doesn't start it.";
        }

        if (! RateLimiter::attempt('waker-start:'.ClientIp::group($ip), self::STARTS_PER_MINUTE, fn (): bool => true, 60)) {
            return 'Too many tries. Wait a minute and join again.';
        }

        try {
            $this->launcher->start($server, null, $ip, byJoin: true);
        } catch (StartRefused $e) {
            return $public
                ? "{$name} can't start: {$e->getMessage()}"
                : 'This server can\'t start right now. See why on the website: '.config('app.url');
        } catch (Throwable $e) {
            Log::error("Waker: start of {$server->slug} failed: {$e->getMessage()}");

            return 'Something went wrong starting '.($public ? $name : 'this server').'. Try the website: '.config('app.url');
        }

        // The name is what the client sent, not checked with Mojang.
        Log::info('Server started by a join', ['server' => $server->slug, 'player' => $player, 'ip' => $ip]);

        $usual = $this->usualStart($server);
        $named = $public ? $name : 'this server';

        return $usual !== null
            ? "Starting {$named} for you! It's usually ready in {$usual}: join again then."
            : "Starting {$named} for you! Join again in a few minutes.";
    }

    /**
     * The server whose name the player typed: <subdomain>.<the DNS zone's domain>. Only one
     * that wakes on join: the others have no business here.
     */
    private function serverFor(string $host): ?Server
    {
        $domain = $this->dns->saved()?->domain;

        if ($domain === null || ! str_ends_with($host, '.'.$domain)) {
            return null;
        }

        $subdomain = substr($host, 0, -strlen('.'.$domain));

        return $subdomain === '' ? null : Server::query()->where('subdomain', $subdomain)->where('wake_on_join', true)->first();
    }

    /**
     * "about N min" for a start of this server (BootEstimate), or null without history.
     */
    private function usualStart(Server $server): ?string
    {
        $seconds = BootEstimate::typicalSeconds($server);

        return $seconds === null ? null : 'about '.self::minutes($seconds);
    }

    private function timeLeft(Server $server, ServerRun $run): string
    {
        $typical = BootEstimate::typicalSeconds($server);

        if ($typical === null || $run->created_at === null) {
            return 'it will be ready soon.';
        }

        $left = $typical - (int) $run->created_at->diffInSeconds(now());

        return $left > 0 ? 'about '.self::minutes($left).' left.' : 'any moment now.';
    }

    /**
     * Whether the server's name points at this run's VPS (else players need its IP).
     */
    private function ownRecord(ServerRun $run): bool
    {
        return $run->dns_record_id !== null;
    }

    private function ipAddress(ServerRun $run): string
    {
        $port = (int) config('minecraft.port');

        return $run->ipv4.($port === 25565 ? '' : ":{$port}");
    }

    private static function minutes(int $seconds): string
    {
        return max(1, (int) ceil($seconds / 60)).' min';
    }

    /**
     * @return array<string, mixed>
     */
    private static function entry(string $state, string $line, string $name, ?string $favicon = null): array
    {
        $entry = [
            'version' => ['name' => $state, 'protocol' => -1],
            'players' => ['max' => 0, 'online' => 0, 'sample' => []],
            'description' => [
                'text' => $name,
                'color' => 'white',
                'extra' => [['text' => "\n".$line, 'color' => 'gray']],
            ],
            'enforcesSecureChat' => false,
        ];

        if ($favicon !== null) {
            $entry['favicon'] = $favicon;
        }

        return $entry;
    }
}
