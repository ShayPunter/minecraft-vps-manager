<?php

namespace App\Servers;

use App\Enums\UpdateState;
use App\Minecraft\Installer;
use App\Minecraft\Modrinth\ModrinthException;
use App\Minecraft\Modrinth\ModrinthSource;
use App\Minecraft\Modrinth\ModrinthVersion;
use App\Minecraft\Packs\PackPlan;
use App\Minecraft\Software;
use App\Minecraft\VersionSource;
use App\Minecraft\VersionSourceException;
use App\Models\Server;
use App\Models\ServerFileChange;
use App\Models\ServerRun;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Safe modpack updates (#7095), for a pack server with a saved world. The same steps as
 * VersionUpdates (queued, pinned, "Done", saved, rolled back), which also cancels and rolls
 * these back. What differs is what the start does: the new pack is installed in an empty
 * folder, and only the world and CARRIED come over from the saved one (WorldSync), so no old
 * mod or loader is left behind.
 */
class PackUpdates
{
    /** Top-level files that belong to the server's players and settings, not to the pack. */
    public const CARRIED = ['server.properties', 'whitelist.json', 'ops.json', 'banned-players.json', 'banned-ips.json', 'usercache.json', 'eula.txt'];

    /** More than this many changed files aren't listed. */
    private const MAX_EDITED = 200;

    public function __construct(
        private readonly ModrinthSource $modrinth,
        private readonly VersionSource $versions,
        private readonly VersionUpdates $updates,
        private readonly ServerLauncher $launcher,
    ) {}

    /**
     * @param  array{pack_url?: string|null, pack_sha256?: string|null, java_version?: int|null, modrinth_version_id?: string|null}  $wanted
     *
     * @throws UpdateRefused
     */
    public function queue(Server $server, array $wanted): void
    {
        $this->assertUpdatable($server);

        $pack = $server->software === Software::PackUrl
            ? $this->fromUrl($server, (string) ($wanted['pack_url'] ?? ''), (int) ($wanted['java_version'] ?? $server->java_version), PackPlan::cleanSha256($wanted['pack_sha256'] ?? null))
            : $this->fromModrinth($server, (string) ($wanted['modrinth_version_id'] ?? ''));

        $server->updating_pack = $pack;
        $server->updating_to = $pack['label'];
        $server->updating_software = null;
        $server->update_java_version = $pack['java_version'];
        $server->save();

        Log::info('Modpack update queued', ['server' => $server->slug, 'from' => $pack['from'], 'to' => $pack['label']]);
    }

    /**
     * On a boot nobody can join.
     *
     * @param  array{pack_url?: string|null, pack_sha256?: string|null, java_version?: int|null, modrinth_version_id?: string|null}  $wanted
     *
     * @throws UpdateRefused
     * @throws StartRefused when no server can start now; then nothing stays queued
     */
    public function now(Server $server, array $wanted, User $by, ?string $ip): ServerRun
    {
        if ($server->activeRun()->exists()) {
            throw new UpdateRefused("Stop {$server->name} first, or update it on the next start.");
        }

        $this->queue($server, $wanted);

        try {
            return $this->launcher->start($server, $by, $ip, maintenance: true);
        } catch (StartRefused $e) {
            $server->dropUpdate();
            $server->save();

            throw $e;
        }
    }

    /**
     * @return array{label: string, from: string, java_version: int, pack_url: string, pack_sha256: string|null}
     *
     * @throws UpdateRefused
     */
    private function fromUrl(Server $server, string $url, int $java, ?string $sha256): array
    {
        if (! PackPlan::validUrl($url)) {
            throw new UpdateRefused('Use the https link to the server pack\'s zip, without spaces or quotes.');
        }

        if ($sha256 !== null && preg_match(PackPlan::SHA256_PATTERN, $sha256) !== 1) {
            throw new UpdateRefused('A SHA-256 is 64 characters: digits and the letters a to f.');
        }

        if (! in_array($java, config('minecraft.java_versions'), true)) {
            throw new UpdateRefused('Pick a Java version from the list.');
        }

        // The same link is fine: some packs always publish their newest version there.
        return ['label' => self::urlLabel($url), 'from' => $this->currentLabel($server, []), 'java_version' => $java, 'pack_url' => $url, 'pack_sha256' => $sha256];
    }

    /**
     * @return array{label: string, from: string, java_version: int, modrinth_version_id: string, minecraft_version: string}
     *
     * @throws UpdateRefused
     */
    private function fromModrinth(Server $server, string $versionId): array
    {
        try {
            $all = $this->modrinth->versions((string) $server->modrinth_project_id);
        } catch (ModrinthException $e) {
            throw new UpdateRefused($e->getMessage());
        }

        $version = array_values(array_filter($this->newer($server, $all), fn (ModrinthVersion $v): bool => $v->id === $versionId))[0] ?? null;

        if ($version === null) {
            throw new UpdateRefused('Pick a newer version of the modpack from the list.');
        }

        try {
            $required = $this->versions->javaFor(Software::Vanilla, $version->minecraftVersion);
        } catch (VersionSourceException $e) {
            throw new UpdateRefused("Couldn't look up the Java for Minecraft {$version->minecraftVersion}: {$e->getMessage()}");
        }

        $java = Installer::javaFor($required);

        if ($java === null) {
            throw new UpdateRefused("Minecraft {$version->minecraftVersion} needs Java {$required}, which this app can't install yet.");
        }

        return [
            'label' => mb_substr($version->versionNumber, 0, 40),
            'from' => $this->currentLabel($server, $all),
            'java_version' => $java,
            'modrinth_version_id' => $version->id,
            'minecraft_version' => $version->minecraftVersion,
        ];
    }

    /**
     * The versions listed above the one the world runs (Modrinth lists the newest first), never
     * for an older Minecraft. When the pack no longer lists that one, only Minecraft decides.
     *
     * @param  list<ModrinthVersion>  $all
     * @return list<ModrinthVersion>
     */
    private function newer(Server $server, array $all): array
    {
        $current = self::installed($server)['modrinth_version_id'];
        $position = array_search($current, array_map(fn (ModrinthVersion $v): string => $v->id, $all), true);
        $minecraft = $position !== false ? $all[$position]->minecraftVersion : $server->minecraft_version;

        return array_values(array_filter(
            $position !== false ? array_slice($all, 0, $position) : $all,
            fn (ModrinthVersion $v): bool => $v->id !== $current && ($minecraft === null || version_compare($v->minecraftVersion, $minecraft, '>=')),
        ));
    }

    /**
     * The pack in the saved folder: what its stop noted (#6731). Until #7095 the form could name
     * another one, which was never installed.
     *
     * @return array{pack_url: string|null, modrinth_version_id: string|null}
     */
    public static function installed(Server $server): array
    {
        $note = $server->currentWorldArchive?->settings;
        $noted = $note !== null && ($note['software'] ?? null) === $server->software->value;

        return [
            'pack_url' => ($noted ? $note['pack_url'] ?? null : null) ?? $server->pack_url,
            'modrinth_version_id' => ($noted ? $note['modrinth_version_id'] ?? null : null) ?? $server->modrinth_version_id,
        ];
    }

    /**
     * "ServerFiles-8.6.zip", or "Cobble Pack 1.0.0".
     *
     * @param  list<ModrinthVersion>  $versions
     */
    private function currentLabel(Server $server, array $versions): string
    {
        $installed = self::installed($server);

        if ($server->software === Software::PackUrl) {
            return $installed['pack_url'] !== null ? self::urlLabel($installed['pack_url']) : 'the old pack';
        }

        $title = (string) ($server->modrinth_title ?? 'the modpack');

        foreach ($versions as $version) {
            if ($version->id === $installed['modrinth_version_id']) {
                return "{$title} {$version->versionNumber}";
            }
        }

        return $title;
    }

    /** What people call a server pack's link: its file name, else its host. */
    public static function urlLabel(string $url): string
    {
        $name = basename(rawurldecode((string) parse_url($url, PHP_URL_PATH)));
        $name = trim((string) preg_replace('/[^\pL\pN ._+()-]+/u', ' ', $name));

        return mb_substr($name !== '' ? $name : (string) parse_url($url, PHP_URL_HOST), 0, 40);
    }

    /**
     * Files an admin changed that a new pack replaces: the file manager's (saved and waiting)
     * and the form's start files.
     *
     * @return list<string>
     */
    public static function lostEdits(Server $server): array
    {
        $properties = ServerFiles::parseProperties($server->currentWorldArchive->files['server.properties'] ?? '');
        $level = trim($properties['level-name'] ?? '', '/');
        $level = $level === '' ? 'world' : $level;

        $paths = [
            ...($server->edited_files ?? []),
            ...ServerFileChange::query()->where('server_id', $server->id)->orderBy('id')->pluck('path')->all(),
            ...($server->run_sh !== null ? ['run.sh'] : []),
            ...($server->user_jvm_args !== null ? ['user_jvm_args.txt'] : []),
        ];

        $lost = array_filter($paths, fn (string $path): bool => ! in_array($path, self::CARRIED, true)
            && ! in_array($path, [$level, "{$level}_nether", "{$level}_the_end"], true)
            && ! str_starts_with($path, "{$level}/") && ! str_starts_with($path, "{$level}_nether/") && ! str_starts_with($path, "{$level}_the_end/"));

        $lost = array_values(array_unique($lost));
        sort($lost);

        return $lost;
    }

    /**
     * An admin's changes are in the server's folder now: remembered for lostEdits().
     *
     * @param  list<string>  $paths
     */
    public static function rememberEdits(int $serverId, array $paths): void
    {
        $server = Server::query()->find($serverId);

        if ($server === null || $paths === []) {
            return;
        }

        $server->edited_files = array_slice(array_values(array_unique([...($server->edited_files ?? []), ...$paths])), -self::MAX_EDITED);
        $server->save();
    }

    /**
     * What the server page shows, null for a server that isn't a modpack.
     *
     * @return array{kind: string, current: string, has_world: bool, pack_url: string|null, versions: list<array{id: string, label: string}>, error: string|null, lost: list<string>, replaced: list<string>, queued: string|null, running: array{to: string, state: string, maintenance: bool}|null, last: array{to: string, state: string, error: string|null, at: string|null}|null}|null
     */
    public function props(Server $server): ?array
    {
        if (! $server->software->isPack()) {
            return null;
        }

        $all = [];
        $error = null;

        if ($server->software === Software::Modrinth && $server->current_world_archive_id !== null) {
            try {
                $all = $this->modrinth->versions((string) $server->modrinth_project_id);
            } catch (ModrinthException $e) {
                $error = $e->getMessage();
            }
        }

        $before = $this->updates->rollbackPoint($server);

        return [
            'kind' => $server->software->value,
            'current' => $this->currentLabel($server, $all),
            'has_world' => $server->current_world_archive_id !== null,
            'pack_url' => self::installed($server)['pack_url'],
            'versions' => array_map(fn (ModrinthVersion $v): array => ['id' => $v->id, 'label' => "{$v->versionNumber} · Minecraft {$v->minecraftVersion}"], $this->newer($server, $all)),
            'error' => $error,
            'lost' => self::lostEdits($server),
            // What the last update replaced, so it can be redone.
            'replaced' => $before?->isBeforePackUpdate() === true ? array_values($before->settings['edited_files'] ?? []) : [],
            ...$this->updates->progress($server),
        ];
    }

    /**
     * @throws UpdateRefused
     */
    private function assertUpdatable(Server $server): void
    {
        if (! $server->software->isPack()) {
            throw new UpdateRefused('Only modpack servers can be updated to a new pack.');
        }

        if ($server->current_world_archive_id === null) {
            throw new UpdateRefused("{$server->name} has no saved world yet: just pick the pack in the form.");
        }

        $run = $server->activeRun()->first();

        if ($run?->update_to !== null && $run->update_state !== UpdateState::Failed) {
            throw new UpdateRefused("{$server->name} is updating to {$run->update_to} right now.");
        }
    }
}
