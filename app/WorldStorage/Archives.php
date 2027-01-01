<?php

namespace App\WorldStorage;

use App\Models\DeletedWorld;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Models\WorldArchive;
use App\Servers\ServerFiles;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * A server's world archives on the storage server (#5288). Each one is a file under
 * `<slug>/` in the base folder plus a WorldArchive row; the server's current one is what
 * the next start downloads. Only the newest `world_storage.keep` (3) are kept, and every world
 * that was replaced by an upload, an import or a switch (#6731).
 */
class Archives
{
    /**
     * Imports (#6092): zips too big for a browser upload go into `<slug>/import/` on the
     * storage server by hand (sftp, rsync, any S3 client), and an admin picks one there.
     */
    public const IMPORT_FOLDER = 'import';

    /** What newPath() makes (and DirectUploads' unfinished `.part`). */
    public const OWN_PATH_PATTERN = '#^[a-z0-9-]+/\d{8}-\d{6}-[a-z0-9]{6}-(?:save|upload|link)\.(?:zip|tar\.gz)(?:\.part)?$#D';

    /** A file name in the import folder that the app (and prepare.sh) can use as it is. */
    public const IMPORT_NAME_PATTERN = '/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,150}\.'.ArchiveFormat::SUFFIX_PATTERN.'$/D';

    /** How many files in an import folder the admin page lists. */
    public const IMPORT_LIST_LIMIT = 50;

    public function __construct(
        private readonly WorldStorage $storage,
        private readonly RangeReader $ranges,
        private readonly Repository $cache,
    ) {}

    public function importFolder(Server $server): string
    {
        return $server->slug.'/'.self::IMPORT_FOLDER;
    }

    public static function isUsableImportName(string $name): bool
    {
        return preg_match(self::IMPORT_NAME_PATTERN, $name) === 1 && ! str_contains($name, '..');
    }

    /**
     * The zips waiting in the server's import folder: every file there that no archive row
     * uses yet, newest first. A name the app can't use as it is (spaces, other characters)
     * is listed with `usable` false, so the admin knows to rename it.
     *
     * @return list<array{name: string, size: int, modified_at: string|null, usable: bool}>
     *
     * @throws StorageUnavailable
     * @throws RuntimeException when the folder can't be read
     */
    public function waitingImports(Server $server): array
    {
        $disk = $this->storage->disk();
        $folder = $this->importFolder($server);

        try {
            $paths = $disk->files($folder);
        } catch (Throwable $e) {
            throw new RuntimeException("Couldn't read {$folder}/ on world storage: {$e->getMessage()}", previous: $e);
        }

        // Any server's, and a deleted one's (#6559): a slug can be used again.
        $known = [
            ...WorldArchive::query()->where('path', 'like', $folder.'/%')->pluck('path')->all(),
            ...DeletedWorld::query()->where('path', 'like', $folder.'/%')->pluck('path')->all(),
        ];
        $files = [];

        foreach ($paths as $path) {
            $name = basename($path);

            if (in_array($path, $known, true) || ArchiveFormat::fromName($name) === null) {
                continue;
            }

            try {
                $size = $disk->size($path);
                $modified = $disk->lastModified($path);
            } catch (Throwable) {
                continue;
            }

            $files[] = [
                'name' => $name,
                'size' => $size,
                'modified_at' => $modified > 0 ? now()->setTimestamp($modified)->utc()->toIso8601String() : null,
                'usable' => self::isUsableImportName($name) && $size > 0,
            ];
        }

        usort($files, fn (array $a, array $b): int => strcmp((string) $b['modified_at'], (string) $a['modified_at']));

        return array_slice($files, 0, self::IMPORT_LIST_LIMIT);
    }

    /**
     * A zip in the import folder becomes the server's current archive, where it is: nothing
     * is copied, so a 17 GB world is adopted at once. The app doesn't read it (the Forge
     * server may not have the disk for it): its first start downloads it on the VPS, which
     * checks the zip rules and works out the SHA-256 (WorldSync, `world_sha256=` line), and
     * the app then records the hash. The size is checked on every start.
     *
     * @throws StorageUnavailable
     * @throws RuntimeException when the file can't be used
     */
    public function adoptImport(Server $server, string $name, User $by): WorldArchive
    {
        if (! self::isUsableImportName($name)) {
            throw new RuntimeException('Rename the file to letters, digits, dots, dashes and underscores (ending .zip, .tar.gz or .tgz) first.');
        }

        $path = $this->importFolder($server).'/'.$name;

        if ($server->worldArchives()->where('path', $path)->exists()) {
            throw new RuntimeException("{$name} is already one of {$server->name}'s archives.");
        }

        if (WorldArchive::query()->where('path', $path)->exists() || DeletedWorld::query()->where('path', $path)->exists()) {
            throw new RuntimeException("{$name} is the world of another or a deleted server (see Admin → World storage). Copy it to a new name first.");
        }

        $disk = $this->storage->disk();

        try {
            $exists = $disk->exists($path);
            $size = $exists ? $disk->size($path) : 0;
        } catch (Throwable $e) {
            throw new RuntimeException("Couldn't read {$path} on world storage: {$e->getMessage()}", previous: $e);
        }

        if (! $exists) {
            throw new RuntimeException("There's no {$name} in {$this->importFolder($server)}/ any more.");
        }

        if ($size <= 0) {
            throw new RuntimeException("{$name} is empty.");
        }

        $archive = $this->record($server, $path, $size, null, 'import', null, $by, null);
        $this->lookForLevel($archive);

        Log::info('World archive imported', ['server' => $server->slug, 'archive' => $archive->id, 'size' => $size, 'by' => $by->id]);

        return $archive;
    }

    /**
     * What an import's first start found (#6092): the SHA-256 the VPS worked out, and the
     * world's own server.properties etc. Only fills in an archive that has neither yet.
     *
     * @param  array<string, string>  $files
     */
    public function markChecked(WorldArchive $archive, string $sha256, array $files): void
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $sha256) !== 1) {
            return;
        }

        $fresh = WorldArchive::query()->whereKey($archive->id)->whereNull('sha256')->first();

        if ($fresh === null) {
            return;
        }

        $fresh->sha256 = $sha256;
        $fresh->files ??= $files;
        $fresh->save();
    }

    /**
     * An admin's world or modpack zip becomes the server's current archive.
     *
     * @throws UnsafeArchive when the zip could unpack outside the server folder
     * @throws StorageUnavailable when storage isn't set up
     * @throws RuntimeException when the upload to storage fails
     */
    public function storeUpload(Server $server, UploadedFile $file, User $by): WorldArchive
    {
        $local = $file->getRealPath();

        if ($local === false) {
            throw new RuntimeException('The upload didn\'t arrive.');
        }

        // A zip or a tar.gz, by its first bytes (#tar.gz): stored under its own ending, so
        // prepare.sh unpacks it the right way. The first stop saves a zip either way.
        $format = ArchiveFormat::assertSafe($local);

        $size = (int) filesize($local);
        $sha256 = (string) hash_file('sha256', $local);
        $path = $this->newPath($server, 'upload.'.$format);
        $disk = $this->storage->disk();

        $stream = fopen($local, 'rb');

        if ($stream === false) {
            throw new RuntimeException('The upload couldn\'t be read.');
        }

        try {
            $disk->writeStream($path, $stream);
        } catch (Throwable $e) {
            throw new RuntimeException("The upload to world storage failed: {$e->getMessage()}", previous: $e);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $stored = $disk->size($path);

        if ($stored !== $size) {
            $this->deleteFile($path);

            throw new RuntimeException("World storage has {$stored} bytes of the {$size} uploaded: nothing was changed.");
        }

        $archive = $this->record($server, $path, $size, $sha256, 'upload', null, $by, ArchiveFormat::serverFiles($local));
        $archive->has_level = ArchiveFormat::hasLevel($local);
        $archive->save();

        Log::info('World archive uploaded', ['server' => $server->slug, 'archive' => $archive->id, 'size' => $size, 'by' => $by->id]);

        return $archive;
    }

    /**
     * Whether an import or a direct upload holds a world (#6731). The app never has the file
     * itself: a zip's list is read with a few ranged reads. Best effort, null = couldn't look.
     */
    public function lookForLevel(WorldArchive $archive): void
    {
        if (ArchiveFormat::fromName($archive->path) !== ArchiveFormat::ZIP) {
            return;
        }

        try {
            $archive->has_level = ArchiveIndex::of($archive, $this->storage, $this->ranges, $this->cache)->hasLevel();
            $archive->save();
        } catch (Throwable $e) {
            Log::info("Didn't look for a level.dat in {$archive->path}: {$e->getMessage()}");
        }
    }

    /**
     * Before the server switches to it: the file is still there, and whole.
     *
     * @throws StorageUnavailable
     * @throws RuntimeException
     */
    public function assertStored(WorldArchive $archive): void
    {
        $disk = $this->storage->disk();

        try {
            $size = $disk->exists($archive->path) ? $disk->size($archive->path) : null;
        } catch (Throwable $e) {
            throw new RuntimeException("Couldn't read {$archive->path} on world storage: {$e->getMessage()}", previous: $e);
        }

        if ($size === null) {
            throw new RuntimeException("{$archive->fileName()} isn't in world storage any more.");
        }

        if ($size !== $archive->size) {
            throw new RuntimeException("{$archive->fileName()} is {$size} bytes in world storage and was {$archive->size}.");
        }
    }

    /**
     * Make a stored file the server's current archive, then drop the oldest past the limit. A
     * stop's save carries the world on; anything else replaces it, so that one is kept (#6731).
     *
     * @param  array<string, string>|null  $files  the world's own server.properties etc. (#5377, ServerFiles); null = not known yet (an import, #6092)
     * @param  list<array{name: string, sha512: string}>|null  $mods  a Fabric server's mods (#6115); null = not listed
     */
    public function record(Server $server, string $path, int $size, ?string $sha256, string $source, ?ServerRun $run = null, ?User $by = null, ?array $files = [], ?array $mods = null): WorldArchive
    {
        $archive = DB::transaction(function () use ($server, $path, $size, $sha256, $source, $run, $by, $files, $mods): WorldArchive {
            $archive = new WorldArchive;
            $archive->server_id = $server->id;
            $archive->path = $path;
            $archive->size = $size;
            $archive->sha256 = $sha256;
            $archive->source = $source;
            $archive->files = $files;
            $archive->mods = $mods;
            $archive->server_run_id = $run?->id;
            $archive->uploaded_by = $by?->id;

            // As the database has it: the caller's copy can be as old as the upload is long. An
            // update's new version isn't saved yet, and comes along.
            $now = Server::query()->findOrFail($server->id)
                ->forceFill(array_intersect_key($server->getDirty(), array_flip(WorldArchive::SOFTWARE_SETTINGS)));

            if ($source === 'save') {
                $archive->noteSoftware($now, 'save');
            } else {
                $now->currentWorldArchive?->keepReplaced($now);
            }

            $archive->save();

            $server->current_world_archive_id = $archive->id;
            $server->save();

            return $archive;
        });

        $this->prune($server);

        return $archive;
    }

    /**
     * Keep the newest few, and always the current one and the pinned ones (the world from before
     * the last version update #6115 or a start over #6571, and replaced ones #6731). A file that won't delete is logged
     * and its row kept, so the next prune tries again.
     */
    public function prune(Server $server): void
    {
        $keep = max(1, (int) config('world_storage.keep'));

        $server->worldArchives()
            ->orderByDesc('id')
            ->skip($keep)
            ->take(PHP_INT_MAX)
            ->get()
            ->reject(fn (WorldArchive $archive): bool => $archive->id === $server->current_world_archive_id || $archive->pinned_at !== null)
            ->each(function (WorldArchive $archive): void {
                if ($this->deleteFile($archive->path)) {
                    $archive->delete();
                }
            });
    }

    /**
     * An admin deletes one kept world for good (#6842). Everything is looked up again under the lock
     * that starts and switches take: the page that asked may be old. The world is claimed there, so
     * no switch can pick it while storage takes its time, and no start has to wait for that. When
     * it's unclear whether the file is really gone, the row stays.
     *
     * @throws StorageUnavailable
     * @throws RuntimeException with the reason, and nothing is changed in the list
     */
    public function deleteKept(Server $server, int $id): WorldArchive
    {
        // Far longer than storage takes with every retry.
        $claim = Cache::lock(self::claimKey($id), 1800);

        try {
            $archive = Cache::lock('mvm:start', 15)->block(5, function () use ($server, $id, $claim): WorldArchive {
                $archive = $server->worldArchives()->whereKey($id)->first()
                    ?? throw new RuntimeException("That world isn't in the list any more.");

                if ($server->activeRun()->exists()) {
                    throw new RuntimeException("Stop {$server->name} first.");
                }

                if (Server::query()->where('current_world_archive_id', $archive->id)->exists()) {
                    throw new RuntimeException("{$archive->fileName()} is the current world now, so it wasn't deleted.");
                }

                if (WorldArchive::query()->where('path', $archive->path)->whereKeyNot($archive->id)->exists()
                    || DeletedWorld::query()->where('path', $archive->path)->exists()) {
                    throw new RuntimeException("{$archive->fileName()} is also the world of another or a deleted server, so it wasn't deleted.");
                }

                if (! $claim->get()) {
                    throw new RuntimeException("{$archive->fileName()} is being deleted already.");
                }

                return $archive;
            });
        } catch (LockTimeoutException) {
            throw new RuntimeException('Another server is being started right now. Try again in a moment.');
        }

        try {
            $this->removeForGood($archive);
            $archive->delete();
        } finally {
            $claim->release();
        }

        return $archive;
    }

    /**
     * Whether deleteKept() is at work on it. Ask under the `mvm:start` lock, where claims are made.
     */
    public static function isBeingDeleted(int $id): bool
    {
        $claim = Cache::lock(self::claimKey($id), 5);

        if (! $claim->get()) {
            return true;
        }

        $claim->release();

        return false;
    }

    private static function claimKey(int $id): string
    {
        return "mvm:world-delete:{$id}";
    }

    /**
     * Unlike deleteFile(), a file that isn't there is a refusal: storage may point somewhere else now.
     *
     * @throws StorageUnavailable
     * @throws RuntimeException
     */
    private function removeForGood(WorldArchive $archive): void
    {
        $disk = $this->storage->disk();

        try {
            $found = $disk->exists($archive->path);
            $gone = $found && $disk->delete($archive->path) && ! $disk->exists($archive->path);
        } catch (Throwable $e) {
            Log::warning("Couldn't delete world archive {$archive->path}: {$e->getMessage()}");

            throw new RuntimeException("World storage didn't delete {$archive->fileName()}: {$e->getMessage()}", previous: $e);
        }

        if (! $found) {
            throw new RuntimeException("{$archive->fileName()} isn't in world storage, so it stays in the list. Was the storage server changed?");
        }

        if (! $gone) {
            throw new RuntimeException("World storage didn't delete {$archive->fileName()}. Try again.");
        }
    }

    /**
     * Delete a server's archives from storage but these (when an admin deletes the server and
     * ticks the box, #6559). Returns the paths that couldn't be deleted.
     *
     * @param  list<int>  $keep  archive ids, the current one among them
     * @return list<string>
     */
    public function deleteAllBut(Server $server, array $keep): array
    {
        $failed = [];

        foreach ($server->worldArchives()->whereNotIn('id', $keep)->get() as $archive) {
            if ($this->deleteFile($archive->path)) {
                $archive->delete();
            } else {
                $failed[] = $archive->path;
            }
        }

        return $failed;
    }

    /**
     * @return resource
     *
     * @throws StorageUnavailable
     * @throws RuntimeException
     */
    private function readStream(string $path)
    {
        $stream = $this->storage->disk()->readStream($path);

        if (! is_resource($stream)) {
            throw new RuntimeException("World storage has no file at {$path}.");
        }

        return $stream;
    }

    /**
     * An archive as a download, streamed through the app.
     *
     * @throws StorageUnavailable
     * @throws RuntimeException
     */
    public function download(string $path, int $size): StreamedResponse
    {
        $stream = $this->readStream($path);

        return response()->streamDownload(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, basename($path), [
            'Content-Type' => str_ends_with($path, '.zip') ? 'application/zip' : 'application/gzip',
            'Content-Length' => (string) $size,
        ]);
    }

    public function newPath(Server $server, string $suffix): string
    {
        return $server->slug.'/'.now()->utc()->format('Ymd-His').'-'.Str::lower(Str::random(6)).'-'.$suffix;
    }

    public function deleteFile(string $path): bool
    {
        try {
            $disk = $this->storage->disk();

            if ($disk->exists($path)) {
                $disk->delete($path);
            }

            return true;
        } catch (Throwable $e) {
            Log::warning("Couldn't delete world archive {$path}: {$e->getMessage()}");

            return false;
        }
    }
}
