<?php

namespace App\Servers;

use App\Enums\RunStatus;
use App\Minecraft\Software;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Servers as the pages show them: status, address and players once online, the last
 * error, and what the viewer may do (start; stop if they're an admin or started it).
 */
class ServerPresenter
{
    /** A run in one of these can be stopped by hand (provisioning can't: no VPS yet). */
    private const STOPPABLE = [RunStatus::Booting, RunStatus::Starting, RunStatus::Online, RunStatus::StopFailed];

    /** What non-admins see instead of a run's error (#5527): what to do next (#6741). */
    public const PUBLIC_START_ERROR = 'You can try once more. If it fails again, tell an admin.';

    public const PUBLIC_STOP_ERROR = "It's still saving. The app tries again every 10 minutes.";

    /** How a status looks on every page (#6740), in the order of the lists. */
    private const LOOKS = ['online', 'moving', 'attention', 'off'];

    /** Between Start and Online. */
    private const STARTING = [RunStatus::Provisioning, RunStatus::Booting, RunStatus::Starting];

    /**
     * @param  Builder<Server>  $query
     * @return Collection<int, array<string, mixed>>
     */
    public static function list(Builder $query, ?User $viewer = null): Collection
    {
        $servers = $query->with(['activeRun', 'latestRun'])->orderBy('name')->get();
        $limits = new StartLimits($servers, $viewer);
        // Not on the public home page: strangers needn't know who can join what (#6735).
        $whitelists = $viewer !== null ? Whitelists::on($servers) : [];

        // What's on first, then what's on its way, then trouble (#6740); by name within each.
        // The pages keep the order they were opened with (useStableOrder).
        return $servers->toBase()
            ->map(fn (Server $server): array => self::one($server, $viewer, $limits, $whitelists[$server->id] ?? null))
            ->sortBy(fn (array $server): int|false => array_search($server['look'], self::LOOKS, true))
            ->values();
    }

    /**
     * @param  bool|null  $whitelist  only invited players can join (Whitelists); null = don't say
     * @return array<string, mixed>
     */
    public static function one(Server $server, ?User $viewer = null, ?StartLimits $limits = null, ?bool $whitelist = null): array
    {
        $limits ??= new StartLimits(collect([$server]), $viewer);
        $admin = $viewer?->isAdmin() === true;
        $status = $server->status();
        $run = $server->activeRun;
        $latest = $server->latestRun;

        [$error, $errorLabel] = match (true) {
            $run?->status === RunStatus::StopFailed => [$run->error, 'Stop failed'],
            $run === null && $latest?->status === RunStatus::Failed => [$latest->error, 'Last start failed'],
            $run === null && $latest?->status === RunStatus::Stopped && $latest->stop_reason === 'crash_loop' => [$latest->error, 'Stopped after crashes'],
            $run === null && $latest?->status === RunStatus::Stopped && $latest->stop_reason === 'vps_gone' => [$latest->error, 'Stopped without saving'],
            default => [null, null],
        };
        $health = $status === RunStatus::Online && $run !== null ? self::healthOf($run) : null;

        // The error text holds script output, SSH/provider messages, storage user@host and
        // VPS addresses (#5527): admins only. Everyone else gets what to do next (#6741).
        if ($error !== null && ! $admin) {
            [$error, $errorLabel] = [self::nextStep($run ?? $latest), null];
        }

        return [
            'id' => $server->id,
            'name' => $server->name,
            'slug' => $server->slug,
            'description' => $server->description,
            'icon_url' => $server->icon_url,
            'visibility' => $server->visibility->value,
            'game' => self::game($server, $run),
            'whitelist' => $whitelist,
            'status' => $status->value,
            'status_label' => self::healthLabel($health)
                // A start that updates it (#6115) takes longer, so say so.
                ?? ($run?->update_to !== null && in_array($status, self::STARTING, true) ? "Updating to {$run->updateLabel()}" : ($admin ? $status->label() : self::plainLabel($status))),
            'look' => self::look($status, $health),
            // Not for admins, whose status label names the step (#6741).
            'progress' => $admin ? null : self::progress($status),
            'last_stop' => $run === null && $errorLabel === null && $error === null ? self::lastStop($latest) : null,
            // Online, but Minecraft isn't answering (CrashGuard): not_responding, restarting.
            'health' => $health,
            // The server's name once its record points at this VPS (#5338), else the IP.
            'address' => $status === RunStatus::Online && $run?->ipv4 !== null
                ? ($run->dns_record_id !== null && $run->dns_name !== null ? $run->dns_name : $run->ipv4)
                    .((int) config('minecraft.port') === 25565 ? '' : ':'.config('minecraft.port'))
                : null,
            'ip_address' => $status === RunStatus::Online ? $run?->ipv4 : null,
            // Admins only: why the name isn't set (players just see the IP).
            'dns_error' => $admin ? $run?->dns_error : null,
            // Admins only: the VPS is in a fallback location, because its own had no room.
            'location_note' => $admin && $run?->location !== null && $run->location !== $server->location
                ? "Running in {$run->location}: {$server->location} had no room for {$server->server_type}."
                : null,
            'players_online' => $status === RunStatus::Online ? $run?->players_online : null,
            'idle_minutes' => $server->idle_minutes,
            // When the watchdog stops it if nobody is on (#5378), and the seconds left from
            // this answer, so the page counts down without trusting the viewer's clock.
            // 0 = due: the watchdog's next minute stops it. Null unless online.
            ...self::idleStop($status === RunStatus::Online ? $run : null, $server->idle_minutes),
            // When its maximum uptime ends, whoever is on (#7837).
            'max_uptime_ends_at' => $status === RunStatus::Online ? $run?->maxUptimeEndsAt($server->max_uptime_hours)?->toIso8601String() : null,
            ...self::bootEstimate($server, $run, $status),
            // Its next (or current) start downloads and installs a whole modpack (#6743).
            'installs_pack' => $server->software->isPack() && BootEstimate::installs($server),
            // The last start never got there, for the tab's title (#6743).
            'start_failed' => $run === null && $latest?->status === RunStatus::Failed,
            'error' => $error,
            'error_label' => $errorLabel,
            'can_start' => $run === null,
            // Why Start can't work right now, before anyone presses it (#6742).
            'start_blocked' => $run === null ? $limits->blocking($server) : null,
            'can_stop' => $run !== null && self::mayStop($run, $viewer),
            'can_force_delete' => $run?->status === RunStatus::StopFailed && $admin,
            'can_view_log' => $admin,
        ];
    }

    /**
     * An online run whose Minecraft isn't answering (CrashGuard): "restarting" once systemd
     * or the app is bringing it back, "not_responding" from the second missed ping, else null.
     */
    public static function healthOf(ServerRun $run): ?string
    {
        if ($run->status !== RunStatus::Online || $run->unresponsive_since === null) {
            return null;
        }

        if ($run->restarting_since !== null) {
            return 'restarting';
        }

        // The second missed ping in a row (they're a minute apart): one alone can be a blip.
        return $run->unresponsive_since->lte(now()->subSeconds(50)) ? 'not_responding' : null;
    }

    public static function healthLabel(?string $health): ?string
    {
        return match ($health) {
            'restarting' => 'Restarting Minecraft',
            'not_responding' => 'Not responding',
            default => null,
        };
    }

    /**
     * A run's error as this viewer may see it: the text for admins, $public for everyone else
     * (#5527), null when there's none.
     */
    public static function errorFor(?string $error, ?User $viewer, string $public = self::PUBLIC_START_ERROR): ?string
    {
        if ($error === null) {
            return null;
        }

        return $viewer?->isAdmin() === true ? $error : $public;
    }

    /**
     * What a player or guest can do about a run that went wrong (#6741), without its details.
     */
    private static function nextStep(?ServerRun $run): string
    {
        return match (true) {
            $run?->status === RunStatus::StopFailed => self::PUBLIC_STOP_ERROR,
            $run?->stop_reason === 'vps_gone' => 'It stopped without saving, so the world is as it was before that. You can start it again.',
            $run?->status === RunStatus::Stopped => 'It kept crashing, so it was stopped. '.self::PUBLIC_START_ERROR,
            in_array($run?->stop_reason, ['admin', 'starter'], true) => 'It was stopped before it was ready. You can start it again.',
            default => "It didn't start. ".self::PUBLIC_START_ERROR,
        };
    }

    /**
     * The status in words for people who don't know what a VPS is (#6741).
     */
    private static function plainLabel(RunStatus $status): string
    {
        return match (true) {
            in_array($status, self::STARTING, true) => 'Starting',
            $status === RunStatus::StopFailed => "Couldn't stop yet",
            default => $status->label(),
        };
    }

    private static function progress(RunStatus $status): ?string
    {
        return match ($status) {
            RunStatus::Provisioning => 'Step 1 of 3: getting a machine.',
            RunStatus::Booting => 'Step 2 of 3: setting it up.',
            RunStatus::Starting => 'Step 3 of 3: loading the world.',
            default => null,
        };
    }

    /**
     * What someone needs to have to join (#6735): Java Edition, in which version or with which
     * modpack. Null for what the app doesn't know (custom software, a pack from a URL).
     *
     * @return array{label: string, version: string|null, kind: string, pack: string|null}
     */
    private static function game(Server $server, ?ServerRun $run): array
    {
        $software = $server->software;
        $version = $server->minecraft_version;

        // While an update runs (#6115) the server is on the new version, though it only moves
        // to it when the stop has saved the world.
        if ($run?->update_to !== null) {
            $software = $run->update_software ?? $software;
            // A modpack's is named after the pack (#7095).
            $version = $run->update_pack !== null ? $run->update_pack['minecraft_version'] ?? null : $run->update_to;
        }

        $pack = $software === Software::Modrinth ? $server->modrinth_title : null;
        $kind = $software->isPack() ? 'pack' : $software->value;
        $what = match (true) {
            $pack !== null => $pack,
            $kind === 'pack' => 'modpack',
            $software === Software::Custom => null,
            default => trim("{$software->label()} {$version}"),
        };

        return [
            'label' => 'Java Edition'.($what !== null ? " · {$what}" : ''),
            'version' => $software === Software::Custom ? null : $version,
            'kind' => $kind,
            'pack' => $pack,
        ];
    }

    /**
     * online, moving (on its way), attention (someone has to look, or it costs money), off.
     */
    private static function look(RunStatus $status, ?string $health): string
    {
        return match (true) {
            $health === 'not_responding', $status === RunStatus::StopFailed => 'attention',
            $health === 'restarting' => 'moving',
            $status === RunStatus::Online => 'online',
            $status->isActive() => 'moving',
            default => 'off',
        };
    }

    /**
     * Why and when it stopped (#6741), for whoever comes back and finds it off. No names.
     *
     * @return array{reason: string, at: string, saved: bool}|null
     */
    private static function lastStop(?ServerRun $run): ?array
    {
        if ($run?->status !== RunStatus::Stopped || $run->ended_at === null) {
            return null;
        }

        return [
            'reason' => in_array($run->stop_reason, ['idle', 'max_uptime', 'admin', 'starter', 'update'], true) ? $run->stop_reason : 'other',
            'at' => $run->ended_at->toIso8601String(),
            'saved' => $run->saved_world_archive_id !== null,
        ];
    }

    /**
     * @return array{stops_at: string|null, stops_in_seconds: int|null}
     */
    private static function idleStop(?ServerRun $run, int $idleMinutes): array
    {
        $stopsAt = $run?->idleStopsAt($idleMinutes);

        return [
            'stops_at' => $stopsAt?->toIso8601String(),
            'stops_in_seconds' => $stopsAt === null ? null : max(0, (int) now()->diffInSeconds($stopsAt, false)),
        ];
    }

    /**
     * How long a start usually takes (#5379), sent while it can be started or is starting,
     * and how long this start has been going, from the server's clock.
     *
     * @return array{typical_boot_seconds: int|null, boot_elapsed_seconds: int|null}
     */
    private static function bootEstimate(Server $server, ?ServerRun $run, RunStatus $status): array
    {
        $starting = $run !== null && in_array($status, self::STARTING, true);

        if ($run !== null && ! $starting) {
            return ['typical_boot_seconds' => null, 'boot_elapsed_seconds' => null];
        }

        return [
            'typical_boot_seconds' => BootEstimate::typicalSeconds($server),
            'boot_elapsed_seconds' => $starting && $run->created_at !== null
                ? max(0, (int) $run->created_at->diffInSeconds(now()))
                : null,
        ];
    }

    /**
     * Admins can stop any server; anyone signed in can stop a run they started themselves.
     */
    public static function mayStop(ServerRun $run, ?User $viewer): bool
    {
        if ($viewer === null || ! in_array($run->status, self::STOPPABLE, true)) {
            return false;
        }

        return $viewer->isAdmin() || ($run->started_by !== null && $run->started_by === $viewer->id);
    }
}
