/** Errors as Inertia sends them: "idle_minutes", "props.motd", "fallback_locations.0". */
type FormErrors = Record<string, string | undefined>;

function isShown(element: Element): boolean {
    return element.getClientRects().length > 0;
}

/**
 * The control an error belongs to. A hidden input stands for something picked elsewhere
 * (the Modrinth search), so its group's first real control is used instead.
 */
function controlFor(form: HTMLElement, key: string): HTMLElement | null {
    const [first, ...rest] = key.split('.');
    const names = [
        first + rest.map((part) => `[${part}]`).join(''),
        `${first}[]`,
        first,
    ];

    for (const name of names) {
        const control =
            form.querySelector<HTMLElement>(
                `[name="${CSS.escape(name)}"]:not([type="hidden"], :disabled)`,
            ) ??
            form
                .querySelector(`[name="${CSS.escape(name)}"]`)
                ?.closest('.grid')
                ?.querySelector<HTMLElement>(
                    'input:not([type="hidden"], :disabled), select:not(:disabled)',
                );

        if (control) {
            return control;
        }
    }

    return null;
}

/**
 * After a refused save (#6732, #6748): scroll to the first field with an error that can be
 * seen now, and focus it. False when none of them has a field on screen.
 */
export function focusFirstError(
    form: HTMLElement | null,
    errors: FormErrors,
): boolean {
    if (!form) {
        return false;
    }

    const [control] = Object.keys(errors)
        .map((key) => controlFor(form, key))
        .filter((found) => found !== null)
        .filter(isShown)
        .sort((a, b) =>
            a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING
                ? -1
                : 1,
        );

    if (!control) {
        return false;
    }

    control.focus({ preventScroll: true });
    control.scrollIntoView({ block: 'center' });

    return true;
}

/** "1 problem", "2 problems". */
export function problemCount(errors: FormErrors): string {
    const count = Object.keys(errors).length;

    return `${count} ${count === 1 ? 'problem' : 'problems'}`;
}
