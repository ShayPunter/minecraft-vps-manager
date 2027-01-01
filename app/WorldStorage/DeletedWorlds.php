<?php

namespace App\WorldStorage;

use App\Models\DeletedWorld;
use App\Models\Server;
use App\Models\User;
use App\Models\WorldArchive;
use App\Servers\VersionUpdates;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Deleting a server "with its saved worlds" isn't final at once (#6559): the world it would have
 * started with next, and any world from before a start over (#6571), stay in storage for
 * `world_storage.keep_deleted_days`. Deleting it without them keeps every world until an admin
 * deletes it here (#6755). An admin can download them, or restore one as a new server.
 */
class DeletedWorlds
{
    /** What a restored server gets back. Not its share link: that one stays dead. */
    private const SERVER_SETTINGS = [
        'name', 'slug', 'description', 'visibility', 'icon_url', 'server_type', 'location', 'fallback_locations',
        'start_command', 'java_version', 'idle_minutes', 'boot_timeout_minutes', 'max_uptime_hours', 'extra_ports', 'subdomain', 'wake_on_join',
        'software', 'minecraft_version', 'minecraft_build', 'pack_url', 'pack_sha256', 'modrinth_project_id', 'modrinth_version_id',
        'modrinth_title', 'heap_mb', 'properties', 'whitelist', 'ops', 'run_sh', 'user_jvm_args',
        'eula_accepted_at', 'eula_accepted_by',
    ];

    private const ARCHIVE_FIELDS = ['sha256', 'source', 'files', 'mods', 'uploaded_by', 'world_version', 'version_checked_at', 'has_level'];

    private const SLUG_MAX = 40;

    public function __construct(
        private readonly WorldStorage $storage,
        private readonly Archives $archives,
        private readonly VersionUpdates $updates,
    ) {}

    public static function days(): int
    {
        return max(1, (int) config('world_storage.keep_deleted_days'));
    }

    /**
     * The saves worth keeping when the server goes: its current world (else its newest save), and
     * the worlds from before a start over or a replacement (#6731), which can be a different world.
     *
     * @return Collection<int, WorldArchive>
     */
    public function worthKeeping(Server $server): Collection
    {
        $archives = $server->worldArchives()->orderByDesc('id')->get();
        $newest = $archives->firstWhere('id', $server->current_world_archive_id) ?? $archives->first();

        return $archives
            ->filter(fn (WorldArchive $archive): bool => $archive->id === $newest?->id || $archive->isBeforeStartOver() || $archive->wasReplaced())
            ->values()
            ->toBase();
    }

    /**
     * Delete the server and keep these saves of it. The files stay where they are.
     *
     * @param  Collection<int, WorldArchive>  $archives
     * @param  bool  $untilAsked  no date: only an admin removes them (#6755)
     */
    public function deleteServer(Server $server, Collection $archives, bool $untilAsked = false): void
    {
        DB::transaction(function () use ($server, $archives, $untilAsked): void {
            foreach ($archives as $archive) {
                // The current world goes with the server's software, any other one with its own.
                $own = $archive->id !== $server->current_world_archive_id ? $archive->settings : null;
                $world = new DeletedWorld;
                $world->server_name = $server->name;
                $world->server_slug = $server->slug;
                $world->label = $own !== null ? (string) ($own['label'] ?? '') : $server->softwareLabel();
                $world->server = [
                    ...array_intersect_key($server->attributesToArray(), array_flip(self::SERVER_SETTINGS)),
                    'before_start_over' => $own,
                ];
                $world->path = $archive->path;
                $world->size = $archive->size;
                $world->archive = array_intersect_key($archive->attributesToArray(), array_flip(self::ARCHIVE_FIELDS));
                $world->saved_at = $archive->created_at;
                $world->delete_after = $untilAsked ? null : now()->addDays(self::days());
                $world->save();
            }

            // Takes its world_archives rows along.
            $server->delete();
        });
    }

    /**
     * A new server with the old one's settings and this world, which its next start downloads.
     *
     * @throws StorageUnavailable
     * @throws RuntimeException when it can't be restored
     */
    public function restore(DeletedWorld $world): Server
    {
        return $this->locked($world, function (DeletedWorld $world): Server {
            $disk = $this->storage->disk();

            try {
                $size = $disk->exists($world->path) ? $disk->size($world->path) : null;
            } catch (Throwable $e) {
                throw new RuntimeException("Couldn't read {$world->path} on world storage: {$e->getMessage()}", previous: $e);
            }

            if ($size === null) {
                throw new RuntimeException("{$world->path} isn't in world storage any more.");
            }

            if ($size !== $world->size) {
                throw new RuntimeException("{$world->path} is {$size} bytes in world storage and was {$world->size}.");
            }

            return DB::transaction(function () use ($world): Server {
                $server = $this->serverFrom($world);
                $server->save();

                $archive = new WorldArchive;
                $archive->forceFill(array_intersect_key($world->archive, array_flip(self::ARCHIVE_FIELDS)));
                $archive->uploaded_by = $this->userId($world->archive['uploaded_by'] ?? null);
                $archive->server_id = $server->id;
                $archive->path = $world->path;
                $archive->size = $world->size;
                $archive->created_at = $world->saved_at;

                if ($archive->source === 'save') {
                    $archive->noteSoftware($server, 'save');
                }

                $archive->save();

                $server->current_world_archive_id = $archive->id;
                $server->save();
                $world->delete();

                return $server;
            });
        });
    }

    /**
     * Remove the file and the row now.
     *
     * @throws RuntimeException when storage won't delete the file: the row stays, to try again
     */
    public function delete(DeletedWorld $world): void
    {
        $this->locked($world, function (DeletedWorld $world): null {
            // Never a file a server uses.
            if (! WorldArchive::query()->where('path', $world->path)->exists() && ! $this->archives->deleteFile($world->path)) {
                throw new RuntimeException("{$world->fileName()} couldn't be removed from world storage.");
            }

            $world->delete();

            return null;
        });
    }

    /**
     * Scheduled hourly: remove the ones whose time is up, never one without a date. One that won't
     * go is tried again.
     */
    public function purge(): int
    {
        $deleted = 0;

        foreach (DeletedWorld::query()->whereNotNull('delete_after')->where('delete_after', '<=', now())->orderBy('id')->get() as $world) {
            try {
                $this->delete($world);
                $deleted++;
            } catch (RuntimeException $e) {
                Log::warning("Deleted server's world not removed yet: {$e->getMessage()}");
            }
        }

        return $deleted;
    }

    /**
     * For Admin → World storage.
     *
     * @return list<array{id: int, server_name: string, label: string|null, file_name: string, size: int, saved_at: string|null, delete_after: string|null}>
     */
    public function props(): array
    {
        return array_values(DeletedWorld::query()->orderByRaw('delete_after is null')->orderBy('delete_after')->orderBy('id')->get()->map(fn (DeletedWorld $world): array => [
            'id' => $world->id,
            'server_name' => $world->server_name,
            'label' => $world->label,
            'file_name' => $world->fileName(),
            'size' => $world->size,
            'saved_at' => $world->saved_at?->toIso8601String(),
            'delete_after' => $world->delete_after?->toIso8601String(),
        ])->all());
    }

    private function serverFrom(DeletedWorld $world): Server
    {
        $server = new Server;
        $server->forceFill(array_intersect_key($world->server, array_flip(self::SERVER_SETTINGS)));
        $server->slug = $this->freeSlug($server->slug);
        $server->eula_accepted_by = $this->userId($server->eula_accepted_by);

        // Its address went to another server meanwhile.
        if ($server->subdomain !== null && Server::query()->where('subdomain', $server->subdomain)->exists()) {
            $server->subdomain = null;
            $server->wake_on_join = false;
        }

        $before = $world->server['before_start_over'] ?? null;

        if (is_array($before)) {
            $this->updates->putBack($server, $before);
        }

        return $server;
    }

    private function freeSlug(string $slug): string
    {
        $free = $slug;

        for ($n = 2; Server::query()->where('slug', $free)->exists(); $n++) {
            $free = rtrim(substr($slug, 0, self::SLUG_MAX - strlen("-{$n}")), '-')."-{$n}";
        }

        return $free;
    }

    private function userId(mixed $id): ?int
    {
        return is_int($id) && User::query()->whereKey($id)->exists() ? $id : null;
    }

    /**
     * One at a time per world: a purge must not delete the file under a restore.
     *
     * @template T
     *
     * @param  Closure(DeletedWorld): T  $work
     * @return T
     *
     * @throws RuntimeException
     */
    private function locked(DeletedWorld $world, Closure $work): mixed
    {
        $lock = Cache::lock("mvm:deleted-world:{$world->id}", 120);

        if (! $lock->get()) {
            throw new RuntimeException('It\'s being restored or deleted right now.');
        }

        try {
            return $work(DeletedWorld::query()->find($world->id) ?? throw new RuntimeException('It has just been restored or deleted.'));
        } finally {
            $lock->release();
        }
    }
}
