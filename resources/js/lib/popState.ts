// Back and Forward, before Inertia sees them (#6765). Inertia builds the page again from its
// history entry, which drops anything typed; a page can take the steps within itself instead.
// Listeners on window run in the order they were added, so this has to be app.ts's first import:
// Inertia adds its own in createInertiaApp().

type Handler = () => boolean;
const handlers = new Set<Handler>();

if (typeof window !== 'undefined') {
    window.addEventListener('popstate', (event) => {
        // The newest first: a page knows its own steps better than the leave guard does.
        if ([...handlers].reverse().some((handler) => handler())) {
            event.stopImmediatePropagation();
        }
    });
}

/**
 * @param handler true when the page dealt with it, so Inertia never hears of it
 * @returns stops listening
 */
export function onPopState(handler: Handler): () => void {
    handlers.add(handler);

    return () => handlers.delete(handler);
}
