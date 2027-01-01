import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import type { FlashToast } from '@/types/ui';

/** Stays until it's closed (#6742). The same one again takes the place of the first. */
export function errorToast(message: string): void {
    toast.error(message, {
        id: message,
        duration: Infinity,
        closeButton: true,
    });
}

/**
 * The toaster comes with the layout, which loads on its own: after logging in, or when a link in
 * a mail is opened, a message can be here first. It waits for the toaster then (#7179).
 */
let toasters = 0;
let waiting: FlashToast | null = null;

export function toasterMounted(): void {
    toasters++;

    if (waiting !== null) {
        show(waiting);
        waiting = null;
    }
}

export function toasterUnmounted(): void {
    toasters--;
}

function show(data: FlashToast): void {
    if (data.type === 'error') {
        errorToast(data.message);

        return;
    }

    toast[data.type](data.message);
}

export function initializeFlashToast(): void {
    router.on('flash', (event) => {
        const flash = (event as CustomEvent).detail?.flash;
        const data = flash?.toast as FlashToast | undefined;

        if (!data) {
            return;
        }

        if (toasters === 0) {
            waiting = data;

            return;
        }

        show(data);
    });
}
