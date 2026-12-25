import { onBeforeUnmount, onMounted, onUpdated } from 'vue';
import type { Ref } from 'vue';

/**
 * Keeps the keyboard's place on a server card (#6758). Start disappears once it's pressed and
 * Stop takes over, or neither shows for a while: the focus goes to the new button, or waits on
 * the card until there is one. Not when the person has moved on to something else.
 *
 * The buttons carry `data-server-action`; the card needs `tabindex="-1"`.
 */
export function useActionFocus(card: Ref<HTMLElement | null>): void {
    let acting = false;

    const onFocus = (event: FocusEvent): void => {
        const target = event.target as HTMLElement;

        // The question before a stop is part of the same action.
        if (target === card.value || target.closest('[role="dialog"]')) {
            return;
        }

        acting =
            card.value?.contains(target) === true &&
            target.closest('[data-server-action]') !== null;
    };

    const settle = (): void => {
        const element = card.value;
        const active = document.activeElement;

        if (
            !acting ||
            !element ||
            (active !== document.body && active !== element)
        ) {
            return;
        }

        const button = element.querySelector<HTMLButtonElement>(
            '[data-server-action]',
        );

        if (!button) {
            element.focus({ preventScroll: true });
        } else if (!button.disabled) {
            button.focus({ preventScroll: true });
        }
    };

    onMounted(() => document.addEventListener('focusin', onFocus));
    onBeforeUnmount(() => document.removeEventListener('focusin', onFocus));
    // Later too: a closing window gives the focus back a moment after the update.
    onUpdated(() => {
        settle();
        setTimeout(settle, 100);
    });
}
