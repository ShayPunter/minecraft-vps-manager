import type { ServerSummary } from '@/types/servers';

const time = new Intl.DateTimeFormat('en-GB', {
    hour: '2-digit',
    minute: '2-digit',
});
const day = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: 'short',
});

/** "at 21:40", or "on 23 Dec at 21:40", in the visitor's time zone. */
function clock(at: Date, now: Date): string {
    const days = at.toDateString() === now.toDateString() ? '' : 'on ';

    return `${days === '' ? '' : `${days}${day.format(at)} `}at ${time.format(at)}`;
}

/** "5 min ago" within the hour, "3 hours ago" within the day, else the clock. */
function ago(at: Date, now: Date): string {
    const minutes = Math.floor((now.getTime() - at.getTime()) / 60_000);

    if (minutes < 1) {
        return 'just now';
    }

    if (minutes < 60) {
        return `${minutes} min ago`;
    }

    const hours = Math.floor(minutes / 60);

    return hours < 24
        ? `${hours} ${hours === 1 ? 'hour' : 'hours'} ago`
        : clock(at, now);
}

/** The end of a server's maximum uptime (#7837): "Stops at 21:40 at the latest." */
export function latestStopText(
    server: Pick<ServerSummary, 'max_uptime_ends_at'>,
    now: Date = new Date(),
): string | null {
    return server.max_uptime_ends_at === null
        ? null
        : `Stops ${clock(new Date(server.max_uptime_ends_at), now)} at the latest, also with players on.`;
}

/** Why and when a server stopped (#6741), without anyone's name. */
export function stoppedText(
    server: Pick<ServerSummary, 'last_stop' | 'idle_minutes'>,
    now: Date = new Date(),
): string | null {
    const stop = server.last_stop;

    if (stop === null) {
        return null;
    }

    const at = new Date(stop.at);
    const saved = stop.saved ? ' The world is saved.' : '';

    switch (stop.reason) {
        case 'idle':
            return `Stopped ${ago(at, now)}: nobody was on for ${server.idle_minutes} ${server.idle_minutes === 1 ? 'minute' : 'minutes'}.${saved}`;
        case 'max_uptime':
            return `Stopped ${clock(at, now)}: it had been online for as long as it may.${saved}`;
        case 'admin':
            return `Stopped by an admin ${clock(at, now)}.${saved}`;
        case 'starter':
            return `Stopped ${clock(at, now)} by the player who started it.${saved}`;
        case 'update':
            return `Updated, and stopped ${clock(at, now)}.${saved}`;
        default:
            return `Stopped ${clock(at, now)}.${saved}`;
    }
}
