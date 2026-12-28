<?php

namespace App\Servers;

use App\Models\Server;
use App\Models\ServerRun;

/**
 * Limits on starts by joining a Wake on join server (#7200). Nobody signs in for one and the
 * player name can be made up, so without these a stranger who knows a server's name could keep
 * a paid VPS running all day and take the slots of people who are signed in.
 *
 *  - a budget per server per day (UTC calendar day): `minecraft.join_starts_per_day`, apart
 *    from the website's guest budget (#5818);
 *  - a join must leave `minecraft.guest_free_slots` of the `max_running` slots free.
 */
class JoinStarts
{
    public static function perDay(): int
    {
        return max(0, (int) config('minecraft.join_starts_per_day'));
    }

    /**
     * Starts by a join since midnight (UTC), failed ones included: a VPS that was created
     * still cost money.
     */
    public static function usedToday(Server $server): int
    {
        return ServerRun::query()
            ->where('server_id', $server->id)
            ->where('started_by_join', true)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();
    }

    /**
     * Called inside ServerLauncher::start()'s lock, after the "already running" and cap checks.
     *
     * @throws StartRefused
     */
    public static function check(Server $server, int $activeRuns, int $cap): void
    {
        $perDay = self::perDay();

        if (self::usedToday($server) >= $perDay) {
            throw StartRefused::joinBudget($perDay);
        }

        if ($activeRuns >= $cap - GuestStarts::freeSlots()) {
            throw StartRefused::joinSlot();
        }
    }
}
