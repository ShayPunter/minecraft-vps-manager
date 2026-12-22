<?php

namespace App\Servers;

use App\Enums\UpdateState;
use App\Minecraft\Installer;
use App\Minecraft\Modrinth\ModrinthException;
use App\Minecraft\Modrinth\ModrinthSource;
use App\Minecraft\Software;
use App\Minecraft\VersionSource;
use App\Minecraft\VersionSourceException;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Models\WorldArchive;
use Illuminate\Support\Facades\Log;

/**
 * Safe version updates (#6115) for Vanilla, Paper and Fabric servers with a saved world.
 *
 *   queue()    checks the version and notes it on the server. The next start carries it out
 *              (ServerLauncher): it keeps the current archive as the rollback point, puts the
 *              new jar on top of the world and waits for "Done". The stop after that saves the
 *              upgraded folder, and only then does the server move to the new version.
 *   now()      the same on a maintenance boot: nobody can join, and it stops by itself.
 *   cancel()   drops a queued update.
 *   rollback() points the server back at the archive from before the last update.
 *
 * Anything that goes wrong before the save leaves the server on its old version and world.
 */
class VersionUpdates
{
    public function __construct(
        private readonly VersionSource $versions,
        private readonly ModrinthSource $modrinth,
        private readonly ServerLauncher $launcher,
    ) {}

    /**
     * @throws UpdateRefused
     */
    public function queue(Server $server, string $version): void
    {
        $this->assertUpdatable($server);
        $this->assertNoUpdateRunning($server);

        $software = $server->software;
        $current = (string) $server->minecraft_version;

        try {
            if (! in_array($version, $this->versions->versions($software), true)) {
                throw new UpdateRefused("{$software->label()} has no release {$version}. Pick a version from the list.");
            }

            if (version_compare($version, $current, '<')) {
                throw new UpdateRefused("{$server->name} is on {$current}. Minecraft can't open a world in an older version once a newer one has loaded it.");
            }

            if ($version === $current && $software !== Software::Paper) {
                throw new UpdateRefused("{$server->name} is already on {$current}.");
            }

            $required = $this->versions->javaFor($software, $version);
            // Looked up again when the update runs; now only to say so straight away when
            // there's nothing to install (Paper has no stable build yet).
            $plan = $this->versions->plan($software, $version);
        } catch (VersionSourceException $e) {
            throw new UpdateRefused($e->getMessage());
        }

        if ($version === $current && $plan->build !== null && $server->minecraft_build !== null && $plan->build <= $server->minecraft_build) {
            throw new UpdateRefused("{$server->name} already has the newest stable build of {$current} ({$server->minecraft_build}).");
        }

        $java = Installer::javaFor($required);

        if ($java === null) {
            throw new UpdateRefused("Minecraft {$version} needs Java {$required}, which this app can't install yet.");
        }

        $server->updating_to = $version;
        $server->update_java_version = $java;
        $server->save();

        Log::info('Version update queued', ['server' => $server->slug, 'from' => $current, 'to' => $version]);
    }

    /**
     * Update now, on a boot nobody can join.
     *
     * @throws UpdateRefused
     * @throws StartRefused when no server can start now; then nothing stays queued
     */
    public function now(Server $server, string $version, User $by, ?string $ip): ServerRun
    {
        if ($server->activeRun()->exists()) {
            throw new UpdateRefused("Stop {$server->name} first, or update it on the next start.");
        }

        $this->queue($server, $version);

        try {
            return $this->launcher->start($server, $by, $ip, maintenance: true);
        } catch (StartRefused $e) {
            $this->clear($server);

            throw $e;
        }
    }

    /**
     * @throws UpdateRefused
     */
    public function cancel(Server $server): void
    {
        $this->assertNoUpdateRunning($server);
        $this->clear($server);
    }

    /**
     * Back to the world and version from before the last update. Play since then is lost.
     *
     * @throws UpdateRefused
     */
    public function rollback(Server $server): WorldArchive
    {
        if ($server->activeRun()->exists()) {
            throw new UpdateRefused("Stop {$server->name} first: its stop would save over the rollback.");
        }

        $archive = $this->rollbackPoint($server);

        if ($archive === null) {
            throw new UpdateRefused("{$server->name} has no saved world from before an update to go back to.");
        }

        $server->current_world_archive_id = $archive->id;
        $server->minecraft_version = $archive->minecraft_version;
        $server->minecraft_build = $archive->minecraft_build;
        $server->java_version = $archive->java_version ?? $server->java_version;
        $server->updating_to = null;
        $server->update_java_version = null;
        $server->save();

        // It's the current world again, which is always kept.
        $archive->unpin();

        Log::info('Rolled back a version update', ['server' => $server->slug, 'to' => $archive->minecraft_version, 'archive' => $archive->id]);

        return $archive;
    }

