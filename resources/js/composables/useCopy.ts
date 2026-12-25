import { onBeforeUnmount, ref } from 'vue';

// Copies text and says for 2 s whether that worked, for a Copy button's own label.
export function useCopy() {
    const state = ref<'idle' | 'copied' | 'failed'>('idle');
    let timer: ReturnType<typeof setTimeout> | undefined;

    async function copy(text: string): Promise<void> {
        clearTimeout(timer);

        try {
            if (!navigator.clipboard) {
                throw new Error('No clipboard');
            }

            await navigator.clipboard.writeText(text);
            state.value = 'copied';
        } catch {
            state.value = 'failed';
        }

        timer = setTimeout(() => (state.value = 'idle'), 2000);
    }

    onBeforeUnmount(() => clearTimeout(timer));

    return { state, copy };
}
