<?php

namespace App\Console\Commands;

use App\Enums\Visibility;
use App\Models\DeletedWorld;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\WorldArchive;
use App\WorldStorage\Archives;
use App\WorldStorage\WorldStorage;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * What happened to a world: every run and save of each server, and the zips in world storage
 * no server knows (a deleted server's, say). Reads only, and made to be pasted into a chat or a
 * card: no VPS address, storage login or error text. It does hold server names (slugs), when
 * they ran and how big their worlds are, for private and link-only servers too (marked), so
 * give a slug to show one server only (#7199). A file someone named (an import) shows as its
 * folder and size unless --names is given.
 */
#[Signature('app:world-history
    {server? : a server\'s slug (default: every server)}
    {--names : also print the names of files people named themselves}')]
#[Description('List each server\'s runs and saved worlds, and the zips in storage no server knows (reads only)')]
class WorldHistory extends Command
{
    public function handle(WorldStorage $storage): int
    {
        $slug = $this->argument('server');
        $servers = Server::query()
            ->when(is_string($slug), fn ($query) => $query->where('slug', $slug))
            ->orderBy('id')
            ->get();

        if ($servers->isEmpty()) {
            $this->line(is_string($slug) ? "No server has the slug {$slug}." : 'No servers.');
        }

        foreach ($servers as $server) {
            $version = $server->minecraft_version ?? '';
            $hidden = $server->visibility === Visibility::Public ? '' : " [{$server->visibility->label()}]";
            $this->line("## {$server->slug} (server {$server->id}){$hidden}, made ".self::time($server->created_at).", {$server->software->value} {$version}");

            foreach (ServerRun::query()->where('server_id', $server->id)->orderBy('id')->get() as $run) {
                $this->line(implode(', ', [
                    "run {$run->id}: ".self::time($run->created_at).' to '.self::time($run->ended_at),
                    $run->status->value.($run->stop_reason !== null ? " ({$run->stop_reason})" : ''),
                    'online '.self::time($run->online_at),
                    'last players '.self::time($run->last_players_at),
                    $run->world_archive_id !== null ? "started from save {$run->world_archive_id}" : 'started with no save',
                    $run->saved_world_archive_id !== null ? "made save {$run->saved_world_archive_id}" : 'saved nothing',
                ]));
            }

            foreach ($server->worldArchives()->orderBy('id')->get() as $archive) {
                $current = $archive->id === $server->current_world_archive_id ? ', current' : '';
                $this->line("save {$archive->id}: ".self::time($archive->created_at).", {$archive->source}, ".self::megabytes($archive->size).', '.$this->file($archive->path).$current);
            }

            $this->newLine();
        }

        $this->line('## worlds of deleted servers');
        $deleted = DeletedWorld::query()->orderBy('id')->get();
        $shown = is_string($slug) ? $deleted->where('server_slug', $slug) : $deleted;

        foreach ($shown as $world) {
            $this->line("{$world->server_slug} (deleted ".self::time($world->created_at).'), saved '.self::time($world->saved_at).', '.self::megabytes($world->size).', '.$this->file($world->path).', goes '.self::time($world->delete_after));
        }

        if ($shown->isEmpty()) {
            $this->line('none');
        }

        $this->newLine();
        $this->line('## zips in world storage no server knows');

        try {
            $disk = $storage->disk();
            $known = [...WorldArchive::query()->pluck('path')->all(), ...$deleted->pluck('path')->all()];
            $unknown = array_values(array_filter(
                array_diff($disk->allFiles(), $known),
                fn (string $path): bool => (str_ends_with($path, '.zip') || str_ends_with($path, '.part'))
                    && (! is_string($slug) || str_starts_with($path, $slug.'/')),
            ));

            foreach ($unknown as $path) {
                $this->line($this->file($path).', '.self::megabytes($disk->size($path)));
            }

            if ($unknown === []) {
                $this->line('none');
            }
        } catch (Throwable) {
            $this->line("World storage couldn't be read. Admin -> World storage -> Test connection says why.");
        }

        return self::SUCCESS;
    }

    /** A name the app made says nothing; one a person gave can, so that's left out. */
    private function file(string $path): string
    {
        if ($this->option('names') === true || preg_match(Archives::OWN_PATH_PATTERN, $path) === 1) {
            return $path;
        }

        $folder = dirname($path);

        return ($folder === '.' ? '' : $folder.'/').'(a file someone named)';
    }

    private static function time(?CarbonImmutable $time): string
    {
        return $time?->utc()->format('Y-m-d H:i') ?? 'never';
    }

    private static function megabytes(int $bytes): string
    {
        return round($bytes / 1048576, 1).' MB';
    }
}
