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

export function initializeFlashToast(): void {
    router.on('flash', (event) => {
        const flash = (event as CustomEvent).detail?.flash;
        const data = flash?.toast as FlashToast | undefined;

        if (!data) {
            return;
        }

        if (data.type === 'error') {
            errorToast(data.message);

            return;
        }

        toast[data.type](data.message);
    });
}
