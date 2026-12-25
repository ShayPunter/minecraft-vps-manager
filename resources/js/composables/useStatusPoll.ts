import { router } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import type { Ref } from 'vue';
import { someoneWaits } from '@/composables/useReadyNotice';
import type { ServerStatus } from '@/types/servers';

/** While something is moving: provisioning, booting, starting or stopping. */
export const FAST_POLL_MS = 5_000;

/**
 * When every server is stopped, online or failed (#5753). The idle countdowns tick in the
 * browser (useCountdown), so a slow poll only delays news from other tabs: someone else's
 * Start, the watchdog's stop, the player count (which the watchdog reads once a minute).
 */
export const IDLE_POLL_MS = 30_000;

/** Checks without an answer before the page says that it can't update (#6733). */
export const MISSES_BEFORE_NOTE = 3;

const MOVING: readonly ServerStatus[] = [
    'provisioning',
    'booting',
    'starting',
    'stopping',
];

export function pollInterval(statuses: readonly ServerStatus[]): number {
    return statuses.some((status) => MOVING.includes(status))
        ? FAST_POLL_MS
        : IDLE_POLL_MS;
}

/**
 * Reloads `only` every 5 s while a server is changing state and every 30 s otherwise.
 * The poll restarts at the new interval as soon as the statuses change (a Start in this
 * tab switches to 5 s straight away), and the list reloads once when the tab is looked at
 * again (Inertia slows polls down in a background tab).
 *
 * A check that fails never touches the page (#6733): Inertia would cover it with the
 * server's error page. Returns when the list was last right, once a few checks in a row
 * went unanswered, for StaleNote; null while all is well.
 */
export function useStatusPoll(
    statuses: () => readonly ServerStatus[],
    only: string[],
): Readonly<Ref<number | null>> {
    const interval = computed(() => pollInterval(statuses()));
    const staleSince = ref<number | null>(null);
    let poll: ReturnType<typeof router.poll> | null = null;
    let lastGood = Date.now();
    // Checks sent since the last answer, one that hangs included.
    let unanswered = 0;

    const missed = (count: number): void => {
        if (count >= MISSES_BEFORE_NOTE) {
            staleSince.value = lastGood;
        }
    };

    const options = {
        only,
        onStart: () => {
            missed(unanswered);
            unanswered++;
        },
        onHttpException: () => {
            missed(unanswered);

            return false;
        },
        onNetworkError: () => {
            missed(unanswered);

            return false;
        },
    };

    const begin = (ms: number): void => {
        poll?.destroy();
        // Slower in a background tab, unless someone waits there for a start (#6766).
        poll = router.poll(ms, options, { keepAlive: someoneWaits.value });
    };

    // Any answer that reached the page brings the list with it: a poll, a Start, a Stop.
    const stopListening = router.on('success', () => {
        lastGood = Date.now();
        unanswered = 0;
        staleSince.value = null;
    });

    const onVisible = (): void => {
        if (!document.hidden) {
            router.reload(options);
        }
    };

    onMounted(() => {
        begin(interval.value);
        document.addEventListener('visibilitychange', onVisible);
    });
    watch([interval, someoneWaits], ([ms]) => begin(ms));
    onUnmounted(() => {
        poll?.destroy();
        poll = null;
        stopListening();
        document.removeEventListener('visibilitychange', onVisible);
    });

    return staleSince;
}