    /**
     * The archive "Roll back" goes to: the pinned one, unless it's the current world (an
     * update is running) or the server runs other software by now.
     */
    public function rollbackPoint(Server $server): ?WorldArchive
    {
        return $server->worldArchives()
            ->whereNotNull('pinned_at')
            ->whereNotNull('minecraft_version')
            ->where('software', $server->software->value)
            ->when($server->current_world_archive_id !== null, fn ($query) => $query->whereKeyNot($server->current_world_archive_id))
            ->orderByDesc('pinned_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * What the server page shows, null for a server this can't update (a custom one or a pack).
     *
     * @return array{current: string, current_build: int|null, has_world: bool, versions: list<string>, latest: string|null, newest_build: int|null, build_available: bool, error: string|null, queued: string|null, running: array{to: string, state: string, maintenance: bool}|null, last: array{to: string, state: string, error: string|null, at: string|null}|null, rollback: array{version: string, update_to: string|null, saved_at: string|null}|null}|null
     */
    public function props(Server $server): ?array
    {
        if (! in_array($server->software, Software::versioned(), true) || $server->minecraft_version === null) {
            return null;
        }

        $current = $server->minecraft_version;
        $newer = [];
        $build = null;
        $error = null;

        try {
            $newer = array_values(array_filter(
                $this->versions->versions($server->software),
                fn (string $version): bool => version_compare($version, $current, '>'),
            ));
            $build = $this->versions->latestBuild($server->software, $current);
        } catch (VersionSourceException $e) {
            $error = $e->getMessage();
        }

        $run = $server->activeRun()->first();
        $last = $server->runs()->whereNotNull('update_to')->whereNull('active_server_id')->orderByDesc('id')->first();
        $rollback = $this->rollbackPoint($server);

        return [
            'current' => $current,
            'current_build' => $server->minecraft_build,
            'has_world' => $server->current_world_archive_id !== null,
            'versions' => $newer,
            'latest' => $newer[0] ?? null,
            'newest_build' => $build,
            'build_available' => $build !== null && ($server->minecraft_build === null || $build > $server->minecraft_build),
            'error' => $error,
            'queued' => $server->updating_to,
            'running' => $run?->update_to !== null && $run->update_state !== null
                ? ['to' => $run->update_to, 'state' => $run->update_state->value, 'maintenance' => $run->maintenance]
                : null,
            'last' => $last?->update_to !== null && $last->update_state !== null
                ? ['to' => $last->update_to, 'state' => $last->update_state->value, 'error' => $last->error, 'at' => $last->ended_at?->toIso8601String()]
                : null,
            'rollback' => $rollback?->minecraft_version !== null
                ? ['version' => $rollback->minecraft_version, 'update_to' => $rollback->pinned_for, 'saved_at' => $rollback->created_at?->toIso8601String()]
                : null,
        ];
    }

    /**
     * Which of a Fabric server's mods have a build for this version, by the SHA-512 of each
     * file as the last stop saved it. Only a warning: the update leaves the mods as they are.
     *
     * @return array{checked: bool, mods: list<array{name: string, status: 'ok'|'replace'|'none'|'unknown'}>}
     *                                                                                                        checked is false when no stop has listed the mods yet
     *
     * @throws UpdateRefused
     */
    public function mods(Server $server, string $version): array
    {
        $this->assertUpdatable($server);

        $mods = $server->currentWorldArchive?->mods;

        if ($server->software !== Software::Fabric || $mods === null) {
            return ['checked' => false, 'mods' => []];
        }

        if ($mods === []) {
            return ['checked' => true, 'mods' => []];
        }

        try {
            $found = $this->modrinth->fabricMods(array_column($mods, 'sha512'), $version);
        } catch (ModrinthException $e) {
            throw new UpdateRefused($e->getMessage());
        }

        return ['checked' => true, 'mods' => array_map(fn (array $mod): array => [
            'name' => $mod['name'],
            'status' => $found[$mod['sha512']] ?? 'unknown',
        ], $mods)];
    }

    /**
     * @throws UpdateRefused
     */
    private function assertUpdatable(Server $server): void
    {
        if (! in_array($server->software, Software::versioned(), true) || $server->minecraft_version === null) {
            throw new UpdateRefused('Only Vanilla, Paper and Fabric servers can be updated here.');
        }

        if ($server->current_world_archive_id === null) {
            throw new UpdateRefused("{$server->name} has no saved world yet: just pick the version in the form.");
        }
    }

    /**
     * @throws UpdateRefused
     */
    private function assertNoUpdateRunning(Server $server): void
    {
        $run = $server->activeRun()->first();

        if ($run?->update_to !== null && $run->update_state !== UpdateState::Failed) {
            throw new UpdateRefused("{$server->name} is updating to {$run->update_to} right now.");
        }
    }

    private function clear(Server $server): void
    {
        $server->updating_to = null;
        $server->update_java_version = null;
        $server->save();
    }
}
