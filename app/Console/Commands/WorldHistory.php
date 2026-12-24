<?php

namespace App\Console\Commands;

use App\Models\DeletedWorld;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\WorldArchive;
use App\WorldStorage\WorldStorage;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * What happened to a world: every run and save of each server, and the zips in world storage
 * no server knows (a deleted server's, say). Reads only. Made to be pasted into a chat or a
 * card, so no VPS address, storage login or error text, which can hold them.
 */
#[Signature('app:world-history {server? : a server\'s slug (default: every server)}')]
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
            $this->line("## {$server->slug} (server {$server->id}), made ".self::time($server->created_at).", {$server->software->value} {$version}");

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
                $this->line("save {$archive->id}: ".self::time($archive->created_at).", {$archive->source}, ".self::megabytes($archive->size).", {$archive->path}{$current}");
            }

            $this->newLine();
        }

        $this->line('## worlds of deleted servers, kept for a while');
        $deleted = DeletedWorld::query()->orderBy('id')->get();

        foreach ($deleted as $world) {
            $this->line("{$world->server_slug} (deleted ".self::time($world->created_at).'), saved '.self::time($world->saved_at).', '.self::megabytes($world->size).", {$world->path}, goes ".self::time($world->delete_after));
        }

        if ($deleted->isEmpty()) {
            $this->line('none');
        }

        $this->newLine();
        $this->line('## zips in world storage no server knows');

        try {
            $disk = $storage->disk();
            $known = [...WorldArchive::query()->pluck('path')->all(), ...$deleted->pluck('path')->all()];
            $unknown = array_values(array_filter(
                array_diff($disk->allFiles(), $known),
                fn (string $path): bool => str_ends_with($path, '.zip') || str_ends_with($path, '.part'),
            ));

            foreach ($unknown as $path) {
                $this->line("{$path}, ".self::megabytes($disk->size($path)));
            }

            if ($unknown === []) {
                $this->line('none');
            }
        } catch (Throwable) {
            $this->line("World storage couldn't be read. Admin -> World storage -> Test connection says why.");
        }

        return self::SUCCESS;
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
