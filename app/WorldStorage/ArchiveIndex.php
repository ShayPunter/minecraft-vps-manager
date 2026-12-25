<?php

namespace App\WorldStorage;

use App\Models\WorldArchive;
use App\Servers\FileRefused;
use Closure;
use Illuminate\Contracts\Cache\Repository;
use RuntimeException;

/**
 * What's in a saved world (#6116): its files by their path in the server folder, the way
 * prepare.sh unpacks it (a zip or tar.gz holding one folder is unpacked from inside it).
 *
 * A zip is read with a few ranged reads. A tar.gz has no index and can only be read from the
 * start, so a small one is copied to a temp file for a moment and a big one is refused: the
 * first stop saves it as a zip.
 *
 * @phpstan-import-type ZipEntry from ZipDirectory
 */
final class ArchiveIndex
{
    /** The biggest tar.gz it reads through. */
    public const MAX_TAR_BYTES = 200 * 1024 * 1024;

    private const CACHE_SECONDS = 3600;

    /** The database cache keeps a value in one row: a longer list is read again each time. */
    private const MAX_CACHED_BYTES = 1024 * 1024;

    /** @var array<array-key, true> every folder, also those only named by a file inside */
    private array $folders = [];

    /** @var array<array-key, ZipEntry> files by path */
    private array $files = [];

    /**
     * @param  list<ZipEntry>  $entries
     */
    public function __construct(array $entries)
    {
        $paths = [];
        $tops = [];

        foreach ($entries as $entry) {
            // A tar made with `tar -C folder .` names everything "./…".
            $parts = array_values(array_filter(explode('/', $entry['name']), fn (string $part): bool => $part !== '' && $part !== '.'));

            if ($parts === []) {
                continue;
            }

            $paths[] = [implode('/', $parts), $entry];
            $tops[$parts[0]] = ($tops[$parts[0]] ?? false) || count($parts) > 1 || $entry['dir'];
        }

        $prefix = count($tops) === 1 && reset($tops) === true ? array_key_first($tops).'/' : '';

        foreach ($paths as [$path, $entry]) {
            if ($prefix !== '') {
                if (! str_starts_with($path, $prefix)) {
                    continue;
                }

                $path = substr($path, strlen($prefix));
            }

            if ($entry['dir']) {
                $this->folders[$path] = true;
            } else {
                $this->files[$path] = $entry;
            }

            while (($slash = strrpos($path, '/')) !== false) {
                $path = substr($path, 0, $slash);

                if (isset($this->folders[$path])) {
                    break;
                }

                $this->folders[$path] = true;
            }
        }
    }

    /**
     * @throws FileRefused when this storage or archive can't be looked into
     * @throws UnsafeArchive|RuntimeException when reading it fails
     */
    public static function of(WorldArchive $archive, WorldStorage $storage, RangeReader $ranges, Repository $cache): self
    {
        $key = "mvm:archive-index:{$archive->id}";
        $cached = $cache->get($key);

        if (is_string($cached)) {
            $entries = @unserialize((string) @gzuncompress((string) base64_decode($cached, true)), ['allowed_classes' => false]);

            if (is_array($entries)) {
                /** @var list<ZipEntry> $entries */
                return new self($entries);
            }
        }

        $entries = self::isTar($archive)
            ? self::withTarCopy($archive, $storage, TarGz::entries(...))
            : ZipDirectory::entries(self::reader($archive, $storage, $ranges), $archive->size);

        // Text for the database cache: names in a zip can be any bytes.
        $packed = base64_encode((string) gzcompress(serialize($entries)));

        if (strlen($packed) <= self::MAX_CACHED_BYTES) {
            $cache->put($key, $packed, self::CACHE_SECONDS);
        }

        return new self($entries);
    }

