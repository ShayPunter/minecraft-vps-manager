import { nextTick } from 'vue';

const CONTROLS =
    'input:not([type="hidden"]), select, textarea, [role="checkbox"], [role="combobox"]';

/**
 * Ties an error to the field it's about, for screen readers (#6758): the field says it's
 * wrong and reads the message as its description. Every InputError sits in the same group
 * as its field, so no form has to pass ids around.
 */
export function linkError(
    error: HTMLElement,
    id: string,
    message: string | undefined,
): void {
    const control = error.parentElement?.querySelector<HTMLElement>(CONTROLS);

    if (!control) {
        return;
    }

    // Keeps the field's own description (a hint).
    const others = (control.getAttribute('aria-describedby') ?? '')
        .split(' ')
        .filter((other) => other !== '' && other !== id);
    const ids = message ? [id, ...others] : others;

    if (ids.length > 0) {
        control.setAttribute('aria-describedby', ids.join(' '));
    } else {
        control.removeAttribute('aria-describedby');
    }

    if (message) {
        control.setAttribute('aria-invalid', 'true');
    } else {
        control.removeAttribute('aria-invalid');
    }
}

/**
 * After a refused form: go to the first wrong field that can be seen, unless the form
 * already did (the server form and the delete-account window have their own way).
 */
export async function focusFirstWrongField(): Promise<void> {
    // The form's own @error runs first, and the buttons come back to life.
    await nextTick();
    await new Promise((done) => setTimeout(done));

    if (document.activeElement?.getAttribute('aria-invalid') === 'true') {
        return;
    }

    [...document.querySelectorAll<HTMLElement>('[aria-invalid="true"]')]
        .find(
            (control) =>
                control.getClientRects().length > 0 &&
                !control.matches(':disabled'),
        )
        ?.focus();
}
