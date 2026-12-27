<?php

namespace App\Servers;

use App\Cloud\CloudException;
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
use App\WorldStorage\Archives;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Safe version updates (#6115) for Vanilla, Paper and Fabric servers with a saved world.
 *
 *   queue()    checks the version and notes it on the server. The next start carries it out
 *              (ServerLauncher): it keeps the current archive as the rollback point, puts the
 *              new jar on top of the world and waits for "Done". The stop after that saves the
 *              upgraded folder, and only then does the server move to the new version.
 *              Changing the software in the form (#6553) queues one too: Vanilla → Paper,
 *              on the same version or a newer one.
 *   now()      the same on a maintenance boot: nobody can join, and it stops by itself.
 *   cancel()   drops a queued update.
 *   rollback() points the server back at the archive from before the last update.
 *   useWorld() does the same for any archive the server still has (#6731).
 *
 *   startOver() sets the saved world aside with its software (#6571): the next start finds none
 *              and installs into an empty folder.
 *
 * Modpacks have their own queue() and now() in PackUpdates (#7095); the rest is shared.
 *
 * Anything that goes wrong before the save leaves the server on its old version and world.
 */
class VersionUpdates
{
    public function __construct(
        private readonly VersionSource $versions,
        private readonly ModrinthSource $modrinth,
        private readonly ServerLauncher $launcher,
        private readonly FileManager $files,
        private readonly ServerCatalog $catalog,
    ) {}

    /**
     * @param  Software|null  $to  other software than it runs now (#6553)
     *
     * @throws UpdateRefused
     */
    public function queue(Server $server, string $version, ?Software $to = null): void
    {
        $server->update_java_version = $this->check($server, $version, $to);
        $server->updating_to = $version;
        $server->updating_software = $to === $server->software ? null : $to;
        $server->save();

        Log::info('Version update queued', ['server' => $server->slug, 'from' => $server->minecraft_version, 'to' => $server->updatingLabel()]);
    }

    /**
     * Whether queue() would take it. Returns the Java it needs.
     *
     * @throws UpdateRefused
     */
    public function check(Server $server, string $version, ?Software $to = null): int
    {
        $this->assertUpdatable($server);
        $this->assertNoUpdateRunning($server);

        $software = $to ?? $server->software;
        $switches = $software !== $server->software;
        $current = $this->worldVersion($server);

        try {
            if (! in_array($version, $this->versions->versions($software), true)) {
                throw new UpdateRefused("{$software->label()} has no release {$version}. Pick a version from the list.");
            }

            if (version_compare($version, $current, '<')) {
                throw new UpdateRefused("{$server->name} is on {$current}. Minecraft can't open a world in an older version once a newer one has loaded it.");
            }

            if ($version === $current && $software !== Software::Paper && ! $switches) {
                throw new UpdateRefused("{$server->name} is already on {$current}.");
            }

            $required = $this->versions->javaFor($software, $version);
            // Looked up again when the update runs; now only to say so straight away when
            // there's nothing to install (Paper has no stable build yet).
            $plan = $this->versions->plan($software, $version);
        } catch (VersionSourceException $e) {
            throw new UpdateRefused($e->getMessage());
        }

        if (! $switches && $version === $current && $plan->build !== null && $server->minecraft_build !== null && $plan->build <= $server->minecraft_build) {
            throw new UpdateRefused("{$server->name} already has the newest stable build of {$current} ({$server->minecraft_build}).");
        }

        $java = Installer::javaFor($required);

        if ($java === null) {
            throw new UpdateRefused("Minecraft {$version} needs Java {$required}, which this app can't install yet.");
        }

        return $java;
    }

    /**
     * The version its world is on: the newer of what the server says and what the world's own
     * level.dat says (#6553), so a wrong record never lets a world go back.
     */
    private function worldVersion(Server $server): string
    {
        $says = (string) $server->minecraft_version;
        $world = $server->currentWorldArchive?->world_version;

        return $world !== null && version_compare($world, $says, '>') ? $world : $says;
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
     * Clear the server's files (#6571): $attributes is what the form saved, which the next start
     * installs from nothing. The world from before stays in storage until the server is deleted,
     * whatever is saved after it.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws UpdateRefused
     */
    public function startOver(Server $server, array $attributes): void
    {
        try {
            // The lock every start takes, so none can begin with the old world meanwhile.
            Cache::lock('mvm:start', 15)->block(5, fn () => DB::transaction(function () use ($server, $attributes): void {
                $archive = $server->currentWorldArchive;

                if ($server->activeRun()->exists()) {
                    throw new UpdateRefused("Stop {$server->name} first: its stop would save the old world again.");
                }

                // What the world's own stop noted (#6877): the form may already have been saved for
                // the next world. Without a note, the server as it is.
                if ($archive !== null && ($archive->settings['reason'] ?? null) !== 'save') {
                    $archive->noteSoftware($server, 'save');
                }

                $server->fill([...$attributes, 'run_sh' => null, 'user_jvm_args' => null]);
                $server->minecraft_build = null;
                $server->current_world_archive_id = null;
                $server->dropUpdate();
                $server->edited_files = null;
                $server->save();

                if ($archive !== null) {
                    $archive->pinned_at = now();
                    $archive->pinned_for = mb_substr($server->softwareLabel(), 0, 40);
                    $archive->settings = array_diff_key((array) $archive->settings, ['reason' => true]);
                    $archive->save();
                }
            }));
        } catch (LockTimeoutException) {
            throw new UpdateRefused('Another server is being started right now. Try again in a moment.');
        }

        $server->unsetRelation('currentWorldArchive');
        // They were for the files that are gone now.
        $this->files->forget($server);

        Log::info('Server starts over', ['server' => $server->slug, 'with' => $server->softwareLabel()]);
    }

    /**
     * Back to the world and version from before the last update or start over. The world it leaves
     * is kept (#6731).
     *
     * @throws UpdateRefused
     */
    public function rollback(Server $server): WorldArchive
    {
        $archive = $this->rollbackPoint($server);

        if ($archive === null && ! $server->activeRun()->exists()) {
            throw new UpdateRefused("{$server->name} has no saved world from before an update to go back to.");
        }

        // Edits waiting for the new files don't fit the old ones.
        $dropEdits = $archive !== null && ($archive->isBeforeStartOver() || $archive->isBeforePackUpdate());
        $this->switchTo($server, $archive, $dropEdits);

        return $archive ?? throw new UpdateRefused("Stop {$server->name} first.");
    }

    /**
     * "Use this world" on a kept archive (#6731): the next start downloads it, with the software it
     * was saved with. The one it takes over from is kept, so this can be undone the same way.
     *
     * @throws UpdateRefused
     */
    public function useWorld(Server $server, WorldArchive $archive): void
    {
        if ($archive->id === $server->current_world_archive_id) {
            throw new UpdateRefused("{$archive->fileName()} is already the current world.");
        }

        // Saved before #6731, so only its level.dat can tell: never open it in an older version.
        $version = $server->minecraft_version;

        if ($archive->settings === null && $archive->minecraft_version === null && $archive->world_version !== null && $version !== null
            && version_compare($archive->world_version, $version, '>')) {
            throw new UpdateRefused("That world was last played on Minecraft {$archive->world_version}, and {$server->name} is on {$version}: it can't be opened in an older version. Download it, or make a new server for it.");
        }

        $this->switchTo($server, $archive, true);
    }

    /**
     * @throws UpdateRefused
     */
    private function switchTo(Server $server, ?WorldArchive $archive, bool $dropEdits): void
    {
        try {
            // The lock every start takes, so none can begin with the other world meanwhile.
            Cache::lock('mvm:start', 15)->block(5, fn () => DB::transaction(function () use ($server, $archive): void {
                if ($archive === null || $server->activeRun()->exists()) {
                    throw new UpdateRefused("Stop {$server->name} first: its stop would save over the world you go back to.");
                }

                // Deleted meanwhile, or about to be (#6842)?
                if (Archives::isBeingDeleted($archive->id) || ! WorldArchive::query()->whereKey($archive->id)->exists()) {
                    throw new UpdateRefused('That world has just been deleted.');
                }

                $archive->refresh();
                $server->refresh();
                $settings = $archive->settings;

                if ($server->current_world_archive_id !== $archive->id) {
                    $server->currentWorldArchive?->keepReplaced($server);
                }

                if ($settings !== null) {
                    $this->putBack($server, $settings);
                } elseif ($archive->minecraft_version !== null) {
                    $software = Software::tryFrom((string) $archive->software) ?? $server->software;

                    if ($software !== $server->software) {
                        $server->software = $software;
                        $server->start_command = Installer::commandFor($server->start_command, $software);
                    }

                    $server->minecraft_version = $archive->minecraft_version;
                    $server->minecraft_build = $archive->minecraft_build;
                    $server->java_version = $archive->java_version ?? $server->java_version;
                }

                $server->current_world_archive_id = $archive->id;
                $server->dropUpdate();
                $server->save();

                // It's the current world again, which is always kept.
                $archive->unpin();
            }));
        } catch (LockTimeoutException) {
            throw new UpdateRefused('Another server is being started right now. Try again in a moment.');
        }

        $server->unsetRelation('currentWorldArchive');

        if ($dropEdits) {
            $this->files->forget($server);
        }

        Log::info('Went back to a saved world', ['server' => $server->slug, 'to' => $server->softwareLabel(), 'archive' => $archive?->id]);
    }

    /**
     * The software settings from before a start over, with Java's memory for the type it has now.
     *
     * @param  array<string, mixed>  $settings
     */
    public function putBack(Server $server, array $settings): void
    {
        $server->forceFill(array_intersect_key($settings, array_flip(WorldArchive::SOFTWARE_SETTINGS)));

        // Before a modpack update (#7095): they're in the folder again.
        if (is_array($settings['edited_files'] ?? null)) {
            $server->edited_files = array_values($settings['edited_files']);
        }

        try {
            $memory = $this->catalog->findType($server->server_type)?->memoryGb;
        } catch (CloudException) {
            $memory = null;
        }

        if ($memory !== null && in_array($server->software, Software::versioned(), true)) {
            $server->start_command = Installer::startCommand($server->software, $memory);
        } elseif ($memory !== null && $server->software->isPack()) {
            $server->heap_mb = Installer::heapMb($memory);
        }
    }

    /**
     * The archive "Roll back" goes to: the pinned one, unless it's the current world (an
     * update is running). A custom server only goes back to before a start over, a pack also to
     * before a modpack update (#7095).
     */
    public function rollbackPoint(Server $server): ?WorldArchive
    {
        $updates = in_array($server->software, Software::versioned(), true);

        return $server->worldArchives()
            ->whereNotNull('pinned_at')
            // Replaced ones (#6731) have their own "Use this world".
            ->where(fn ($query) => $query->whereNull('settings->reason')->orWhere('settings->reason', 'update'))
            ->where(fn ($query) => $query
                ->whereNotNull('settings')
                ->when($updates, fn ($query) => $query->orWhere(fn ($query) => $query
                    ->whereNotNull('minecraft_version')
                    ->whereIn('software', Software::versioned()))))
            ->when($server->current_world_archive_id !== null, fn ($query) => $query->whereKeyNot($server->current_world_archive_id))
            ->orderByDesc('pinned_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * What the server page shows, null for a server this can't update (a custom one or a pack).
     *
     * @return array{current: string, current_build: int|null, has_world: bool, versions: list<string>, latest: string|null, newest_build: int|null, build_available: bool, error: string|null, queued: string|null, running: array{to: string, state: string, maintenance: bool}|null, last: array{to: string, state: string, error: string|null, at: string|null}|null, rollback: array{version: string, update_to: string|null, saved_at: string|null, start_over: bool, drops_edits: bool}|null}|null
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
            ...$this->progress($server),
            'rollback' => $this->rollbackProps($server, $rollback),
        ];
    }

    /**
     * How its updates go, for the page: the one that waits, the one that runs, the last one.
     *
     * @return array{queued: string|null, running: array{to: string, state: string, maintenance: bool}|null, last: array{to: string, state: string, error: string|null, at: string|null}|null}
     */
    public function progress(Server $server): array
    {
        $run = $server->activeRun()->first();
        $last = $server->runs()->whereNotNull('update_to')->whereNull('active_server_id')->orderByDesc('id')->first();

        return [
            'queued' => $server->updatingLabel(),
            'running' => $run?->update_to !== null && $run->update_state !== null
                ? ['to' => (string) $run->updateLabel(), 'state' => $run->update_state->value, 'maintenance' => $run->maintenance]
                : null,
            'last' => $last?->update_to !== null && $last->update_state !== null
                ? ['to' => (string) $last->updateLabel(), 'state' => $last->update_state->value, 'error' => $last->error, 'at' => $last->ended_at?->toIso8601String()]
                : null,
        ];
    }

    /**
     * What the page says about the world it can go back to; also for servers without updates.
     *
     * @return array{version: string, update_to: string|null, saved_at: string|null, start_over: bool, drops_edits: bool}|null
     */
    public function rollbackProps(Server $server, ?WorldArchive $archive): ?array
    {
        return $archive === null ? null : [
            'version' => $this->rollbackLabel($server, $archive),
            'update_to' => $archive->pinned_for,
            'saved_at' => $archive->created_at?->toIso8601String(),
            'start_over' => $archive->isBeforeStartOver(),
            'drops_edits' => $archive->isBeforeStartOver() || $archive->isBeforePackUpdate(),
        ];
    }

    /** "26.2", or "Vanilla 26.2" when it brings back other software than the server runs now. */
    public function rollbackLabel(Server $server, WorldArchive $archive): string
    {
        if ($archive->settings !== null) {
            return (string) ($archive->settings['label'] ?? 'the old software');
        }

        $software = Software::tryFrom((string) $archive->software);

        return $software !== null && $software !== $server->software
            ? "{$software->label()} {$archive->minecraft_version}"
            : (string) $archive->minecraft_version;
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
        $server->dropUpdate();
        $server->save();
    }
}
