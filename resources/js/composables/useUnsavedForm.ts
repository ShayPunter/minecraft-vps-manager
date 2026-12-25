import { nextTick, onMounted, onUnmounted, ref } from 'vue';
import { useLeaveGuard } from '@/composables/useLeaveGuard';

const TOUCHES = ['focusin', 'pointerdown', 'keydown'];
const CHANGES = ['input', 'change', 'click', 'keyup'];

/**
 * Whether a form (by its id) differs from what it was, and the question before leaving it
 * (#6736). Compared by what it would send, so typing something and taking it back is no change.
 * Until someone touches the form, what it settles on by itself (a list that loads later) is what
 * it was.
 */
export function useUnsavedForm(id: string, lost: string) {
    const unsaved = ref(false);
    let form: HTMLFormElement | null = null;
    let touched = false;
    let before = '';

    const read = (): string =>
        form === null
            ? ''
            : JSON.stringify(
                  [...new FormData(form)].map(([key, value]) => [
                      key,
                      typeof value === 'string' ? value : value.name,
                  ]),
              );

    function touch(): void {
        if (!touched) {
            before = read();
            touched = true;
        }
    }

    // After Vue has put the change in the hidden fields too.
    async function check(): Promise<void> {
        touched = true;
        await nextTick();
        unsaved.value = read() !== before;
    }

    /** It was saved, and the page has what came back. */
    async function markSaved(): Promise<void> {
        await nextTick();
        before = read();
        unsaved.value = false;
    }

    onMounted(() => {
        form = document.getElementById(id) as HTMLFormElement | null;
        before = read();
        TOUCHES.forEach((name) => form?.addEventListener(name, touch, true));
        CHANGES.forEach((name) => form?.addEventListener(name, check));
    });

    onUnmounted(() => {
        TOUCHES.forEach((name) => form?.removeEventListener(name, touch, true));
        CHANGES.forEach((name) => form?.removeEventListener(name, check));
    });

    useLeaveGuard({
        lost: () => (touched && read() !== before ? lost : null),
    });

    return { unsaved, markSaved };
}
