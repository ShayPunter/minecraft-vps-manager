<?php

namespace App\Servers;

use App\Cloud\CloudException;
use App\Cloud\CloudProvider;
use App\Dns\Dns;
use App\Enums\RunStatus;
use App\Enums\UpdateState;
use App\Models\Server;
use App\Models\ServerRun;
use App\Waker\Favicons;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Keeps the bill down without losing a world (#5283).
 *
 *   watch() every minute: moves starting runs on, gives up on runs that never come online,
 *           stops online servers at their maximum uptime (#7837), and those nobody has
 *           played on for the server's idle minutes.
 *   sweep() every 10 minutes: deletes VPSes with the app's label that no active run knows,
 *           retries failed stops, deletes the app's DNS records no active run owns (#5338),
 *           fixes the waker's records and icons (#5620), checks versions against the saved
 *           worlds (#6553), and alerts once on runs older than
 *           max_run_hours.
 *
 * Every step and every run is tried on its own (#7215): an error with one is logged, and the
 * rest still gets its turn. Both say false when something went wrong, which fails the command
 * and alerts (SchedulerAlerts).
 */
class Watchdog
{
    /** Unexpected errors in this pass. */
    private int $errors = 0;

    public function __construct(
        private readonly ServerLauncher $launcher,
        private readonly MinecraftProbe $probe,
        private readonly CloudProvider $cloud,
        private readonly Alerter $alerter,
        private readonly Dns $dns,
        private readonly Favicons $favicons,
        private readonly CrashGuard $crashGuard,
        private readonly WorldVersion $worldVersion,
        private readonly LogPuller $logPuller,
    ) {}

    public function watch(): bool
    {
        return $this->steps([
            'advance starting runs' => function (): void {
                $this->errors += $this->launcher->advanceActive(force: true);
            },
            'give up on slow starts' => $this->abandonSlowStarts(...),
            'maximum uptime' => $this->stopAtMaxUptime(...),
            'idle servers' => $this->stopIdleServers(...),
            'read silent logs' => $this->logPuller->pullSilent(...),
        ]);
    }

    public function sweep(): bool
    {
        return $this->steps([
            'stuck stops' => $this->failStuckStops(...),
            'failed stops' => $this->retryFailedStops(...),
            'long runs' => $this->alertLongRuns(...),
            'orphan VPSes' => $this->deleteOrphans(...),
            'orphan SSH keys' => $this->deleteOrphanKeys(...),
            'orphan DNS records' => $this->dns->deleteOrphans(...),
            'waker DNS records' => fn () => $this->dns->syncParked(),
            'versions of saved worlds' => $this->worldVersion->checkSaved(...),
            'waker icons' => $this->warmWakerIcons(...),
        ]);
    }

    /**
     * @param  array<string, Closure(): mixed>  $steps
     */
    private function steps(array $steps): bool
    {
        $this->errors = 0;

        foreach ($steps as $what => $step) {
            $this->attempt($what, $step);
        }

        return $this->errors === 0;
    }

    /**
     * @param  Closure(): mixed  $work
     */
    private function attempt(string $what, Closure $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            $this->errors++;
            Log::error("Watchdog, {$what}: ".$e::class.': '.Str::limit($e->getMessage(), 500));
        }
    }

    /**
     * @param  Closure(ServerRun): mixed  $work
     * @return Closure(ServerRun): void
     */
    private function forEachRun(string $what, Closure $work): Closure
    {
        // Returns nothing: a false would end each().
        return function (ServerRun $run) use ($what, $work): void {
            $this->attempt("{$what}, run {$run->id}", fn () => $work($run));
        };
    }

    /**
     * The waker reads server icons from the cache only (#5620): fetch them here.
     */
    private function warmWakerIcons(): void
    {
        foreach (Server::query()->where('wake_on_join', true)->whereNotNull('icon_url')->get() as $server) {
            try {
                $this->favicons->warm($server);
            } catch (Throwable $e) {
                Log::info("Waker icon of {$server->slug} not refreshed: {$e->getMessage()}");
            }
        }
    }

    /**
     * Managed SSH keys no active run uses (#5324): left behind when the provider couldn't be
     * reached as a run ended. A key labelled with an active run's id is kept, so a run that's
     * still provisioning (key made, id not saved yet) isn't hit. Keys without the label, such
     * as one Shay added by hand, are never touched.
     */
    private function deleteOrphanKeys(): void
    {
        try {
            $keys = $this->cloud->managedSshKeys();
        } catch (CloudException $e) {
            Log::warning("SSH key sweep skipped: {$e->getMessage()}");

            return;
        }

        $active = ServerRun::query()->active()->get(['id', 'provider_ssh_key_id']);
        $knownKeyIds = $active->pluck('provider_ssh_key_id')->filter()->all();
        $activeRunIds = $active->pluck('id')->all();

        foreach ($keys as $key) {
            if (in_array($key->id, $knownKeyIds, true) || ($key->runId() !== null && in_array($key->runId(), $activeRunIds, true))) {
                continue;
            }

            try {
                $this->cloud->deleteSshKey($key->id);
            } catch (CloudException $e) {
                Log::warning("Couldn't delete orphan SSH key {$key->id}: {$e->getMessage()}");
            }
        }
    }

    private function abandonSlowStarts(): void
    {
        // Each server's own timeout (Server::bootTimeoutMinutes()), so every start still
        // coming up is read; there are only ever max_running of them.
        ServerRun::query()
            ->active()
            ->whereIn('status', [RunStatus::Provisioning, RunStatus::Booting, RunStatus::Starting])
            ->with('server.currentWorldArchive')
            ->get()
            ->each($this->forEachRun('give up on a slow start', function (ServerRun $run): void {
                $minutes = $run->server->bootTimeoutMinutes($run->update_pack !== null);
                // No running VPS yet: that part gets minecraft.vps_timeout_minutes, not the
                // whole start's time (which grows with the world, #54).
                $noVpsYet = in_array($run->status, [RunStatus::Provisioning, RunStatus::Booting], true);

                if ($noVpsYet) {
                    $minutes = min($minutes, (int) config('minecraft.vps_timeout_minutes'));
                }

                if ($run->created_at === null || $run->created_at->gt(now()->subMinutes($minutes))) {
                    return;
                }

                $error = match ($run->status) {
                    RunStatus::Provisioning => "The VPS wasn't created within {$minutes} minutes of starting. "
                        .'The queue worker may be stopped or busy (php artisan app:doctor checks it): start it again once it runs.',
                    RunStatus::Booting => "The VPS didn't boot within {$minutes} minutes of starting, so it was deleted. "
                        .'Hetzner took the order but never reported it running: start it again, or add a fallback location under Machine.',
                    default => "It wasn't online within {$minutes} minutes of starting, so the VPS was deleted. "
                        .'Check the start command and the server type, or give it longer under "Give up on a start after" on the server page.',
                };

                try {
                    $this->launcher->abandon($run, $error);
                } catch (CloudException $e) {
                    Log::warning("Couldn't delete the VPS of slow run {$run->id}: {$e->getMessage()}");

                    return;
                }

                // A failed update sent its own alert (#6115).
                if ($run->update_state !== UpdateState::Failed) {
                    $this->alerter->send("{$run->server->name} didn't start", $error, $run->server->name);
                }
            }));
    }

    /**
     * The server's maximum uptime (#7837), counted from when it came online: a normal stop,
     * whoever is on and whether or not Minecraft answers. Admins hear about it an hour before.
     */
    private function stopAtMaxUptime(): void
    {
        ServerRun::query()
            ->active()
            ->where('status', RunStatus::Online)
            ->whereHas('server', fn ($query) => $query->whereNotNull('max_uptime_hours'))
            ->with('server')
            ->get()
            ->each($this->forEachRun('maximum uptime', function (ServerRun $run): void {
                $hours = $run->server->max_uptime_hours;
                $endsAt = $run->maxUptimeEndsAt($hours);

                if ($endsAt === null) {
                    return;
                }

                if ($endsAt->lessThanOrEqualTo(now())) {
                    $this->launcher->requestStop($run, 'max_uptime');

                    return;
                }

                // With a limit of one hour the warning would come with the start itself.
                if ($hours === 1 || $run->max_uptime_alerted_hours === $hours || $endsAt->greaterThan(now()->addHour())) {
                    return;
                }

                $run->max_uptime_alerted_hours = $hours;
                $run->save();

                $minutes = (int) ceil(now()->diffInSeconds($endsAt) / 60);

                $this->alerter->send(
                    "{$run->server->name} stops in {$minutes} ".($minutes === 1 ? 'minute' : 'minutes'),
                    "It reaches its maximum uptime of {$hours} hours then. The world is saved and the server stops, also with players on. "
                    .'To keep it online longer, raise "Stop after a maximum uptime" under Machine on the server page.',
                    $run->server->name,
                );
            }));
    }

    private function stopIdleServers(): void
    {
        $port = (int) config('minecraft.port');

        ServerRun::query()
            ->active()
            ->where('status', RunStatus::Online)
            ->whereNotNull('ipv4')
            ->with('server')
            ->get()
            ->each($this->forEachRun('idle check', function (ServerRun $run) use ($port): void {
                $players = $this->probe->playersOnline((string) $run->ipv4, $port);

                $run->players_online = $players;
                $run->checked_at = now();

                if ($players !== null && $players > 0) {
                    $run->last_players_at = now();
                }

                $run->save();

                // Crash handling (CrashGuard): no idle stop while it's coming back, and a
                // crash loop has just stopped it.
                if ($this->crashGuard->afterPing($run, $players)) {
                    return;
                }

                // Idle time counts from when it came online (boot time never counts) or
                // from the last minute someone was on, whichever is later. A server that
                // stops answering counts as idle: it's either crashed or about to be.
                // The pages count down to the same time (ServerPresenter, #5378).
                $stopsAt = $run->idleStopsAt($run->server->idle_minutes);

                if ($stopsAt !== null && $stopsAt->lessThanOrEqualTo(now())) {
                    $this->launcher->requestStop($run, 'idle');
                }
            }));
    }

    /**
     * A stop whose job never finished (the worker died) gets retried like a failed one. Each
     * server's own limit (Server::stuckStopMinutes()): a big world's save runs longer.
     */
    private function failStuckStops(): void
    {
        ServerRun::query()
            ->active()
            ->where('status', RunStatus::Stopping)
            ->with('server.currentWorldArchive')
            ->get()
            ->filter(fn (ServerRun $run): bool => $run->updated_at !== null
                && $run->updated_at->lessThanOrEqualTo(now()->subMinutes($run->server->stuckStopMinutes())))
            ->each($this->forEachRun('stuck stop', fn (ServerRun $run) => $this->launcher->stopFailed($run, "The stop didn't finish (is the queue worker running?).")));
    }

    private function retryFailedStops(): void
    {
        ServerRun::query()
            ->active()
            ->where('status', RunStatus::StopFailed)
            ->get()
            ->each($this->forEachRun('failed stop', fn (ServerRun $run) => $this->launcher->requestStop($run, $run->stop_reason ?? 'retry')));
    }

    private function deleteOrphans(): void
    {
        try {
            $vpses = $this->cloud->managedServers();
        } catch (CloudException $e) {
            Log::warning("Orphan sweep skipped: {$e->getMessage()}");

            return;
        }

        $active = ServerRun::query()->active()->get(['id', 'provider_server_id']);
        $knownVpsIds = $active->pluck('provider_server_id')->filter()->all();
        $activeRunIds = $active->pluck('id')->all();
        $deleted = [];

        foreach ($vpses as $vps) {
            // The VPS name ends in the run id (mvm-<slug>-<run>), so a VPS whose run is still
            // being provisioned (id not saved yet) isn't mistaken for an orphan.
            $runId = preg_match('/-(\d+)$/', $vps->name, $m) === 1 ? (int) $m[1] : null;

            if (in_array($vps->id, $knownVpsIds, true) || ($runId !== null && in_array($runId, $activeRunIds, true))) {
                continue;
            }

            try {
                $this->cloud->deleteServer($vps->id);
                $deleted[] = "{$vps->name} ({$vps->id})";
            } catch (CloudException $e) {
                Log::warning("Couldn't delete orphan VPS {$vps->id}: {$e->getMessage()}");
            }
        }

        if ($deleted !== []) {
            $this->alerter->send(
                'Deleted VPSes no server was using',
                'The sweep found and deleted: '.implode(', ', $deleted).'. No world was saved from them.',
            );
        }
    }

    private function alertLongRuns(): void
    {
        $hours = (int) config('minecraft.max_run_hours');

        ServerRun::query()
            ->active()
            ->whereNull('long_run_alerted_at')
            ->where('created_at', '<=', now()->subHours($hours))
            ->with('server')
            ->get()
            ->each($this->forEachRun('long run', function (ServerRun $run) use ($hours): void {
                $run->long_run_alerted_at = now();
                $run->save();

                $this->alerter->send(
                    "{$run->server->name} has been running for {$hours} hours",
                    "It was started {$run->created_at?->diffForHumans()} and is {$run->status->label()}. "
                    .'If nobody is playing, stop it in Admin → Servers.',
                    $run->server->name,
                );
            }));
    }
}
