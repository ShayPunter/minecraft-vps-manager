import { router } from '@inertiajs/vue3';
import { onUnmounted, shallowRef } from 'vue';
import { onPopState } from '@/lib/popState';
import { logout } from '@/routes';

// Asks before typed text, settings or a running upload is lost (#6736), whichever way someone
// leaves: a link, Back or Forward, signing out, a reload or closing the tab. LeaveDialog.vue shows
// the question; the browser asks its own on a reload. A page's own requests are never asked about.

type Guard = {
    /** What leaving loses now, as a sentence, or null for nothing. */
    lost: () => string | null;
    /** Only a reload or closing the tab loses it: the app's own links are fine. */
    onlyUnload?: boolean;
    /** Another request from this page stops it too (Inertia runs one at a time). */
    onlyRequest?: boolean;
};

type Visit = {
    url: URL;
    method: string;
    data: unknown;
    only: string[];
    async: boolean;
    prefetch: boolean;
    onFinish?: (visit: unknown) => void;
};

const guards = new Set<Guard>();

/** The question on screen: what would be lost, and going on anyway. */
export const leaving = shallowRef<{
    lost: string[];
    leave: () => void;
} | null>(null);

// The answer was "leave": the visit that follows isn't asked about again.
let answered = false;

function lostBy(filter: (guard: Guard) => boolean): string[] {
    return [...guards]
        .filter(filter)
        .map((guard) => guard.lost())
        .filter((lost) => lost !== null);
}

/** Whether a visit takes this page away: a save, a poll or "Look for files" doesn't. */
function leaves(visit: Visit): boolean {
    if (visit.method !== 'get') {
        return visit.url.pathname === logout.url();
    }

    return (
        visit.url.pathname !== window.location.pathname ||
        (visit.only.length === 0 && !visit.async)
    );
}

// This page's history entry, to put it back when someone presses Back and then stays.
let here: { state: unknown; url: string } | null = null;

/** Call after changing the page's own address. */
export function rememberAddress(): void {
    here = { state: window.history.state, url: window.location.href };
}

const rememberSoon = (): void => {
    window.setTimeout(rememberAddress);
};

function onBeforeUnload(event: BeforeUnloadEvent): void {
    if (!answered && lostBy(() => true).length > 0) {
        event.preventDefault();
    }
}

if (typeof window !== 'undefined') {
    router.on('before', (event) => {
        const visit = event.detail.visit as unknown as Visit;

        if (answered || visit.prefetch || visit.async) {
            return;
        }

        const goes = leaves(visit);
        const lost = lostBy((guard) =>
            goes ? !guard.onlyUnload : guard.onlyRequest === true,
        );

        if (lost.length === 0) {
            return;
        }

        leaving.value = {
            lost,
            leave: () => {
                answered = true;
                // The same visit again, with its own callbacks.
                router.visit(visit.url, {
                    ...(event.detail.visit as object),
                    onFinish: (done) => {
                        answered = false;
                        visit.onFinish?.(done);
                    },
                });
            },
        };

        return false;
    });

    // Added when this file loads, so a page's own handler (added later) is asked first.
    onPopState(() => {
        if (answered || !here) {
            return false;
        }

        const lost = lostBy((guard) => !guard.onlyUnload);

        if (lost.length === 0) {
            return false;
        }

        // The browser has moved already: put this page back on top, so Back leads there again.
        window.history.pushState(here.state, '', here.url);
        leaving.value = {
            lost,
            leave: () => {
                answered = true;
                window.history.back();
            },
        };

        return true;
    });

    router.on('navigate', () => {
        answered = false;
        leaving.value = null;
        rememberSoon();
    });
}

function add(guard: Guard): () => void {
    if (guards.size === 0) {
        window.addEventListener('beforeunload', onBeforeUnload);
        // Typing or clicking comes before anything can be lost.
        document.addEventListener('input', rememberSoon, true);
        document.addEventListener('click', rememberSoon, true);
    }

    guards.add(guard);

    return () => {
        guards.delete(guard);

        if (guards.size === 0) {
            window.removeEventListener('beforeunload', onBeforeUnload);
            document.removeEventListener('input', rememberSoon, true);
            document.removeEventListener('click', rememberSoon, true);
        }
    };
}

/** For as long as the component is there. */
export function useLeaveGuard(guard: Guard): void {
    onUnmounted(add(guard));
}

/** For something that goes on after its page is gone: call the answer when it's done. */
export const guardUnload = (lost: () => string | null): (() => void) =>
    add({ lost, onlyUnload: true });
