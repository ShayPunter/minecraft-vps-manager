<?php

namespace App\Servers;

use App\Enums\FileAction;
use App\Enums\RunStatus;
use App\Models\Server;
use App\Models\ServerFileChange;
use App\Models\ServerRun;
use App\Models\User;
use App\Models\WorldArchive;
use App\WorldStorage\ArchiveIndex;
use App\WorldStorage\RangeReader;
use App\WorldStorage\StorageUnavailable;
use App\WorldStorage\WorldStorage;
use App\WorldStorage\ZipInspector;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The file manager for a stopped server (#6116; LiveFiles is the one for a running server). Its folder is an archive on world storage, so
 * it shows that archive's files and keeps every edit as a pending change (ServerFileChange).
 * The next start applies them to the unpacked world (FileChanges); the archive itself never
 * changes. A change is dropped once the stop after that start has saved the world with it in,
 * so a start that fails, or a run deleted without saving, loses none of them.
 */
class FileManager
{
    /** The biggest text file it opens or saves. */
    public const MAX_TEXT_BYTES = 256 * 1024;

    /** Each one is a file or a download for the start. */
    public const MAX_CHANGES = 200;

    private const MAX_PATH_BYTES = 1000;

    /** Never text, whatever is in them: not worth a download to find out. */
    private const BINARY = '/\.(?:jar|zip|gz|tgz|7z|rar|mca|mcr|mcc|dat|dat_old|nbt|schem|schematic|litematic|png|jpe?g|gif|webp|ico|ogg|mp3|class|so|dll|exe|db|sqlite|ldb|bin|lock)$/i';

    public function __construct(
        private readonly WorldStorage $storage,
        private readonly RangeReader $ranges,
        private readonly Repository $cache,
    ) {}

    /**
     * A path inside the server folder as the saved world names it, or a refusal: the archive
     * rules, plus nothing a shell, a log line or the page would trip over.
     *
     * @throws FileRefused
     */
    public static function cleanPath(string $path): string
    {
        $bad = array_filter(explode('/', $path), fn (string $s): bool => $s === '' || $s === '.' || strlen($s) > 255 || trim($s) !== $s);

        if ($bad !== [] || strlen($path) > self::MAX_PATH_BYTES || ! ZipInspector::isSafeName($path)
            || ! mb_check_encoding($path, 'UTF-8') || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $path) !== 0) {
            throw new FileRefused('That name can\'t be used: no "..", backslashes, control characters, or spaces at either end.');
        }

        return $path;
    }

    /** What a browser upload can carry through Cloudflare (WorldArchiveController's limit too). */
    public static function maxUploadMb(): int
    {
        return min((int) config('world_storage.upload_max_mb'), (int) config('world_storage.browser_upload_max_mb'));
    }

    /** The biggest file it sends to the browser (#6765). */
    public static function maxDownloadMb(): int
    {
        return (int) config('world_storage.file_download_max_mb');
    }

    /**
     * A file on the app's disk for the browser, made by $fill. It's gone again when that fails.
     *
     * @param  Closure(resource): void  $fill
     */
    public static function localCopy(Closure $fill): string
    {
        $local = tempnam(sys_get_temp_dir(), 'mvm-file');
        $stream = $local === false ? false : fopen($local, 'wb');

        if ($local === false || $stream === false) {
            throw new FileRefused('The app couldn\'t make a temporary file for this download.');
        }

        try {
            $fill($stream);
        } catch (Throwable $e) {
            @unlink($local);

            throw $e;
        } finally {
            fclose($stream);
        }

        return $local;
    }

    /**
     * Any file as the next start will leave it, copied to the app's disk: delete it after sending.
     *
     * @return string where the copy is
     *
     * @throws FileRefused
     */
    public function download(Server $server, string $path): string
    {
        $path = self::cleanPath($path);
        $index = $this->index($server);
        $change = $this->latest($this->changes($server), $path);
        $size = $change === null ? $index->size($path) : ($change->action->putsFile() ? $change->size : null);

        if ($size === null) {
            throw new FileRefused("There's no file {$path}.");
        }

        if ($size > self::maxDownloadMb() * 1024 * 1024) {
            throw new FileRefused(basename($path).' is too big to download here (the limit is '.self::maxDownloadMb().' MB). It\'s in the whole world\'s download, in the World section.');
        }

        return self::localCopy(fn ($to) => $this->fromStorage(function () use ($server, $path, $index, $change, $size, $to): void {
            if ($change?->action === FileAction::Write) {
                fwrite($to, (string) $change->contents);
            } elseif ($change !== null) {
                $from = $this->storage->disk()->readStream((string) $change->storage_path);

                if (! is_resource($from) || stream_copy_to_stream($from, $to) !== $size) {
                    throw new FileRefused('World storage didn\'t return the whole file. Try again.');
                }

                fclose($from);
            } else {
                $index->copy($path, $this->archive($server), $this->storage, $this->ranges, $to);
            }
        }));
    }

    /**
     * A folder as the next start will leave it.
     *
     * @return array{folder: string, entries: list<array{name: string, path: string, folder: bool, size: int|null, change: string|null, usable: bool}>}
     *
     * @throws FileRefused
     */
    public function list(Server $server, string $folder): array
    {
        $folder = $folder === '' ? '' : self::cleanPath($folder);
        $index = $this->index($server);
        $changes = $this->changes($server);

        if (! $this->isFolder($index, $changes, $folder)) {
            throw new FileRefused("There's no folder {$folder}.");
        }

        $children = array_map(fn (?int $size): array => ['size' => $size, 'change' => null], $index->children($folder));
        $prefix = $folder === '' ? '' : $folder.'/';

        foreach ($changes as $change) {
            $path = $change->path;

            if ($change->action === FileAction::Delete && $prefix !== '' && str_starts_with($prefix, $path.'/')) {
                $children = [];

                continue;
            }

            if ($path === $folder || ! str_starts_with($path, $prefix)) {
                continue;
            }

            $parts = explode('/', substr($path, strlen($prefix)));
            $name = $parts[0];

            if (count($parts) > 1) {
                // Something changes further down: a new folder on the way there shows too.
                if ($change->action !== FileAction::Delete) {
                    $children[$name] ??= ['size' => null, 'change' => 'new'];
                }
            } elseif ($change->action === FileAction::Delete) {
                unset($children[$name]);
            } elseif ($change->action === FileAction::Folder) {
                $children[$name] = ['size' => null, 'change' => 'new'];
            } else {
                $children[$name] = ['size' => $change->size, 'change' => $index->isFile($path) ? 'changed' : 'new'];
            }
        }

        $entries = [];

        foreach ($children as $name => $child) {
            $path = $prefix.$name;

            $entries[] = [
                'name' => mb_scrub((string) $name, 'UTF-8'),
                'path' => mb_scrub($path, 'UTF-8'),
                'folder' => $child['size'] === null,
                'size' => $child['size'],
                'change' => $child['change'],
                // A name with odd bytes is shown but can't be opened or changed here.
                'usable' => self::isClean($path),
            ];
        }

        usort($entries, fn (array $a, array $b): int => [$b['folder'], mb_strtolower($a['name'])] <=> [$a['folder'], mb_strtolower($b['name'])]);

        return ['folder' => $folder, 'entries' => $entries];
    }

    /**
     * A text file as the next start will leave it.
     *
     * @return array{path: string, contents: string, version: string, note: string|null}
     *
     * @throws FileRefused
     */
    public function read(Server $server, string $path): array
    {
        $path = self::cleanPath($path);

        self::assertTextName($path);

        $index = $this->index($server);
        $change = $this->latest($this->changes($server), $path);
        $size = $change === null ? $index->size($path) : ($change->action->putsFile() ? $change->size : null);

        if ($size === null) {
            throw new FileRefused("There's no file {$path}.");
        }

        if ($size > self::MAX_TEXT_BYTES) {
            throw new FileRefused(basename($path).' is too big to open here (the limit is '.(self::MAX_TEXT_BYTES / 1024).' KB).');
        }

        $contents = match ($change?->action) {
            FileAction::Write => (string) $change->contents,
            FileAction::Upload => $this->fromStorage(fn (): string => (string) $this->storage->disk()->get((string) $change->storage_path)),
            default => $this->fromStorage(fn (): string => $index->read($path, $this->archive($server), $this->storage, $this->ranges)),
        };

        if (! self::isText($contents)) {
            throw new FileRefused(basename($path).' isn\'t a text file.');
        }

        return ['path' => $path, 'contents' => $contents, 'version' => hash('sha256', $contents), 'note' => self::note($path)];
    }

    /**
     * @param  string  $version  SHA-256 of the file as the page opened it, '' for one that wasn't there
     *
     * @throws FileConflict when it has changed since (#6753)
     * @throws FileRefused
     */
    public function write(Server $server, User $by, string $path, string $contents, string $version): void
    {
        $path = self::cleanPath($path);

        self::assertSavableText($contents);
        // Read outside the lock, like the index: it's a download.
        $saved = $this->latest($this->changes($server), $path) === null ? $this->savedVersion($server, $path) : null;

        $this->change($server, function (ArchiveIndex $index, array $changes) use ($server, $by, $path, $contents, $version, $saved): void {
            $this->assertFileFits($index, $changes, $path);
            $this->assertUnchanged($server, $this->latest($changes, $path), $saved, $path, $contents, $version);
            $this->drop($changes, fn (ServerFileChange $c): bool => $c->path === $path);

            $change = $this->newChange($server, $by, FileAction::Write, $path);
            $change->contents = $contents;
            $change->size = strlen($contents);
            $change->save();
        });
    }

    /**
     * The upload goes to world storage under the server's folder, never to the app's disk; the
     * start downloads it from there.
     *
     * @throws FileRefused
     */
    public function upload(Server $server, User $by, string $folder, UploadedFile $file): void
    {
        $path = self::cleanPath(($folder === '' ? '' : $folder.'/').$file->getClientOriginalName());
        $local = $file->getRealPath();

        // Said before the slow part; checked again under the lock.
        $this->assertStopped($server);
        $this->archive($server);

        $stream = $local === false ? false : fopen($local, 'rb');

        if ($local === false || $stream === false) {
            throw new FileRefused('The upload didn\'t arrive.');
        }

        $size = (int) filesize($local);
        $sha256 = (string) hash_file('sha256', $local);
        $stored = $server->slug.'/pending/'.now()->utc()->format('Ymd-His').'-'.Str::lower(Str::random(12)).'.bin';

        try {
            $this->fromStorage(function () use ($stored, $stream, $size): void {
                $disk = $this->storage->disk();
                $disk->writeStream($stored, $stream);

                if ($disk->size($stored) !== $size) {
                    throw new FileRefused('World storage didn\'t keep the whole upload. Try again.');
                }
            });

            $this->change($server, function (ArchiveIndex $index, array $changes) use ($server, $by, $path, $stored, $size, $sha256): void {
                $this->assertFileFits($index, $changes, $path);
                $this->drop($changes, fn (ServerFileChange $c): bool => $c->path === $path);

                $change = $this->newChange($server, $by, FileAction::Upload, $path);
                $change->storage_path = $stored;
                $change->size = $size;
                $change->sha256 = $sha256;
                $change->save();
            });
        } catch (Throwable $e) {
            $this->deleteStored([$stored]);

            throw $e;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * @throws FileRefused
     */
    public function makeFolder(Server $server, User $by, string $path): void
    {
        $path = self::cleanPath($path);

        $this->change($server, function (ArchiveIndex $index, array $changes) use ($server, $by, $path): void {
            if ($this->isFolder($index, $changes, $path) || $index->isFile($path) || $this->latest($changes, $path)?->action->putsFile() === true) {
                throw new FileRefused(basename($path).' is already there.');
            }

            $this->assertParentsAreFolders($index, $changes, $path);
            $this->newChange($server, $by, FileAction::Folder, $path)->save();
        });
    }

    /**
     * Something only pending is just dropped; what the saved world has gets a delete.
     *
     * @throws FileRefused
     */
    public function delete(Server $server, User $by, string $path): void
    {
        $path = self::cleanPath($path);

        $this->change($server, function (ArchiveIndex $index, array $changes) use ($server, $by, $path): void {
            $latest = $this->latest($changes, $path);
            $isFile = $latest === null ? $index->isFile($path) : $latest->action->putsFile();

            if (! $isFile && ! $this->isFolder($index, $changes, $path)) {
                throw new FileRefused("There's no {$path}.");
            }

            $this->drop($changes, fn (ServerFileChange $c): bool => $c->path === $path || str_starts_with($c->path, $path.'/'));

            if ($index->isFile($path) || $index->isFolder($path)) {
                $this->newChange($server, $by, FileAction::Delete, $path)->save();
            }
        });
    }

    /**
     * Take back these pending changes, or all of them (null). Works without reading the saved
     * world, so a server whose storage is away can still be tidied up.
     *
     * @param  list<int>|null  $ids
     * @return int how many there were
     *
     * @throws FileRefused
     */
    public function discard(Server $server, ?array $ids): int
    {
        $dropped = 0;
        $this->locked($server, function () use ($server, $ids, &$dropped): void {
            $dropped = $this->drop($this->changes($server), fn (ServerFileChange $c): bool => $ids === null || in_array($c->id, $ids, true));
        });

        return $dropped;
    }

    /**
     * @return list<ServerFileChange> in the order they're applied
     */
    public function changes(Server $server): array
    {
        return array_values(ServerFileChange::query()->where('server_id', $server->id)->orderBy('id')->get()->all());
    }

    /**
     * The pending changes for the page.
     *
     * @return array{list: list<array{id: int, action: string, path: string, size: int|null, by: string|null, at: string|null}>, applied: bool, other_world: bool}
     */
    public function pending(Server $server): array
    {
        $changes = ServerFileChange::query()->where('server_id', $server->id)->with('author:id,name')->orderBy('id')->get();
        $run = $server->activeRun()->first();

        return [
            'list' => array_values($changes->map(fn (ServerFileChange $c): array => [
                'id' => $c->id,
                'action' => $c->action->value,
                'path' => $c->path,
                'size' => $c->size,
                'by' => $c->author?->name,
                'at' => $c->created_at?->toIso8601String(),
            ])->all()),
            // On the VPS now, and gone from this list once the stop has saved the world.
            'applied' => $run !== null && $changes->contains(fn (ServerFileChange $c): bool => $c->server_run_id === $run->id),
            // Made for another saved world than the one the next start unpacks.
            'other_world' => $changes->contains(fn (ServerFileChange $c): bool => $c->world_archive_id !== $server->current_world_archive_id),
        ];
    }

    /**
     * A start put these on its VPS.
     *
     * @param  list<ServerFileChange>  $changes
     */
    public function markApplied(ServerRun $run, array $changes): void
    {
        if ($changes !== []) {
            ServerFileChange::query()->whereKey(array_map(fn (ServerFileChange $c): int => $c->id, $changes))->update(['server_run_id' => $run->id]);
        }
    }

    /**
     * The run's stop saved the world: the changes it started with are in there now.
     */
    public function settle(ServerRun $run): void
    {
        $changes = ServerFileChange::query()->where('server_id', $run->server_id)->where('server_run_id', $run->id)->get();

        // A new modpack replaced them (#7095); the archive from before it lists them.
        if ($run->update_pack === null) {
            PackUpdates::rememberEdits($run->server_id, array_values($changes->map(fn (ServerFileChange $c): string => $c->path)->all()));
        }

        $this->drop(array_values($changes->all()), fn (): bool => true);
    }

    /**
     * None of its waiting changes count any more: their uploads go from world storage too.
     */
    public function forget(Server $server): void
    {
        $this->dropChanges($this->changes($server));
    }

    /**
     * forget() for a server that was just deleted, with the changes() it had.
     *
     * @param  list<ServerFileChange>  $changes
     */
    public function dropChanges(array $changes): void
    {
        $this->drop($changes, fn (): bool => true);
    }

    /**
     * @throws FileRefused
     */
    public static function assertTextName(string $path): void
    {
        if (preg_match(self::BINARY, $path) === 1) {
            throw new FileRefused(basename($path).' isn\'t a text file.');
        }
    }

    /**
     * @throws FileRefused
     */
    public static function assertSavableText(string $contents): void
    {
        if (strlen($contents) > self::MAX_TEXT_BYTES) {
            throw new FileRefused('That\'s too long: files up to '.(self::MAX_TEXT_BYTES / 1024).' KB can be saved here. Upload it instead.');
        }

        if (! self::isText($contents)) {
            throw new FileRefused('That isn\'t plain text.');
        }
    }

    /**
     * What a page may send back as the version it opened.
     *
     * @throws FileRefused
     */
    public static function assertVersion(string $version): void
    {
        if (preg_match('/^(?:[0-9a-f]{64})?$/D', $version) !== 1) {
            throw new FileRefused('The request didn\'t arrive whole. Try again.');
        }
    }

    public static function isText(string $contents): bool
    {
        return ! str_contains($contents, "\0") && mb_check_encoding($contents, 'UTF-8');
    }

    /**
     * Files the server page's own sections, or the start itself, write over (ServerFiles).
     */
    public static function note(string $path): ?string
    {
        return match ($path) {
            'server.properties' => 'Settings saved in the server.properties section win over the same lines here.',
            'whitelist.json', 'ops.json' => 'A list saved in the Players section replaces this file on every start.',
            'run.sh', 'user_jvm_args.txt' => 'A version saved in the Start files section replaces this file on every start.',
            'eula.txt' => 'If the EULA is accepted in the Software section, every start writes this file again.',
            default => null,
        };
    }

    public static function isClean(string $path): bool
    {
        try {
            self::cleanPath($path);

            return true;
        } catch (FileRefused) {
            return false;
        }
    }

    /**
     * @throws FileRefused
     */
    private function archive(Server $server): WorldArchive
    {
        $archive = $server->currentWorldArchive;

        if ($archive === null) {
            throw new FileRefused('No saved world yet. Its files show here once the server has run and stopped.');
        }

        if (! $archive->isChecked()) {
            throw new FileRefused('Available after the first start: that start checks this world.');
        }

        return $archive;
    }

    /**
     * @throws FileRefused
     */
    private function index(Server $server): ArchiveIndex
    {
        $this->assertStopped($server);
        $archive = $this->archive($server);

        return $this->fromStorage(fn (): ArchiveIndex => ArchiveIndex::of($archive, $this->storage, $this->ranges, $this->cache));
    }

    /**
     * SHA-256 of a file as the saved world has it, '' when it isn't in there.
     *
     * @throws FileRefused
     */
    private function savedVersion(Server $server, string $path): string
    {
        $index = $this->index($server);
        $size = $index->size($path);

        if ($size === null) {
            return '';
        }

        if ($size > self::MAX_TEXT_BYTES) {
            throw new FileRefused(basename($path).' has become too big to change here (the limit is '.(self::MAX_TEXT_BYTES / 1024).' KB).');
        }

        return hash('sha256', $this->fromStorage(fn (): string => $index->read($path, $this->archive($server), $this->storage, $this->ranges)));
    }

    /**
     * Under the lock: the file is still what the page opened, or already what's being saved.
     *
     * @param  string|null  $saved  savedVersion(), null when a pending change stood in for it
     *
     * @throws FileRefused
     */
    private function assertUnchanged(Server $server, ?ServerFileChange $latest, ?string $saved, string $path, string $contents, string $version): void
    {
        if (Server::query()->whereKey($server->id)->value('current_world_archive_id') !== $server->current_world_archive_id
            || ($latest === null && $saved === null)) {
            throw new FileRefused('These files were changed just now. Nothing was saved: try again.');
        }

        $now = match ($latest?->action) {
            null => (string) $saved,
            FileAction::Write => hash('sha256', (string) $latest->contents),
            FileAction::Upload => (string) $latest->sha256,
            default => '',
        };

        if ($now !== $version && $now !== hash('sha256', $contents)) {
            throw new FileConflict($path, $now, $latest?->author?->name, $latest?->created_at?->toIso8601String());
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     *
     * @throws FileRefused
     */
    private function fromStorage(Closure $read): mixed
    {
        try {
            return $read();
        } catch (FileRefused $e) {
            throw $e;
        } catch (StorageUnavailable $e) {
            throw new FileRefused($e->getMessage(), previous: $e);
        } catch (Throwable $e) {
            Log::warning("File manager: world storage failed: {$e->getMessage()}");

            throw new FileRefused('Couldn\'t read or write world storage: '.mb_substr($e->getMessage(), 0, 300), previous: $e);
        }
    }

    /**
     * @throws FileRefused
     */
    private function assertStopped(Server $server): void
    {
        $run = $server->activeRun()->first();

        if ($run !== null) {
            throw new FileRefused($run->status === RunStatus::Online && ! $run->maintenance && ! $run->isUnprovenUpdate()
                ? "Stop {$server->name} first: this works on the saved world."
                : "{$server->name} is busy right now. Its files show here once it's online or has stopped.");
        }
    }

    /**
     * @param  Closure(ArchiveIndex, list<ServerFileChange>): void  $do
     *
     * @throws FileRefused
     */
    private function change(Server $server, Closure $do): void
    {
        // Read outside the lock: this is the slow part.
        $index = $this->index($server);

        $this->locked($server, function () use ($do, $index, $server): void {
            $do($index, $this->changes($server));
        });
    }

    /**
     * One change at a time per server, so two admins can't leave a file and a folder in the
     * same place. A start isn't held up: it applies, and marks, exactly what it read.
     *
     * @param  Closure(): void  $do
     *
     * @throws FileRefused
     */
    private function locked(Server $server, Closure $do): void
    {
        try {
            Cache::lock("mvm:files:{$server->id}", 30)->block(10, function () use ($server, $do): void {
                $this->assertStopped($server);
                $do();
            });
        } catch (LockTimeoutException) {
            throw new FileRefused('Someone else is changing these files right now. Try again.');
        }
    }

    private function newChange(Server $server, User $by, FileAction $action, string $path): ServerFileChange
    {
        if (ServerFileChange::query()->where('server_id', $server->id)->count() >= self::MAX_CHANGES) {
            throw new FileRefused('That\'s '.self::MAX_CHANGES.' pending changes, the most a start takes. Start the server once, or upload a whole world.');
        }

        $change = new ServerFileChange;
        $change->server_id = $server->id;
        $change->action = $action;
        $change->path = $path;
        $change->world_archive_id = $server->current_world_archive_id;
        $change->created_by = $by->id;

        Log::info('File change queued', ['server' => $server->slug, 'action' => $action->value, 'path' => $path, 'by' => $by->id]);

        return $change;
    }

    /**
     * @param  list<ServerFileChange>  $changes
     * @param  Closure(ServerFileChange): bool  $which
     */
    private function drop(array $changes, Closure $which): int
    {
        $ids = [];
        $stored = [];

        foreach ($changes as $change) {
            if ($which($change)) {
                $ids[] = $change->id;

                if ($change->storage_path !== null) {
                    $stored[] = $change->storage_path;
                }
            }
        }

        if ($ids !== []) {
            ServerFileChange::query()->whereKey($ids)->delete();
            $this->deleteStored($stored);
        }

        return count($ids);
    }

    /**
     * @param  list<string>  $paths
     */
    private function deleteStored(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                $disk = $this->storage->disk();

                if ($disk->exists($path)) {
                    $disk->delete($path);
                }
            } catch (Throwable $e) {
                Log::warning("Couldn't delete the uploaded file {$path} from world storage: {$e->getMessage()}");
            }
        }
    }

    /**
     * What the pending changes make of a path: the last one that puts something there or
     * deletes it (itself or a folder it's in). Null = as the saved world has it.
     *
     * @param  list<ServerFileChange>  $changes
     */
    private function latest(array $changes, string $path): ?ServerFileChange
    {
        $latest = null;

        foreach ($changes as $change) {
            if ($change->path === $path || ($change->action === FileAction::Delete && str_starts_with($path, $change->path.'/'))) {
                $latest = $change;
            }
        }

        return $latest;
    }

    /**
     * @param  list<ServerFileChange>  $changes
     */
    private function isFolder(ArchiveIndex $index, array $changes, string $path): bool
    {
        if ($path === '') {
            return true;
        }

        $is = $index->isFolder($path);

        foreach ($changes as $change) {
            if ($change->action === FileAction::Delete) {
                $is = $is && $path !== $change->path && ! str_starts_with($path, $change->path.'/');
            } elseif (str_starts_with($change->path, $path.'/') || ($change->path === $path && $change->action === FileAction::Folder)) {
                $is = true;
            }
        }

        return $is;
    }

    /**
     * A file can go here, whichever of the other changes gets discarded later: so a folder of
     * the saved world is in the way even while its delete is pending.
     *
     * @param  list<ServerFileChange>  $changes
     *
     * @throws FileRefused
     */
    private function assertFileFits(ArchiveIndex $index, array $changes, string $path): void
    {
        if ($index->isFolder($path) || $this->isFolder($index, $changes, $path)) {
            throw new FileRefused(basename($path).' is a folder, so a file can\'t have that name.');
        }

        $this->assertParentsAreFolders($index, $changes, $path);
    }

    /**
     * @param  list<ServerFileChange>  $changes
     *
     * @throws FileRefused
     */
    private function assertParentsAreFolders(ArchiveIndex $index, array $changes, string $path): void
    {
        while (($slash = strrpos($path, '/')) !== false) {
            $path = substr($path, 0, $slash);
            $pending = array_filter($changes, fn (ServerFileChange $c): bool => $c->path === $path && $c->action->putsFile());

            if ($pending !== [] || $index->isFile($path)) {
                throw new FileRefused("{$path} is a file, so nothing can go inside it.");
            }
        }
    }
}
