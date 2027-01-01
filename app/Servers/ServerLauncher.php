<?php

namespace App\Servers;

use App\Cloud\CloudException;
use App\Cloud\CloudProvider;
use App\Cloud\ServerSpec;
use App\Dns\Dns;
use App\Enums\RunStatus;
use App\Enums\UpdateState;
use App\Jobs\AdvanceActiveRuns;
use App\Jobs\PrepareServerRun;
use App\Jobs\ProvisionServerRun;
use App\Jobs\StopServerRun;
use App\Minecraft\Installer;
use App\Minecraft\InstallPlan;
use App\Minecraft\Modrinth\ModrinthException;
use App\Minecraft\Modrinth\ModrinthSource;
use App\Minecraft\Packs\PackPlan;
use App\Minecraft\Software;
use App\Minecraft\VersionSource;
use App\Minecraft\VersionSourceException;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\ServerRunLog;
use App\Models\User;
use App\Models\WorldArchive;
use App\WorldStorage\Archives;
use App\WorldStorage\S3Transfers;
use App\WorldStorage\S3Upload;
use App\WorldStorage\StorageSettings;
use App\WorldStorage\StorageUnavailable;
use App\WorldStorage\WorldStorage;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The run state machine: every status change of a ServerRun happens here.
 *
 *   start()     → provisioning (and queues ProvisionServerRun)
 *   provision() → booting, or failed when the provider refuses
 *   advance()   → starting once the VPS runs, online once Minecraft takes connections
 *   requestStop() → stopping (and queues StopServerRun)
 *   stop()      → saves the world over SSH, deletes the VPS → stopped;
 *                 stop_failed (VPS kept, alert sent) when either step fails, except a run that
 *                 never came online: that VPS is deleted without a save (#6540)
 *   abandon()   → failed, VPS deleted (never came online: nothing to save)
 *
 * A server with an update queued (#6115, VersionUpdates) gets it on its next run: prepare()
 * keeps the current archive as the rollback point and puts the new version on top of the
 * world, finishUpdateBoot() waits for "Done", and the save moves the server to the version.
 * A run that ends before that saves nothing (closeUpdate()).
 */
class ServerLauncher
{
    public function __construct(
        private readonly CloudProvider $cloud,
        private readonly MinecraftProbe $probe,
        private readonly RemoteShell $shell,
        private readonly Alerter $alerter,
        private readonly WorldStorage $storage,
        private readonly Archives $archives,
        private readonly Dns $dns,
        private readonly S3Transfers $s3,
        private readonly RunLog $log,
        private readonly VersionSource $versions,
        private readonly ModrinthSource $modrinth,
        private readonly FileManager $files,
        private readonly WorldVersion $worldVersion,
    ) {}

    /**
     * $byJoin: a player joined the name of a server with Wake on join (the waker, #5818). The
     * admin turned that on for this server, so the guest rules don't apply; the cap does.
     * $maintenance: "Update now" (#6115). Nobody can join, and it stops once it's updated.
     *
     * @throws StartRefused
     */
    public function start(Server $server, ?User $user, ?string $ip, bool $byJoin = false, bool $maintenance = false): ServerRun
    {
        // Without world storage a stop couldn't save the world (#5288): don't start at all.
        try {
            $this->storage->settings();
        } catch (StorageUnavailable $e) {
            Log::warning("Start of {$server->slug} refused: {$e->getMessage()}");

            throw StartRefused::noWorldStorage($user);
        }

        // Minecraft would stop at once, after a VPS was made and paid for (#6749).
        if ($server->needsEula()) {
            throw StartRefused::eulaNotAccepted($server->name, $user);
        }

        try {
            $run = Cache::lock('mvm:start', 15)->block(5, fn (): ServerRun => DB::transaction(function () use ($server, $user, $ip, $byJoin, $maintenance): ServerRun {
                // As it is now: an admin may have deleted it since the page was opened (#7196).
                $current = Server::query()->find($server->id) ?? throw StartRefused::deleted($server->name);

                if ($server->activeRun()->exists()) {
                    throw StartRefused::alreadyRunning($server->name);
                }

                $cap = (int) config('minecraft.max_running');

                $active = ServerRun::query()->active()->count();

                if ($active >= $cap) {
                    throw StartRefused::capReached($cap);
                }

                // Guests (public card, share link) have their own budget and leave a slot free (#5526).
                // A join on a Wake on join server has its own (#5818, #7200).
                if ($byJoin) {
                    JoinStarts::check($server, $active, $cap);
                } elseif ($user === null) {
                    GuestStarts::check($server, $active, $cap);
                }

                $run = new ServerRun;
                $run->server_id = $server->id;
                $run->active_server_id = $server->id;
                $run->started_by = $user?->id;
                $run->started_from_ip = $ip;
                $run->started_by_join = $byJoin;
                $run->maintenance = $maintenance;
                $run->status = RunStatus::Provisioning;

                // The queued update (#6115) as it is now: queueing another one doesn't change this run.
                if ($current->updating_to !== null) {
                    $run->update_to = $current->updating_to;
                    $run->update_software = $current->updating_software;
                    $run->update_pack = $current->updating_pack;
                    $run->update_java_version = $current->update_java_version;
                    $run->update_state = UpdateState::Waiting;
                }

                $run->save();

                return $run;
            }));
        } catch (LockTimeoutException) {
            throw StartRefused::busy();
        } catch (UniqueConstraintViolationException) {
            // The unique active_server_id caught a start the lock didn't (e.g. a lock-less cache).
            throw StartRefused::alreadyRunning($server->name);
        }

        ProvisionServerRun::dispatch($run->id);

        return $run;
    }

    /**
     * Ask the provider for the VPS. Runs in the queued ProvisionServerRun job.
     */
    public function provision(ServerRun $run): void
    {
        // What the database says, not what the caller held: the saves below must never write
        // back a status that a stop or a timeout has changed since.
        $run->refresh();

        if ($run->status !== RunStatus::Provisioning) {
            return;
        }

        $server = $run->server;
        $name = "mvm-{$server->slug}-{$run->id}";

        // A key pair of its own for this VPS (#5324). The private half is saved (encrypted)
        // before the public half goes to the provider, so a key that exists there always has
        // a run that can log in with it, or gets cleaned up with that run.
        $keys = SshKeyPair::generate($name);
        $run->ssh_private_key = $keys->privateKey;
        // And the VPS's own host key (#5527): cloud-init installs it, every login checks it.
        // Only the public half is kept; the private one goes to the VPS in its user data.
        $hostKey = SshKeyPair::generate("host-{$name}");
        $run->ssh_host_key = SshRemoteShell::keyBlob($hostKey->publicKey);
        $run->save();

        try {
            $sshKey = $this->cloud->createSshKey($name, $keys->publicKey, [
                CloudProvider::RUN_ID_LABEL => (string) $run->id,
            ]);
        } catch (CloudException $e) {
            $this->fail($run, "The cloud provider refused the VPS's SSH key: {$e->getMessage()}");

            return;
        }

        $run->provider_ssh_key_id = $sshKey->id;
        $run->save();

        // Its own location, then each fallback while Hetzner has no room for the type
        // (Shay, Nov 29). Any other refusal ends the start, as before.
        $vps = null;
        $madeIn = $server->location;
        $full = [];
        $lastError = '';
        $userData = CloudInit::for($server, $hostKey, $run->update_java_version, $run->update_software !== null
            ? Installer::commandFor($server->start_command, $run->update_software)
            : null);

        foreach ($this->locationsFor($server) as $location) {
            try {
                $vps = $this->cloud->createServer(new ServerSpec(
                    name: $name,
                    serverType: $server->server_type,
                    location: $location,
                    minecraftServerId: $server->id,
                    sshKeyIds: [$sshKey->id],
                    userData: $userData,
                ));
                $madeIn = $location;

                break;
            } catch (CloudException $e) {
                if (! $e->isOutOfCapacity()) {
                    $this->fail($run, "The cloud provider refused to create the VPS: {$e->getMessage()}");

                    return;
                }

                Log::info("Run {$run->id}: no room for {$server->server_type} in {$location}: {$e->getMessage()}");
                $full[] = $location;
                $lastError = $e->getMessage();
            }
        }

        if ($vps === null) {
            $where = implode(', ', $full);
            $this->fail($run, count($full) > 1
                ? "No location had room for {$server->server_type} ({$where}). Try again later. Last answer: {$lastError}."
                : "The cloud provider has no room for {$server->server_type} in {$where} right now ({$lastError}). Try again later, or add a fallback location under Machine.");

            return;
        }

        if ($madeIn !== $server->location) {
            Log::info("Run {$run->id}: made in {$madeIn}, the fallback for {$server->location}.");
        }

        // A stop or a boot timeout may have ended the run while the provider was busy creating
        // the VPS: then nobody wants it, so it goes straight away instead of waiting for the sweep.
        $run->refresh();

        if ($run->status !== RunStatus::Provisioning) {
            $this->cloud->deleteServer($vps->id);
            $this->releaseKey($run, $sshKey->id);

            return;
        }

        $run->provider_server_id = $vps->id;
        $run->location = $madeIn;
        $run->server_type = $server->server_type;
        $run->ipv4 = $vps->ipv4;
        $run->status = RunStatus::Booting;
        $run->checked_at = now();
        $run->save();
        $this->log->note($run, "Made a {$server->server_type} VPS in {$madeIn}. Waiting for it to boot.");

        $this->pointDns($run);
    }

    /**
     * ProvisionServerRun broke on something other than a provider refusal. A run that is still
     * provisioning fails now; a VPS it may have made is deleted (or, if its id was never
     * saved, the sweep finds it by the run id in its name).
     */
    public function provisionCrashed(ServerRun $run, string $message): void
    {
        $run->refresh();

        if ($run->status !== RunStatus::Provisioning) {
            return;
        }

        Log::error("Run {$run->id}: creating the VPS failed: {$message}");

        if ($run->provider_server_id !== null) {
            try {
                $this->cloud->deleteServer($run->provider_server_id);
            } catch (CloudException $e) {
                Log::warning("Run {$run->id}: VPS not deleted, the sweep will: {$e->getMessage()}");
            }
        }

        $this->fail($run, "Creating the VPS failed: {$message}");
    }

    /**
     * The server's own location, then the fallbacks where its type can still be ordered.
     * If the provider's list can't be read, every fallback is tried: Hetzner refuses a type
     * it doesn't sell there anyway, and that refusal ends the start.
     *
     * @return non-empty-list<string>
     */
    private function locationsFor(Server $server): array
    {
        [$own, $fallbacks] = [$server->location, array_slice($server->locationsToTry(), 1)];

        try {
            $type = app(ServerCatalog::class)->findType($server->server_type);
        } catch (CloudException) {
            $type = null;
        }

        if ($type !== null) {
            $fallbacks = array_values(array_filter($fallbacks, fn (string $location): bool => $type->availableIn($location)));
        }

        return [$own, ...$fallbacks];
    }

    /**
     * For a page view (home, dashboard, share page): queue AdvanceActiveRuns when a booting or
     * starting run is due a check (#5752). The request itself never waits on Hetzner,
     * Cloudflare, the Minecraft port or SSH; the page's next poll shows what the job found.
     */
    public function advanceSoon(): void
    {
        if ($this->dueRuns()->exists()) {
            AdvanceActiveRuns::dispatch();
        }
    }

    /**
     * Move every booting/starting run on, at most once per check interval each.
     * Runs in AdvanceActiveRuns (queued by page views, so a watched start feels quick) and
     * every minute in servers:watch ($force: whatever the interval).
     *
     * One advance per run at a time (#5752): each run is locked while it's checked, and
     * (without $force) claimed by moving checked_at on in one UPDATE that only matches while
     * it's still due, so two workers that read the same due run make one set of provider calls.
     *
     * An error with one run never keeps the others waiting (#7215).
     *
     * @return int how many runs couldn't be checked because of an unexpected error
     */
    public function advanceActive(bool $force = false): int
    {
        $interval = (int) config('minecraft.check_interval');
        $failed = 0;

        $this->dueRuns($force)
            ->with('server')
            ->get()
            ->each(function (ServerRun $run) use ($force, $interval, &$failed): void {
                // Longer than the worst case of one advance (Hetzner 30 s, Cloudflare 10 s,
                // the probe and the SSH restart check 20 s), so it can't lapse mid-check.
                $lock = Cache::lock("mvm:advance:{$run->id}", 180);

                if (! $lock->get()) {
                    return;
                }

                try {
                    // What the database says now: another check may have moved it on, or a
                    // stop may have begun, since the list was read.
                    $run->refresh();

                    if (! in_array($run->status, [RunStatus::Booting, RunStatus::Starting], true)
                        || (! $force && ! $this->claim($run, $interval))) {
                        return;
                    }

                    $this->advance($run);
                } catch (CloudException $e) {
                    // A provider hiccup isn't a failed start: try again next time.
                    Log::warning("Couldn't check run {$run->id}: {$e->getMessage()}");
                    $run->checked_at = now();
                    $run->save();
                } catch (Throwable $e) {
                    $failed++;
                    Log::error("Couldn't check run {$run->id}: ".$e::class.': '.Str::limit($e->getMessage(), 500));
                    // Not through the model: what it holds may be what couldn't be saved.
                    ServerRun::query()->whereKey($run->id)->update(['checked_at' => now()]);
                } finally {
                    $lock->release();
                }
            });

        return $failed;
    }

    /**
     * Booting/starting runs, only those due a check unless $force.
     *
     * @return Builder<ServerRun>
     */
    private function dueRuns(bool $force = false): Builder
    {
        $interval = (int) config('minecraft.check_interval');

        return ServerRun::query()
            ->active()
            ->whereIn('status', [RunStatus::Booting, RunStatus::Starting])
            ->when(! $force, fn ($query) => $query->where(fn ($q) => $q
                ->whereNull('checked_at')
                ->orWhere('checked_at', '<=', now()->subSeconds($interval))));
    }

    /**
     * Take this check for ourselves: true when this UPDATE moved checked_at on, false when
     * another check got there first (it's no longer due).
     */
    private function claim(ServerRun $run, int $interval): bool
    {
        $now = now();

        $claimed = ServerRun::query()
            ->whereKey($run->id)
            ->where(fn ($q) => $q
                ->whereNull('checked_at')
                ->orWhere('checked_at', '<=', $now->copy()->subSeconds($interval)))
            ->update(['checked_at' => $now]) === 1;

        if ($claimed) {
            $run->checked_at = $now;
            $run->syncOriginalAttribute('checked_at');
        }

        return $claimed;
    }

    /**
     * @throws CloudException
     */
    public function advance(ServerRun $run): void
    {
        $run->checked_at = now();

        if ($run->status === RunStatus::Booting && $run->provider_server_id !== null) {
            $vps = $this->cloud->findServer($run->provider_server_id);

            if ($vps === null) {
                $this->fail($run, 'The VPS disappeared while it was booting.');

                return;
            }

            $run->ipv4 = $vps->ipv4 ?? $run->ipv4;

            if ($vps->isRunning()) {
                $run->status = RunStatus::Starting;
                // Once more now the VPS runs: covers an IP that came late, or a DNS hiccup at create.
                $run->save();
                $this->log->note($run, 'The VPS has booted. Logging in to set it up.');
                $this->pointDns($run);
            }
        }

        // The VPS is up: the world goes in and Minecraft starts (PrepareServerRun, once).
        if ($run->status === RunStatus::Starting && $run->prepared_at === null) {
            $run->save();
            $this->queuePrepare($run);
            $run->refresh();

            if ($run->status !== RunStatus::Starting || $run->prepared_at === null) {
                return;
            }

            $run->checked_at = now();
        }

        if ($run->update_state === UpdateState::Installing) {
            $run->save();

            if ($this->finishUpdateBoot($run)) {
                return;
            }
        } elseif ($run->status === RunStatus::Starting && $run->ipv4 !== null
            && $this->probe->acceptsConnections($run->ipv4, (int) config('minecraft.port'))) {
            $run->status = RunStatus::Online;
            $run->online_at = now();
        }

        $run->save();

        // Minecraft keeps crashing and systemd keeps restarting it (#5376): no point waiting
        // for the boot timeout, every minute of it is paid for. (A starting run gets here only
        // once it's set up: the block above returns until then.)
        if ($run->status === RunStatus::Starting) {
            $restarts = $this->restartsSoFar($run);
            $limit = (int) config('minecraft.crash_loop_restarts');

            if ($restarts >= $limit) {
                $this->giveUpOnCrashLoop($run, $restarts);
            }
        }
    }

    /**
     * An update's first start (#6115): an open port isn't enough, since Minecraft opens it
     * before it loads the world. The journal has to say "Done", with none of the known failure
     * causes in it. Then the run goes on as usual, or stops by itself when it was "Update now".
     * False while it's still starting.
     */
    private function finishUpdateBoot(ServerRun $run): bool
    {
        if ($run->ipv4 === null
            || (! $run->maintenance && ! $this->probe->acceptsConnections($run->ipv4, (int) config('minecraft.port')))) {
            return false;
        }

        try {
            $journal = $this->shell->run($run->ipv4, CloudInit::journalCommand($run->server), 20, $run->ssh_private_key, $run->ssh_host_key);
        } catch (RemoteShellException $e) {
            Log::info("Run {$run->id}: couldn't read Minecraft's log during the update: {$e->getMessage()}");

            return false;
        }

        // A stop may have begun meanwhile.
        $run->refresh();

        if ($run->status !== RunStatus::Starting) {
            return true;
        }

        $log = implode("\n", RunLog::sinceLastStart(explode("\n", $journal->output)));

        if (! RunLog::reachedDone($log)) {
            return false;
        }

        $cause = RunLog::explain($log);

        if ($cause !== null) {
            try {
                $this->abandon($run, "Minecraft {$run->updateLabel()} started, but its log shows a problem: {$cause}", 'update_failed');
            } catch (CloudException $e) {
                // The next check finds the same and tries again.
                Log::warning("Run {$run->id}: couldn't delete the VPS of a failed update: {$e->getMessage()}");
            }

            return true;
        }

        $run->update_state = UpdateState::Started;

        // The new pack's folder has none of the admins' changes yet; closeUpdate() puts the list back.
        if ($run->update_pack !== null) {
            Server::query()->whereKey($run->server_id)->update(['edited_files' => null]);
        }

        if (! $run->maintenance) {
            $run->status = RunStatus::Online;
            $run->online_at = now();
        }

        $run->save();
        $this->log->append($run, 'prepare', "Minecraft {$run->updateLabel()} loaded the world. The next stop saves it.");

        if ($run->maintenance) {
            $this->requestStop($run, 'update');
        }

        return true;
    }

    /**
     * How often systemd has restarted Minecraft on this run's VPS: from the log the VPS sends
     * (systemd's "restart counter is at N"), or, when no Minecraft lines have arrived a while
     * after setup (the shipper isn't running), straight from systemd over SSH, once a minute.
     */
    private function restartsSoFar(ServerRun $run): int
    {
        $line = RunLog::restartLines($run)->last();

        if ($line !== null && preg_match('/restart counter is at (\d+)/', $line, $m) === 1) {
            return (int) $m[1];
        }

        // Only called once prepared_at is set (advance()).
        $quiet = $run->prepared_at?->lte(now()->subSeconds(90)) === true
            && ! ServerRunLog::query()->where('server_run_id', $run->id)->where('source', 'minecraft')->exists();

        if (! $quiet || $run->ipv4 === null || ! Cache::add("mvm:restart-check:{$run->id}", 1, 60)) {
            return 0;
        }

        try {
            $result = $this->shell->run($run->ipv4, CloudInit::restartsCommand($run->server), 20, $run->ssh_private_key, $run->ssh_host_key);
        } catch (RemoteShellException $e) {
            Log::info("Run {$run->id}: couldn't ask systemd how often Minecraft restarted: {$e->getMessage()}");

            return 0;
        }

        return $result->succeeded() && preg_match('/^\s*(\d+)\s*$/', $result->output, $m) === 1 ? (int) $m[1] : 0;
    }

    private function giveUpOnCrashLoop(ServerRun $run, int $restarts): void
    {
        $error = "Minecraft crashed and was restarted {$restarts} times while starting, so the VPS was deleted instead of waiting for the boot timeout.";

        try {
            $this->abandon($run, $error, 'crash_loop');
        } catch (CloudException $e) {
            // The boot timeout tries again later.
            Log::warning("Run {$run->id}: couldn't delete the VPS of a crash-looping start: {$e->getMessage()}");

            return;
        }

        // A failed update sent its own alert (closeUpdate()).
        if ($run->update_state !== UpdateState::Failed) {
            $this->alerter->send("{$run->server->name} didn't start", (string) $run->error, $run->server->name);
        }
    }

    /**
     * Ask for a stop: marks the run "stopping" and queues StopServerRun, which saves the
     * world and deletes the VPS. False when there's nothing to stop (ended, still being
     * created, or already stopping).
     *
     * @param  string  $reason  idle, max_uptime (#7837), admin, starter, crash_loop, update (#6115: "Update now" is done)
     * @param  bool  $force  skip the world save (an admin's "delete without saving" after a failed stop)
     */
    public function requestStop(ServerRun $run, string $reason, bool $force = false): bool
    {
        $stoppable = $force
            ? [RunStatus::StopFailed]
            : [RunStatus::Booting, RunStatus::Starting, RunStatus::Online, RunStatus::StopFailed];

        $updated = ServerRun::query()
            ->whereKey($run->id)
            ->whereNotNull('active_server_id')
            ->whereIn('status', $stoppable)
            ->update(['status' => RunStatus::Stopping, 'stop_reason' => $reason, 'updated_at' => now()]);

        if ($updated === 0) {
            return false;
        }

        $run->refresh();
        StopServerRun::dispatch($run->id, $force);

        return true;
    }

    /**
     * Runs in StopServerRun. A run that was online gets a clean Minecraft stop over SSH first
     * (`systemctl stop`, which saves the world). If that or the delete fails, the VPS is kept
     * and the run is marked stop_failed with an alert: a world is never lost to save money.
     * A run that never came online has no played world, so there the VPS goes anyway
     * (couldntSave(), #6540).
     * The exception is an update (#6115) stopped before it proved itself: a half-upgraded world
     * must not replace the good one, which is still the server's current archive.
     */
    public function stop(ServerRun $run, bool $force = false): void
    {
        if ($run->status !== RunStatus::Stopping) {
            return;
        }

        $server = $run->server;
        // Minecraft ran on it (prepare.sh started it, or a run from before #5288 came online).
        $started = $run->prepared_at !== null || $run->online_at !== null;

        if (! $force && $started && ! $run->isUnprovenUpdate() && $run->ipv4 !== null && $run->provider_server_id !== null) {
            try {
                $result = $this->shell->run($run->ipv4, CloudInit::stopCommand($server, acceptUnclean: $run->stop_reason === 'crash_loop'), 360, $run->ssh_private_key, $run->ssh_host_key);
            } catch (RemoteShellException $e) {
                $this->couldntSave($run, "Couldn't reach the VPS to save the world: {$e->getMessage()}");

                return;
            }

            if (! $result->succeeded()) {
                $output = trim($result->output);
                $this->couldntSave($run, "Minecraft didn't stop cleanly (exit {$result->exitCode}".($output !== '' ? ": {$output}" : '').').');

                return;
            }

            // A retried stop whose upload already worked (the delete failed) doesn't save twice.
            if ($run->saved_world_archive_id === null && ! $this->saveWorld($run)) {
                return;
            }
        }

        if ($run->provider_server_id !== null) {
            try {
                $this->cloud->deleteServer($run->provider_server_id);
            } catch (CloudException $e) {
                $run->saved_world_archive_id !== null
                    ? $this->stopFailed($run, "The world was saved, but the VPS couldn't be deleted: {$e->getMessage()}")
                    : $this->stopFailed($run, "The VPS couldn't be deleted: {$e->getMessage()}", 'There was no world to save from it.');

                return;
            }
        }

        $this->end($run, RunStatus::Stopped);
    }

    /**
     * A stop couldn't save the world. Keeping the VPS only makes sense while there's a played
     * world on it to save (#6539, #6540):
     *
     * - the VPS no longer exists (deleted by hand, say): the run ends, nothing is left to retry;
     * - the run never came online: nobody played on it, the server's saved world is still the
     *   current one, and a VPS that won't let the app in would cost money for ever. Deleted;
     * - it was online: kept (stopFailed()).
     */
    private function couldntSave(ServerRun $run, string $error): void
    {
        if ($this->vpsIsGone($run)) {
            $message = "The VPS no longer exists at the provider, so nothing could be saved from this run. The last saved world is still there. ({$error})";
            $run->error = mb_substr($message, 0, 1000);
            $run->stop_reason = 'vps_gone';
            $this->end($run, RunStatus::Stopped);
            $this->alerter->send("{$run->server->name} was stopped without saving", $message, $run->server->name);

            return;
        }

        if ($run->cameUp()) {
            $this->stopFailed($run, $error);

            return;
        }

        $this->pullFallbackLog($run);

        try {
            $this->cloud->deleteServer((int) $run->provider_server_id);
        } catch (CloudException $e) {
            $this->stopFailed($run, "It never came online, and the VPS couldn't be deleted: {$e->getMessage()}", 'There was no played world to save from it.');

            return;
        }

        $message = "It never came online, so the VPS was deleted without saving. The last saved world, if there is one, is unchanged. ({$error})";
        $cause = $this->log->diagnose($run);
        $this->fail($run, $cause !== null && ! str_contains($message, $cause) ? "{$message} Likely cause: {$cause}" : $message);
        $this->alerter->send("{$run->server->name} didn't start", (string) $run->error, $run->server->name);
    }

    /**
     * Only a clear "not found" counts: when the provider can't be asked, the VPS may well exist.
     */
    private function vpsIsGone(ServerRun $run): bool
    {
        try {
            return $run->provider_server_id !== null && $this->cloud->findServer($run->provider_server_id) === null;
        } catch (CloudException $e) {
            Log::warning("Run {$run->id}: couldn't ask the provider about its VPS: {$e->getMessage()}");

            return false;
        }
    }

    /**
     * End a run that never came online (boot timeout): delete the VPS, mark it failed.
     *
     * @throws CloudException when the provider won't delete it (the run stays as it was, for the next check)
     */
    public function abandon(ServerRun $run, string $error, string $reason = 'boot_timeout'): void
    {
        if ($run->provider_server_id !== null) {
            // The VPS (and Minecraft's log on it) is about to go: keep its last lines (#5367).
            $this->pullFallbackLog($run);
            $this->cloud->deleteServer($run->provider_server_id);
        }

        $cause = $this->log->diagnose($run);

        $run->stop_reason = $reason;
        $this->fail($run, $cause !== null && ! str_contains($error, $cause) ? "{$error} Likely cause: {$cause}" : $error);
    }

    /**
     * The last journal lines and the setup output, over SSH, before the VPS is deleted. Only
     * a best effort: a VPS that never let the app in has nothing to give.
     */
    private function pullFallbackLog(ServerRun $run): void
    {
        if ($run->ipv4 === null || $run->ended_at !== null) {
            return;
        }

        try {
            $result = $this->shell->run($run->ipv4, RunLog::fallbackCommand($run->server), 25, $run->ssh_private_key, $run->ssh_host_key);
            $this->log->append($run, 'fallback', $result->output);
        } catch (Throwable $e) {
            Log::info("Run {$run->id}: no log pulled before deleting the VPS: {$e->getMessage()}");
        }
    }

    /**
     * The stop didn't finish. The VPS is kept and still counts towards the cap; an admin is
     * told once. The sweep tries again every 10 minutes, and an admin can retry or delete it.
     *
     * @param  string  $why  what the alert says about the world on the VPS
     */
    public function stopFailed(ServerRun $run, string $error, string $why = "It's kept so the world isn't lost."): void
    {
        // A retry keeps the first failure's error until it succeeds: alert once, not every 10 minutes.
        $alreadyFailed = $run->error !== null;
        $run->status = RunStatus::StopFailed;
        $run->error = mb_substr($error, 0, 1000);
        $run->save();

        if (! $alreadyFailed) {
            $this->alerter->send(
                "{$run->server->name} couldn't be stopped",
                "{$error} The VPS is still running (and costing money). {$why} "
                .'The watchdog tries again every 10 minutes. In Admin → Servers you can retry the stop, '
                .'or delete the VPS without saving.',
                $run->server->name,
            );
        }
    }

    /**
     * Runs in PrepareServerRun once the VPS is up (#5288): put the storage login and
     * prepare.sh on it, which waits for cloud-init, downloads and checks the current world
     * and starts Minecraft. A VPS that can't be reached yet (sshd still starting) is tried
     * again on the next check; the boot timeout still applies. A script that fails gives up:
     * the VPS is deleted (Minecraft never ran there, so there's nothing to save).
     */
    public function prepare(ServerRun $run): void
    {
        $run->refresh();

        if ($run->status !== RunStatus::Starting || $run->prepared_at !== null || $run->ipv4 === null) {
            return;
        }

        $server = $run->server;
        $archive = $server->currentWorldArchive;

        // From here on the update has begun (#6115): whatever goes wrong now ends it.
        if ($run->update_to !== null) {
            $run->update_state = UpdateState::Installing;
            $run->save();

            if ($archive === null) {
                $this->giveUp($run, 'There\'s no saved world to update.');

                return;
            }

            if ($archive->pinned_at === null) {
                $run->update_pack !== null
                    ? $archive->pinBeforePack($server, $run->update_to, $run->update_pack['from'], PackUpdates::lostEdits($server))
                    : $archive->pin($server, (string) $run->updateLabel());
            }
        }

        try {
            $storage = $archive !== null ? $this->storage->settings() : null;
        } catch (StorageUnavailable $e) {
            $this->giveUp($run, "The saved world couldn't be downloaded: {$e->getMessage()}");

            return;
        }

        $downloadUrl = null;
        // The file manager's edits (#6116) go on the unpacked world.
        $changes = $archive !== null ? $this->files->changes($server) : [];
        $changeUrls = [];

        if ($archive !== null && $storage->isS3()) {
            try {
                // S3 (#5347): a link to this one archive, valid a little longer than the job.
                $linkSeconds = $server->prepareTimeoutSeconds($run->update_pack !== null) + 600;
                $downloadUrl = $this->s3->downloadUrl($storage, $archive->path, $linkSeconds);

                foreach ($changes as $change) {
                    if ($change->storage_path !== null) {
                        $changeUrls[$change->id] = $this->s3->downloadUrl($storage, $change->storage_path, $linkSeconds);
                    }
                }
            } catch (Throwable $e) {
                Log::info("Run {$run->id}: couldn't sign the world download link, trying again: {$e->getMessage()}");
                $this->retryPrepare($run);

                return;
            }
        }

        // No saved world yet and a Vanilla/Paper/Fabric server (#5351): install it. The jars
        // are looked up now, so Paper and the Fabric loader get their newest stable build.
        // After the first stop the whole folder is saved, so later starts never reinstall.
        $install = null;
        // An update's pack (#7095) goes under the saved world; else only a first start installs one.
        $packUrl = $run->update_pack['pack_url'] ?? ($archive === null ? $server->pack_url : null);
        $packVersion = $run->update_pack['modrinth_version_id'] ?? ($archive === null ? $server->modrinth_version_id : null);

        if ($server->software === Software::PackUrl && $packUrl !== null) {
            // A server-pack zip (#5352): its URL was checked when it was saved.
            $install = PackPlan::forUrl($packUrl, $run->update_pack !== null ? $run->update_pack['pack_sha256'] ?? null : $server->pack_sha256);
        } elseif ($server->software === Software::Modrinth && $packVersion !== null) {
            // A Modrinth pack (#5352): its .mrpack is read now, so the index is the current one.
            try {
                $install = $this->modrinth->plan($packVersion, (string) ($server->modrinth_title ?? $server->name));
            } catch (ModrinthException $e) {
                if ($e->permanent) {
                    $this->giveUp($run, "The Modrinth pack can't be installed: {$e->getMessage()}");

                    return;
                }

                Log::info("Run {$run->id}: couldn't read the Modrinth pack, trying again: {$e->getMessage()}");
                $this->log->append($run, 'prepare', "Couldn't read the Modrinth pack yet, trying again: {$e->getMessage()}");
                $this->retryPrepare($run);

                return;
            }
        } elseif (($archive === null || $run->update_to !== null) && in_array($server->software, Software::versioned(), true) && $server->minecraft_version !== null) {
            $software = $run->update_software ?? $server->software;
            $version = $run->update_to ?? $server->minecraft_version;

            try {
                $install = $this->versions->plan($software, $version);
            } catch (VersionSourceException $e) {
                Log::info("Run {$run->id}: couldn't look up the install, trying again: {$e->getMessage()}");
                $this->log->append($run, 'prepare', "Couldn't look up the {$software->label()} {$version} download yet, trying again: {$e->getMessage()}");
                $this->retryPrepare($run);

                return;
            }
        }

        // The log shipper (#5367): a fresh token on every attempt, only its hash kept.
        $shipper = RunLog::shipperFiles($server, $run, $this->log->issueToken($run));

        $began = now();

        try {
            $this->shell->putFiles($run->ipv4, WorldSync::prepareFiles($server, $archive, $storage, $downloadUrl, $install, upgrade: $run->update_to !== null, closed: $run->maintenance, changes: $changes, changeUrls: $changeUrls) + $shipper, $run->ssh_private_key, $run->ssh_host_key);
            $timeout = $server->prepareTimeoutSeconds($install instanceof PackPlan);
            $result = $this->shell->run($run->ipv4, WorldSync::PREPARE_COMMAND, $timeout, $run->ssh_private_key, $run->ssh_host_key);
        } catch (RemoteShellException $e) {
            Log::info("Run {$run->id}: VPS not ready for the world yet, trying again: {$e->getMessage()}");
            $this->retryPrepare($run);

            return;
        }

        if ($result->exitCode === WorldSync::EXIT_BUSY) {
            $this->retryPrepare($run);

            return;
        }

        $this->log->finishPrepare($run, $began, ServerFiles::withoutFileLines($result->output), $result->succeeded());

        if (! $result->succeeded()) {
            $output = mb_substr(trim($result->output), -500);
            $this->giveUp($run, "Setting up the server failed (exit {$result->exitCode}".($output !== '' ? ": {$output}" : '').').');

            return;
        }

        // They're dropped once this run has saved the world with them in (#6116).
        $this->files->markApplied($run, $changes);

        // An import's first start (#6092): the VPS checked the zip and worked out its hash.
        if ($archive !== null && ! $archive->isChecked() && preg_match('/^world_sha256=([0-9a-f]{64})$/m', $result->output, $m) === 1) {
            $this->archives->markChecked($archive, $m[1], ServerFiles::fromSaveOutput($result->output));
        }

        // The firewall is on now: the start only counts once the app got in again (#7212).
        try {
            $firewall = $this->shell->run($run->ipv4, Firewall::CONFIRM, 30, $run->ssh_private_key, $run->ssh_host_key);
        } catch (RemoteShellException $e) {
            Log::warning("Run {$run->id}: couldn't log in after the firewall went on; it goes off by itself: {$e->getMessage()}");
            $this->log->append($run, 'prepare', 'The app couldn\'t log in again yet with the firewall on. Trying again; the firewall goes off by itself if that doesn\'t work.');
            $this->retryPrepare($run);

            return;
        }

        if (str_contains($firewall->output, 'firewall=off')) {
            Log::warning("Run {$run->id}: this VPS runs without its firewall; the server's log says why.");
        } elseif (str_contains($firewall->output, 'firewall=unknown')) {
            // The timer is still there, or was never made: it goes off by itself at worst.
            Log::warning("Run {$run->id}: couldn't end the firewall's undo timer.");
        }

        $run->refresh();

        if ($run->status !== RunStatus::Starting) {
            return;
        }

        $run->prepared_at = now();
        $run->world_archive_id = $archive?->id;
        $run->install_build = $install instanceof InstallPlan ? $install->build : null;
        $run->save();

        // A fresh install's build is the server's now; an update's only once it's saved (#6115).
        if ($run->install_build !== null && $run->update_to === null) {
            Server::query()->whereKey($server->id)->update(['minecraft_build' => $run->install_build]);
        }
    }

    private function queuePrepare(ServerRun $run): void
    {
        $queued = ServerRun::query()
            ->whereKey($run->id)
            ->whereNull('prepare_queued_at')
            ->update(['prepare_queued_at' => now()]);

        if ($queued === 1) {
            PrepareServerRun::dispatch($run->id);
        }
    }

    public function retryPrepare(ServerRun $run): void
    {
        ServerRun::query()->whereKey($run->id)->update(['prepare_queued_at' => null]);
    }

    /**
     * prepare() can't go on: delete the VPS and fail the run. If the provider won't delete it
     * now, the run stays as it is and the boot timeout deals with it.
     */
    private function giveUp(ServerRun $run, string $error): void
    {
        try {
            $this->abandon($run, $error);
        } catch (CloudException $e) {
            Log::warning("Run {$run->id}: couldn't delete the VPS after a failed setup ({$error}): {$e->getMessage()}");
            $run->error = mb_substr($error, 0, 1000);
            $run->save();
        }
    }

    /**
     * After the clean stop: save.sh zips the server folder, uploads it, reads it back and
     * compares the SHA-256. The app then checks the size on storage itself before the archive
     * becomes the server's current one. Any failure → couldntSave(): the VPS (and the world on
     * it) is kept and the next try saves again, unless the run never came online.
     */
    private function saveWorld(ServerRun $run): bool
    {
        $server = $run->server;
        $host = (string) $run->ipv4;

        try {
            $storage = $this->storage->settings();
        } catch (StorageUnavailable $e) {
            $this->couldntSave($run, "Minecraft stopped, but the world couldn't be saved: {$e->getMessage()}");

            return false;
        }

        $path = $this->archives->newPath($server, 'save.zip');
        $upload = null;

        if ($storage->isS3()) {
            try {
                // S3 (#5347): the app starts the multipart upload with its own keys; the VPS
                // only gets links for the parts, the completion and the read-back.
                $upload = $this->s3->startUpload(
                    $storage,
                    $path,
                    $server->saveTimeoutSeconds() + 600,
                    (int) config('world_storage.s3_part_mb') * 1024 * 1024,
                    $this->s3MaxParts(),
                );
            } catch (Throwable $e) {
                $this->couldntSave($run, "Minecraft stopped, but world storage wouldn't start the upload: {$e->getMessage()}");

                return false;
            }
        }

        try {
            $this->shell->putFiles($host, WorldSync::saveFiles($server, $storage, $upload, $run->update_software), $run->ssh_private_key, $run->ssh_host_key);
            $result = $this->shell->run($host, WorldSync::saveCommand($server, $path), $server->saveTimeoutSeconds(), $run->ssh_private_key, $run->ssh_host_key);
        } catch (RemoteShellException $e) {
            $this->abortUpload($run, $storage, $upload);
            $this->couldntSave($run, "Minecraft stopped, but uploading the world failed: {$e->getMessage()}");

            return false;
        }

        if (! $result->succeeded()) {
            $this->abortUpload($run, $storage, $upload);
            $output = mb_substr(trim($result->output), -500);
            $this->couldntSave($run, "Minecraft stopped, but uploading the world failed (exit {$result->exitCode}".($output !== '' ? ": {$output}" : '').').');

            return false;
        }

        try {
            $saved = WorldSync::parseSaveOutput($result->output);
        } catch (InvalidArgumentException $e) {
            $this->abortUpload($run, $storage, $upload);
            $this->couldntSave($run, "Minecraft stopped, but the upload didn't finish: {$e->getMessage()}");

            return false;
        }

        if ($saved === null) {
            $this->abortUpload($run, $storage, $upload);

            // Minecraft ran in that folder, so an empty or missing one means the app looked in the
            // wrong place (#6730: a slug changed while it ran). The world may still be on the VPS.
            if ($run->cameUp()) {
                $this->couldntSave($run, "Minecraft was online, but its folder on the VPS (/opt/minecraft/{$server->slug}) is empty or missing, so no world was saved.");

                return false;
            }

            Log::info("Run {$run->id}: the server folder was empty, nothing to save.");

            return true;
        }

        try {
            $stored = $this->storage->disk($storage)->size($path);
        } catch (Throwable $e) {
            $this->abortUpload($run, $storage, $upload);
            $this->couldntSave($run, "The world was uploaded, but the app couldn't check it on world storage: {$e->getMessage()}");

            return false;
        }

        if ($stored !== $saved['size']) {
            $this->abortUpload($run, $storage, $upload);
            $this->couldntSave($run, "World storage has {$stored} bytes of the {$saved['size']} uploaded.");

            return false;
        }

        // The update is safe now (#6115): the server moves to the new version together with its
        // new world (record() saves both at once). The world from before it stays pinned, and
        // an older update's rollback point goes (a world from before a start over stays, #6571).
        if ($run->update_state === UpdateState::Started) {
            $server->refresh();
            $server->minecraft_version = $run->update_to;
            $server->minecraft_build = $run->install_build;
            $server->java_version = $run->update_java_version ?? $server->java_version;
            $server->dropUpdate();

            if ($run->update_software !== null) {
                $server->software = $run->update_software;
                $server->start_command = Installer::commandFor($server->start_command, $run->update_software);
            }

            if ($run->update_pack !== null) {
                $server->minecraft_version = $run->update_pack['minecraft_version'] ?? null;
                $server->pack_url = $run->update_pack['pack_url'] ?? null;
                $server->pack_sha256 = $run->update_pack['pack_sha256'] ?? null;
                $server->modrinth_version_id = $run->update_pack['modrinth_version_id'] ?? null;
                // They were for the old pack's files; a rollback brings them back.
                $server->run_sh = null;
                $server->user_jvm_args = null;
            }

            $server->worldArchives()->whereNotNull('pinned_at')->whereKeyNot($run->world_archive_id)
                ->where(fn ($query) => $query->whereNull('settings')->orWhere('settings->reason', 'update'))->get()
                ->each(fn (WorldArchive $older) => $older->unpin());
            $run->update_state = UpdateState::Saved;
        }

        $archive = $this->archives->record($server, $path, $saved['size'], $saved['sha256'], 'save', $run, files: $saved['files'], mods: ServerFiles::modsFromSaveOutput($result->output));
        $run->saved_world_archive_id = $archive->id;
        $run->save();
        $this->files->settle($run);
        $this->worldVersion->fromSave($server, $archive, $result->output);

        Log::info('World saved', ['server' => $server->slug, 'run' => $run->id, 'archive' => $archive->id, 'size' => $saved['size']]);

        return true;
    }

    /**
     * Enough part links for a world of world_storage.s3_max_world_gb (S3 allows 10,000).
     */
    private function s3MaxParts(): int
    {
        $partMb = (int) config('world_storage.s3_part_mb');

        return min(10000, (int) ceil((int) config('world_storage.s3_max_world_gb') * 1024 / $partMb));
    }

    /**
     * A save that didn't count: drop its unfinished parts (or the object, if it was finished).
     */
    private function abortUpload(ServerRun $run, StorageSettings $storage, ?S3Upload $upload): void
    {
        if ($upload === null) {
            return;
        }

        $problem = $this->s3->abort($storage, $upload);

        if ($problem !== null) {
            Log::warning("Run {$run->id}: couldn't clean up the S3 upload of {$upload->path}: {$problem}");
        }
    }

    private function fail(ServerRun $run, string $error): void
    {
        $run->error = mb_substr($error, 0, 1000);
        $this->end($run, RunStatus::Failed);
    }

    /**
     * The run is over and its VPS is gone (deleted, never made, or vanished): its key goes too.
     * A run that ends in stop_failed never comes here, so Retry stop can still log in.
     */
    private function end(ServerRun $run, RunStatus $status): void
    {
        $failedUpdate = $this->closeUpdate($run);

        $run->status = $status;
        $run->active_server_id = null;
        $run->ended_at = now();
        $run->save();

        if ($failedUpdate !== null) {
            $this->alerter->send("{$run->server->name} wasn't updated", $failedUpdate, $run->server->name);
        }

        $this->releaseKey($run, $run->provider_ssh_key_id);

        try {
            $this->dns->release($run);
        } catch (Throwable $e) {
            Log::warning("Run {$run->id}: DNS record not released, the sweep will: {$e->getMessage()}");
        }
    }

    /**
     * A run with an update ends without having saved it (#6115). The server never left its old
     * version and its current archive is still the one from before, so there's nothing to put
     * back: the update is dropped, or stays queued when the run never got as far as trying it
     * (no room for a VPS). Returns the alert to send, null when there's none.
     */
    private function closeUpdate(ServerRun $run): ?string
    {
        if ($run->update_to === null || $run->update_state === UpdateState::Saved) {
            return null;
        }

        if ($run->update_state === UpdateState::Waiting && ! $run->maintenance) {
            $run->update_to = null;
            $run->update_software = null;
            $run->update_pack = null;
            $run->update_state = null;

            return null;
        }

        $run->error ??= $run->update_state === UpdateState::Started
            ? "The world wasn't saved after the update to {$run->updateLabel()}."
            : "Stopped before the update to {$run->updateLabel()} finished.";
        $run->update_state = UpdateState::Failed;

        $server = $run->server->refresh();
        $server->dropUpdate();
        $before = $server->currentWorldArchive;

        if ($before?->isBeforePackUpdate() === true) {
            $server->edited_files ??= array_values($before->settings['edited_files'] ?? []);
        }

        $server->save();

        // It's still the current world, so there's nothing to roll back to.
        if ($server->currentWorldArchive?->pinned_at !== null) {
            $server->currentWorldArchive->unpin();
        }

        $still = $run->update_pack['from'] ?? "{$server->software->label()} {$server->minecraft_version}";

        // Whoever stopped it by hand knows.
        return in_array($run->stop_reason, ['admin', 'starter'], true)
            ? null
            : "The update to {$run->updateLabel()} didn't work: {$run->error} The server is still on {$still} with the world from before the update, and nothing from the update was saved. Start it as usual, or try the update again on its page.";
    }

    /**
     * The server's name follows the VPS (#5338). Never in the way of a start: errors are kept
     * on the run and alerted by Dns itself, anything unexpected is only logged.
     */
    private function pointDns(ServerRun $run): void
    {
        // Nobody joins an "Update now" run (#6115), so its name stays where it is.
        if ($run->maintenance) {
            return;
        }

        try {
            $this->dns->point($run);
        } catch (Throwable $e) {
            Log::warning("Run {$run->id}: DNS not updated: {$e->getMessage()}");
        }
    }

    /**
     * Delete the run's key at the provider and wipe the private half. When the provider can't
     * be reached the key is still wiped here: the public half left at the provider is matched
     * by no active run, so the next sweep deletes it.
     */
    private function releaseKey(ServerRun $run, ?int $providerKeyId): void
    {
        if ($providerKeyId !== null) {
            try {
                $this->cloud->deleteSshKey($providerKeyId);
            } catch (CloudException $e) {
                Log::warning("Couldn't delete SSH key {$providerKeyId} of run {$run->id}; the sweep will: {$e->getMessage()}");
            }
        }

        if ($run->ssh_private_key !== null || $run->provider_ssh_key_id !== null) {
            $run->ssh_private_key = null;
            $run->provider_ssh_key_id = null;
            $run->save();
        }
    }
}