    /**
     * A small file's bytes as the saved world has them (check size() first).
     *
     * @throws FileRefused|UnsafeArchive|RuntimeException
     */
    public function read(string $path, WorldArchive $archive, WorldStorage $storage, RangeReader $ranges): string
    {
        $entry = $this->files[$path] ?? throw new FileRefused("There's no {$path} in the saved world.");

        return self::isTar($archive)
            ? self::withTarCopy($archive, $storage, fn (string $local): string => TarGz::fileAt($local, $entry['at']))
            : ZipDirectory::contents(self::reader($archive, $storage, $ranges), $entry);
    }

    /**
     * A file's bytes into a stream, a piece at a time (check size() first).
     *
     * @param  resource  $to
     *
     * @throws FileRefused|UnsafeArchive|RuntimeException
     */
    public function copy(string $path, WorldArchive $archive, WorldStorage $storage, RangeReader $ranges, $to): void
    {
        $entry = $this->files[$path] ?? throw new FileRefused("There's no {$path} in the saved world.");

        if (self::isTar($archive)) {
            self::withTarCopy($archive, $storage, fn (string $local) => TarGz::copyFileAt($local, $entry['at'], $to));
        } else {
            ZipDirectory::copy(self::reader($archive, $storage, $ranges), $entry, $to);
        }
    }

    public function size(string $path): ?int
    {
        return $this->files[$path]['size'] ?? null;
    }

    /** Whether there's a world anywhere in it (#6731). */
    public function hasLevel(): bool
    {
        foreach (array_keys($this->files) as $path) {
            if (basename((string) $path) === 'level.dat') {
                return true;
            }
        }

        return false;
    }

    public function isFile(string $path): bool
    {
        return isset($this->files[$path]);
    }

    public function isFolder(string $path): bool
    {
        return $path === '' || isset($this->folders[$path]);
    }

    /**
     * @return array<array-key, int|null> name => size, null for a folder
     */
    public function children(string $folder): array
    {
        $prefix = $folder === '' ? '' : $folder.'/';
        $start = strlen($prefix);
        $children = [];

        foreach ([$this->folders, $this->files] as $paths) {
            foreach ($paths as $path => $entry) {
                $path = (string) $path;

                if (strlen($path) > $start && ($start === 0 || str_starts_with($path, $prefix)) && strpos($path, '/', $start) === false) {
                    $children[substr($path, $start)] = is_array($entry) ? $entry['size'] : null;
                }
            }
        }

        return $children;
    }

    private static function isTar(WorldArchive $archive): bool
    {
        return ArchiveFormat::fromName($archive->path) === ArchiveFormat::TAR_GZ;
    }

    /**
     * @return Closure(int, int): string
     */
    private static function reader(WorldArchive $archive, WorldStorage $storage, RangeReader $ranges): Closure
    {
        $settings = $storage->settings();

        if (! RangeReader::supports($settings)) {
            throw new FileRefused('The file manager needs SFTP or S3 world storage: FTP can\'t read a part of a saved world.');
        }

        return $ranges->open($settings, $archive->path);
    }

    /**
     * @template T
     *
     * @param  callable(string): T  $use  gets the copy's path
     * @return T
     */
    private static function withTarCopy(WorldArchive $archive, WorldStorage $storage, callable $use): mixed
    {
        if ($archive->size > self::MAX_TAR_BYTES) {
            throw new FileRefused('This world is a big tar.gz, which can\'t be looked into. Start the server and stop it once: the stop saves it as a zip.');
        }

        $from = $storage->disk()->readStream($archive->path);
        $local = tempnam(sys_get_temp_dir(), 'mvm-tar');

        if (! is_resource($from) || $local === false) {
            throw new RuntimeException("World storage has no file at {$archive->path}.");
        }

        try {
            $to = fopen($local, 'wb');

            if ($to === false || stream_copy_to_stream($from, $to) !== $archive->size) {
                throw new RuntimeException('World storage didn\'t return the whole saved world.');
            }

            fclose($to);

            return $use($local);
        } finally {
            fclose($from);
            @unlink($local);
        }
    }
}
