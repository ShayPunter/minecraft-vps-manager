<?php

namespace App\Servers;

use App\Enums\RunStatus;
use App\Jobs\CheckUnresponsiveRun;
use App\Models\ServerRun;
use App\Models\ServerRunLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Crash handling while a server is online (Shay, Nov 29: "I had a crash and it still reports
 * as it being online when its not … if it detects the server isnt running it will re-run the
 * start command on the VPS").
 *
 * - systemd restarts Minecraft itself whenever it exits (`Restart=always`, CloudInit).
 * - The watchdog's minute ping marks a run that stops answering (`unresponsive_since`), so the
 *   pages say "Not responding" instead of "Online".
 * - After `minecraft.unresponsive_restart_minutes` (3) missed pings in a row, CheckUnresponsiveRun
 *   asks systemd over SSH: not running → start it; restarting or still booting → wait;
 *   running a while and the port dead (or open but silent) → restart it. If the VPS says
 *   Minecraft listens but the app can't reach it, it's the network: nothing is restarted.
 * - More than `minecraft.crash_loop_restarts` restarts (systemd's or the app's) within
 *   `minecraft.online_crash_window_minutes` stop the run, saving the world, with one alert.
 * - A restart that doesn't bring it back holds off the idle stop only for so long (restartFailed()).
 */
class CrashGuard
{
    /** Line starts that mark a restart the app made (source "watchdog"). */
    public const STARTED_AGAIN = 'Started Minecraft again';

    public const RESTARTED = 'Restarted Minecraft';

    public function __construct(
        private readonly RemoteShell $shell,
        private readonly MinecraftProbe $probe,
        private readonly RunLog $log,
        private readonly Alerter $alerter,
        private readonly ServerLauncher $launcher,
    ) {}

    /**
     * After the watchdog's ping of an online run. Saves the run's crash fields; true when the
     * run was stopped here (a crash loop) or is coming back (no idle stop meanwhile).
     */
    public function afterPing(ServerRun $run, ?int $players): bool
    {
        if ($players !== null) {
            if ($run->unresponsive_since !== null) {
                if ($run->restarting_since !== null) {
                    $this->note($run, 'Minecraft answers again.');
                    $run->recovered_at = now();
                }

                $run->unresponsive_since = null;
                $run->restarting_since = null;
                $run->save();
            }

            return $this->stopIfLooping($run);
        }

        if ($run->unresponsive_since === null) {
            $run->unresponsive_since = now();
            $run->save();
        }

        if ($this->stopIfLooping($run)) {
            return true;
        }

        // N missed pings in a row: the first was N-1 minutes ago.
        $after = max(1, (int) config('minecraft.unresponsive_restart_minutes'));

        if ($run->unresponsive_since->lte(now()->subMinutes($after - 1)->addSeconds(5)) && Cache::add("mvm:crash-check:{$run->id}", 1, 55)) {
            CheckUnresponsiveRun::dispatch($run->id);
        }

        return $run->restarting_since !== null && ! $this->restartFailed($run);
    }

    /**
     * Still no answer after the time a restart may take plus the server's idle minutes: it isn't
     * coming back by itself. From then on the idle stop counts again, so a VPS nobody can play
     * on doesn't keep running (#7178). One alert per outage.
     */
    private function restartFailed(ServerRun $run): bool
    {
        $minutes = $this->graceMinutes($run) + $run->server->idle_minutes;

        if ($run->restarting_since === null || $run->restarting_since->gt(now()->subMinutes($minutes))) {
            return false;
        }

        if (Cache::add("mvm:restart-failed:{$run->id}:{$run->restarting_since->getTimestamp()}", 1, 86400)) {
            $message = "Minecraft stopped answering and didn't come back within {$minutes} minutes of a restart. "
                .'The app now stops the server like an idle one and tries to save the world first. Check the log for the cause.';
            $this->note($run, $message);
            $this->alerter->send("{$run->server->name} didn't come back after a restart", $message, $run->server->name);
        }

        return true;
    }

    /**
     * CheckUnresponsiveRun: ask systemd what Minecraft is doing and start or restart it.
     */
    public function check(ServerRun $run): void
    {
        $run->refresh();

        if ($run->status !== RunStatus::Online || $run->unresponsive_since === null || $run->ipv4 === null) {
            return;
        }

        $server = $run->server;

        try {
            $result = $this->shell->run($run->ipv4, CloudInit::healthCommand($server), 20, $run->ssh_private_key, $run->ssh_host_key);
        } catch (RemoteShellException $e) {
            Log::info("Run {$run->id}: couldn't ask the VPS about Minecraft: {$e->getMessage()}");

            return;
        }

        $health = UnitHealth::parse($result->output);

        if ($health === null) {
            Log::info("Run {$run->id}: unexpected health answer: ".mb_substr($result->output, 0, 300));

            return;
        }

        $graceSeconds = $this->graceMinutes($run) * 60;

        if ($health->isComingBack()) {
            $this->markRestarting($run);

            return;
        }

        if (! $health->isRunning()) {
            $this->act($run, CloudInit::startCommand($server), 60,
                self::STARTED_AGAIN.": it wasn't running (systemd: {$health->activeState}, result {$health->result}, exit status {$health->exitStatus}).");

            return;
        }

        $uptime = $health->uptimeSeconds();

        if ($uptime !== null && $uptime < $graceSeconds) {
            // systemd restarted it (or the app did) and it's still loading: give it time.
            $this->markRestarting($run);

            return;
        }

        $port = (int) config('minecraft.port');

        // Listening on the VPS but unreachable from here: the network, not Minecraft.
        if ($health->listening && ! $this->probe->acceptsConnections($run->ipv4, $port)) {
            if (Cache::add("mvm:crash-network:{$run->id}", 1, 1800)) {
                $this->note($run, "Minecraft doesn't answer this app, but the VPS says it's listening on port {$port}: that looks like a network problem, so it wasn't restarted.");
            }

            return;
        }

        // Missed pings so far: one a minute since the first.
        $minutes = (int) $run->unresponsive_since->diffInMinutes(now()) + 1;
        $why = $health->listening ? 'its port takes connections but it never answers' : 'nothing listens on its port';
        $this->act($run, CloudInit::restartCommand($server), 420,
            self::RESTARTED.": it hadn't answered for {$minutes} minutes ({$why}).");
    }

    /**
     * Restarts within the window since the run came online: systemd's own (its "Scheduled
     * restart job" lines) and the app's.
     */
    public function restartsInWindow(ServerRun $run): int
    {
        if ($run->online_at === null) {
            return 0;
        }

        $since = now()->subMinutes($this->windowMinutes($run));

        if ($run->online_at->greaterThan($since)) {
            $since = $run->online_at;
        }

        $own = ServerRunLog::query()
            ->where('server_run_id', $run->id)
            ->where('created_at', '>=', $since)
            ->where('source', 'watchdog')
            ->where(fn ($q) => $q
                ->where('line', 'like', self::STARTED_AGAIN.'%')
                ->orWhere('line', 'like', self::RESTARTED.'%'))
            ->count();

        return $own + RunLog::restartLines($run, $since)->count();
    }

    /**
     * Long enough for the app's own restarts to add up: a Minecraft that hangs after each one
     * is only restarted again once its grace time is over (#7178).
     */
    private function windowMinutes(ServerRun $run): int
    {
        return max(
            (int) config('minecraft.online_crash_window_minutes'),
            (int) config('minecraft.crash_loop_restarts') * $this->graceMinutes($run),
        );
    }

    private function stopIfLooping(ServerRun $run): bool
    {
        $restarts = $this->restartsInWindow($run);
        $limit = (int) config('minecraft.crash_loop_restarts');

        if ($restarts < $limit) {
            return false;
        }

        $window = $this->windowMinutes($run);
        $message = "Minecraft crashed and restarted {$restarts} times within {$window} minutes, so the server was stopped and the world on the VPS saved. Check the log for the crash.";

        if (! $this->launcher->requestStop($run, 'crash_loop')) {
            return false;
        }

        $this->note($run, $message);
        $run->error = $message;
        $run->save();
        $this->alerter->send("{$run->server->name} kept crashing", $message, $run->server->name);

        return true;
    }

    private function act(ServerRun $run, string $command, int $timeout, string $line): void
    {
        $this->markRestarting($run);

        try {
            $result = $this->shell->run((string) $run->ipv4, $command, $timeout, $run->ssh_private_key, $run->ssh_host_key);
        } catch (RemoteShellException $e) {
            Log::info("Run {$run->id}: couldn't restart Minecraft: {$e->getMessage()}");

            return;
        }

        $this->note($run, $result->succeeded() ? $line : "{$line} systemd refused (exit {$result->exitCode}): ".mb_substr(trim($result->output), -300));
    }

    private function markRestarting(ServerRun $run): void
    {
        if ($run->restarting_since === null) {
            $run->restarting_since = now();
            $run->save();
        }
    }

    /**
     * How long a (re)started Minecraft may load before it counts as hung.
     */
    private function graceMinutes(ServerRun $run): int
    {
        return (int) config($run->server->software->isPack() ? 'minecraft.pack_restart_grace_minutes' : 'minecraft.restart_grace_minutes');
    }

    private function note(ServerRun $run, string $line): void
    {
        $this->log->append($run, 'watchdog', $line);
    }
}
