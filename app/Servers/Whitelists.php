<?php

namespace App\Servers;

use App\Models\Server;
use App\Models\WorldArchive;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Whether only invited players can join a server (#6735): the admin's own white-list setting,
 * else the one in the saved world's server.properties (Minecraft's default is off).
 */
class Whitelists
{
    /**
     * Whether a player with this name could join (#7200): the whitelist is off, or the name is on it
     * or among the ops, as Minecraft decides it. Yes as well while the saved world's list isn't
     * known yet.
     */
    public static function lets(Server $server, ?string $player): bool
    {
        if (! (self::on(collect([$server]))[$server->id] ?? false)) {
            return true;
        }

        $archive = $server->current_world_archive_id !== null
            ? WorldArchive::query()->find($server->current_world_archive_id, ['id', 'files'])
            : null;

        if ($server->whitelist === null && $archive !== null && $archive->files === null) {
            return true;
        }

        $players = [
            ...($server->whitelist ?? ServerFiles::parsePlayers($archive->files['whitelist.json'] ?? '[]')),
            ...($server->ops ?? ServerFiles::parsePlayers($archive->files['ops.json'] ?? '[]')),
        ];

        return $player !== null && in_array(strtolower($player), array_map(fn (array $p): string => strtolower($p['name']), $players), true);
    }

    /**
     * For a page of servers. Open pages ask with every poll, so what a saved world says is kept in
     * the cache: an archive's files don't change once they're known.
     *
     * @param  Collection<int, Server>  $servers
     * @return array<int, bool> server id => on
     */
    public static function on(Collection $servers): array
    {
        $on = [];
        $archives = [];

        foreach ($servers as $server) {
            $own = $server->properties['white-list'] ?? null;
            $on[$server->id] = $own === 'true';

            if ($own === null && $server->current_world_archive_id !== null) {
                $archives[$server->id] = $server->current_world_archive_id;
            }
        }

        if ($archives === []) {
            return $on;
        }

        $key = fn (int $archive): string => "mvm:whitelist:{$archive}";
        $known = Cache::many(array_map($key, array_values($archives)));
        $missing = array_filter($archives, fn (int $archive): bool => ($known[$key($archive)] ?? null) === null);
        $read = $missing === [] ? collect() : WorldArchive::query()->whereKey(array_values($missing))->get(['id', 'files'])->keyBy('id');

        foreach ($archives as $server => $archive) {
            $value = $known[$key($archive)] ?? null;
            $files = $read->get($archive)?->files;

            if ($value === null && $files !== null) {
                $value = (ServerFiles::parseProperties($files['server.properties'] ?? '')['white-list'] ?? null) === 'true' ? 'on' : 'off';
                Cache::put($key($archive), $value, now()->addWeek());
            }

            $on[$server] = $value === 'on';
        }

        return $on;
    }
}
