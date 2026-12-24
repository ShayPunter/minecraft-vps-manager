<?php

namespace App\Servers;

use App\Minecraft\Installer;
use App\Minecraft\LevelInfo;
use App\Minecraft\Software;
use App\Minecraft\VersionSource;
use App\Minecraft\VersionSourceException;
use App\Models\Server;
use App\Models\WorldArchive;
use App\WorldStorage\ArchiveIndex;
use App\WorldStorage\RangeReader;
use App\WorldStorage\UnsafeArchive;
use App\WorldStorage\WorldStorage;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps a Vanilla, Paper or Fabric server's version true to its saved world (#6553). Until then
 * a form could say Paper 26.2 while the world ran Vanilla 26.4.1, and an update compared with
 * the wrong number. The world's own level.dat decides: save.sh reports it on every stop, and
 * checkSaved() reads it from worlds saved before that.
 */
class WorldVersion
{
    /** save.sh and checkSaved() leave a bigger level.dat alone. */
    public const MAX_BYTES = 262144;

    /** ServerBrands as each software writes them. */
    private const BRANDS = ['vanilla' => Software::Vanilla, 'paper' => Software::Paper, 'fabric' => Software::Fabric];

    public function __construct(
        private readonly VersionSource $versions,
        private readonly WorldStorage $storage,
        private readonly RangeReader $ranges,
        private readonly Repository $cache,
    ) {}

    /**
     * After a save: what its "mvmlevel <base64>" line says. Without one, checkSaved() looks later.
     */
    public function fromSave(Server $server, WorldArchive $archive, string $output): void
    {
        if (preg_match('/^mvmlevel ([A-Za-z0-9+\/=]+)$/m', $output, $m) === 1) {
            $this->apply($server, $archive, (string) base64_decode($m[1], true));
        }
    }

    /**
     * Every sweep: read level.dat from the current saved worlds nobody has looked into yet. A
     * storage problem is tried again an hour later. Not while a server runs: its stop reports it.
     */
    public function checkSaved(): void
    {
        $servers = Server::query()
            ->whereIn('software', Software::versioned())
            ->whereNotNull('minecraft_version')
            ->whereDoesntHave('activeRun')
            ->whereHas('currentWorldArchive', fn ($query) => $query->where('source', 'save')->whereNull('version_checked_at'))
            ->with('currentWorldArchive')
            ->get();

        foreach ($servers as $server) {
            $archive = $server->currentWorldArchive;

            if ($archive === null || ! $this->cache->add("mvm:world-version:{$archive->id}", 1, 3600)) {
                continue;
            }

            try {
                $this->apply($server, $archive, $this->levelOf($archive));
            } catch (FileRefused|UnsafeArchive) {
                // Can't be looked into at all (FTP storage, a big tar.gz): the next stop reports it.
                $this->apply($server, $archive, '');
            } catch (Throwable $e) {
                Log::info("Version of {$server->slug}'s saved world not read: {$e->getMessage()}");
            }
        }
    }

    private function levelOf(WorldArchive $archive): string
    {
        $index = ArchiveIndex::of($archive, $this->storage, $this->ranges, $this->cache);
        $name = trim(ServerFiles::parseProperties($archive->files['server.properties'] ?? '')['level-name'] ?? '', '/');
        $path = ($name === '' ? 'world' : $name).'/level.dat';
        $size = $index->size($path);

        return $size === null || $size > self::MAX_BYTES ? '' : $index->read($path, $archive, $this->storage, $this->ranges);
    }

    private function apply(Server $server, WorldArchive $archive, string $level): void
    {
        $info = LevelInfo::read($level);
        $archive->world_version = $info['version'] ?? null;

        if ($info === null || $this->correct($server, $info['version'], $info['brands'])) {
            $archive->version_checked_at = now();
        }

        // The version noted with the save (#6731) follows what the world just said, and only that.
        if ($info !== null && ($archive->settings['reason'] ?? null) === 'save' && $server->minecraft_version === $info['version']) {
            $archive->settings = [
                ...$archive->settings,
                ...array_intersect_key($server->getAttributes(), array_flip(['software', 'minecraft_version', 'minecraft_build', 'java_version', 'start_command'])),
                'label' => $server->softwareLabel(),
            ];
        }

        $archive->save();
    }

    /**
     * False when the Java it needs couldn't be looked up: tried again later. Until then
     * VersionUpdates still compares with the world's own version.
     *
     * @param  list<string>  $brands
     */
    private function correct(Server $server, string $version, array $brands): bool
    {
        if (! in_array($server->software, Software::versioned(), true) || $server->minecraft_version === null) {
            return true;
        }

        // The list only grows, so it names the software only while there's one on it.
        $software = (count($brands) === 1 ? self::BRANDS[strtolower($brands[0])] ?? null : null) ?? $server->software;

        if ($software === $server->software && $version === $server->minecraft_version) {
            return true;
        }

        try {
            $java = Installer::javaFor($this->versions->javaFor($software, $version));
        } catch (VersionSourceException $e) {
            Log::warning("{$server->slug} says {$server->software->value} {$server->minecraft_version}, its world {$software->value} {$version}; not corrected yet: {$e->getMessage()}");

            return false;
        }

        Log::warning('Server version corrected from its saved world', [
            'server' => $server->slug,
            'was' => "{$server->software->value} {$server->minecraft_version}",
            'is' => "{$software->value} {$version}",
        ]);

        $server->start_command = Installer::commandFor($server->start_command, $software);
        $server->software = $software;
        $server->minecraft_version = $version;
        $server->minecraft_build = null;
        $server->java_version = $java ?? $server->java_version;

        // An update picked against the wrong version may be a step back.
        if ($server->updating_to !== null && version_compare($server->updating_to, $version, '<')) {
            $server->updating_to = null;
            $server->updating_software = null;
            $server->update_java_version = null;
        }

        $server->save();

        return true;
    }
}
