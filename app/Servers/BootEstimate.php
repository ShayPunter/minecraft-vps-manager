<?php

namespace App\Servers;

use App\Minecraft\Software;
use App\Models\Server;
use App\Models\ServerRun;
use Illuminate\Database\Eloquent\Builder;

/**
 * How long a start usually takes, Start pressed → Online (#5379): the median of the
 * server's own last 5 starts that came online, else nothing. Never other servers' starts:
 * a vanilla server's two minutes said nothing about a modpack's install, and every start
 * elsewhere changed the number (Shay, Nov 29). A first start that installs the software or
 * a modpack (#5351, #5352) downloads and sets everything up, so installs and ordinary
 * starts are counted apart.
 */
class BootEstimate
{
    /** Own starts the median is taken over. */
    public const OWN_SAMPLE = 5;

    /**
     * Whether the next (or current) start installs the server's software: an installable
     * type with no saved world to download (ServerLauncher::prepare()).
     */
    public static function installs(Server $server): bool
    {
        return $server->software !== Software::Custom && $server->current_world_archive_id === null;
    }

    /**
     * Median seconds from Start to Online for a start of this server, null without history.
     */
    public static function typicalSeconds(Server $server): ?int
    {
        // Installs a new modpack under the saved world (#7095): like neither kind.
        if ($server->updating_pack !== null) {
            return null;
        }

        return self::median(self::durations(self::ofKind(self::installs($server))->where('server_id', $server->id), self::OWN_SAMPLE));
    }

    /**
     * Runs that came online and installed (no world archive, installable software), or the rest.
     *
     * @return Builder<ServerRun>
     */
    private static function ofKind(bool $installs): Builder
    {
        $query = ServerRun::query()->whereNotNull('online_at');
        $installable = array_map(fn (Software $software): string => $software->value, Software::installable());

        return $installs
            ? $query->whereNull('world_archive_id')->whereHas('server', fn (Builder $q) => $q->whereIn('software', $installable))
            : $query->whereNull('update_pack')->where(fn (Builder $q) => $q
                ->whereNotNull('world_archive_id')
                ->orWhereHas('server', fn (Builder $s) => $s->whereNotIn('software', $installable)));
    }

    /**
     * @param  Builder<ServerRun>  $query
     * @return list<int>
     */
    private static function durations(Builder $query, int $limit): array
    {
        return array_values($query->orderByDesc('online_at')->orderByDesc('id')->limit($limit)
            ->get(['id', 'created_at', 'online_at'])
            ->map(fn (ServerRun $run): int => max(0, (int) $run->created_at?->diffInSeconds($run->online_at)))
            ->all());
    }

    /**
     * @param  list<int>  $values
     */
    public static function median(array $values): ?int
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1
            ? $values[$middle]
            : intdiv($values[$middle - 1] + $values[$middle], 2);
    }
}
