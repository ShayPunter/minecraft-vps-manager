import { computed, ref } from 'vue';
import type { ComputedRef } from 'vue';
import type { ServerSummary } from '@/types/servers';

const KEY = 'mvm:started';
const started = ref<string | null>(read());

function read(): string | null {
    try {
        return sessionStorage.getItem(KEY);
    } catch {
        return null; // Storage is blocked: the title just forgets on a reload.
    }
}

/** This tab started that server: its state goes in the tab's title (#6743). */
export function rememberStart(slug: string): void {
    started.value = slug;

    try {
        sessionStorage.setItem(KEY, slug);
    } catch {
        // See read().
    }
}

/**
 * The page's title: the state of the server this tab started, for people who wait in another
 * tab, else the page's own.
 */
export function useStartedTitle(
    servers: () => readonly ServerSummary[],
    fallback: () => string,
): ComputedRef<string> {
    return computed(() => {
        const server = servers().find((one) => one.slug === started.value);

        switch (server?.status) {
            case 'provisioning':
            case 'booting':
            case 'starting':
                return 'Starting...';
            case 'online':
                return `Ready: ${server.name}`;
            case 'stopped':
                return server.start_failed ? "Didn't start" : fallback();
            default:
                return fallback();
        }
    });
}
