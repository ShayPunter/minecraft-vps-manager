import { router } from '@inertiajs/vue3';
import { errorToast } from '@/lib/flashToast';

/**
 * What Start and Stop do when the answer isn't a page (#6733). Without these, Inertia covers
 * the page with the server's error page, and does nothing at all without a connection.
 * For `<Form v-bind="serverActionErrors">`.
 */
export const serverActionErrors = {
    onHttpException(response: { status: number }): boolean {
        if (response.status === 429) {
            errorToast('Too many tries. Wait a minute, then try again.');
        } else if ([401, 403, 404, 419].includes(response.status)) {
            // Signed out meanwhile, or the server is gone: the page itself knows. The dashboard
            // sends people to the login page and back, the others show what's there now.
            router.visit(window.location.href, {
                replace: true,
                preserveScroll: true,
                onSuccess: (page) => {
                    if (!page.component.startsWith('auth/')) {
                        errorToast("That didn't work. Try again.");
                    }
                },
            });
        } else {
            errorToast(
                'Something went wrong on the site. Try again in a minute.',
            );
        }

        return false;
    },

    onNetworkError(): boolean {
        errorToast(
            "Couldn't reach the site. Check your connection and try again.",
        );

        return false;
    },
};
