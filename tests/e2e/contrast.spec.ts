import type { Locator } from '@playwright/test';
import { expect, logIn, test } from './fixtures';
import { axe, openWithServers, server } from './shell';

// Colours you can read in both themes (#6737): text 4.5:1, outlines and focus rings 3:1.

const failed = server({
    status: 'failed',
    status_label: 'Last start failed',
    error: 'The VPS never came up.',
    error_label: 'Last start failed',
});
const notAnswering = server({
    id: 9002,
    name: 'Skyblock',
    slug: 'skyblock',
    status: 'online',
    status_label: 'Not responding',
    look: 'attention',
    health: 'not_responding',
    address: 'skyblock.example.com',
    can_start: false,
    can_stop: true,
});

/** Contrast of a control's outline or focus ring with the page behind it. */
async function contrast(
    control: Locator,
    part: 'border' | 'ring',
): Promise<number> {
    // The ring fades in.
    await control.evaluate((el) =>
        Promise.all(el.getAnimations().map((a) => a.finished)),
    );

    return control.evaluate((el, which) => {
        const context = document
            .createElement('canvas')
            .getContext('2d', { willReadFrequently: true })!;
        const paint = (colours: string[]): number => {
            for (const colour of colours) {
                context.fillStyle = colour;
                context.fillRect(0, 0, 1, 1);
            }
            const [r, g, b] = [...context.getImageData(0, 0, 1, 1).data].map(
                (value) => {
                    const c = value / 255;

                    return c <= 0.04045
                        ? c / 12.92
                        : ((c + 0.055) / 1.055) ** 2.4;
                },
            );

            return 0.2126 * r + 0.7152 * g + 0.0722 * b;
        };

        const style = getComputedStyle(el);
        // box-shadow is Tailwind's list of shadows; the ring is the 3px one.
        const ring = style.boxShadow
            .split(/,(?![^(]*\))/)
            .find((shadow) => / 0px 0px 0px [23]px/.test(shadow));
        const colour =
            which === 'border'
                ? style.borderTopColor
                : (ring ?? 'transparent')
                      .replace(/ 0px 0px 0px [23]px.*/, '')
                      .trim();
        const behind = getComputedStyle(document.body).backgroundColor;
        const [a, b] = [paint([behind]), paint([behind, colour])].sort(
            (x, y) => y - x,
        );

        return (a + 0.05) / (b + 0.05);
    }, part);
}

for (const theme of ['light', 'dark'] as const) {
    test.describe(theme, () => {
        test.use({ colorScheme: theme });

        test(`text, outlines and focus rings on the pages of a guest (${theme})`, async ({
            page,
        }) => {
            await openWithServers(page, '/', [failed, notAnswering]);
            await expect(page.locator('html')).toHaveClass(
                theme === 'dark' ? /dark/ : /^(?!.*dark)/,
            );
            expect(await axe(page, ['color-contrast'])).toEqual([]);

            const start = page.getByRole('button', {
                name: 'Start Friday Survival',
            });
            await start.focus();
            expect(await contrast(start, 'ring')).toBeGreaterThanOrEqual(3);

            await page.goto('/login');
            const email = page.getByLabel('Email address');
            const password = page.getByLabel('Password', { exact: true });
            const remember = page.getByRole('checkbox');
            await password.focus();
            expect(await contrast(email, 'border')).toBeGreaterThanOrEqual(3);
            expect(await contrast(password, 'ring')).toBeGreaterThanOrEqual(3);
            expect(await contrast(remember, 'border')).toBeGreaterThanOrEqual(
                3,
            );
            await remember.focus();
            expect(await contrast(remember, 'ring')).toBeGreaterThanOrEqual(3);
        });

        test(`text on the pages of an admin (${theme})`, async ({ page }) => {
            await logIn(page, `shell-contrast-${theme}@example.com`);
            await openWithServers(page, '/dashboard', [failed, notAnswering]);
            expect(await axe(page, ['color-contrast'])).toEqual([]);

            for (const path of [
                '/admin/world-storage',
                '/settings/appearance',
                '/settings/profile',
            ]) {
                await page.goto(path);
                await expect(page.getByRole('main')).toBeVisible();
                expect(await axe(page, ['color-contrast']), path).toEqual([]);
            }

            // White on a red button, at rest and under the mouse.
            const remove = page.locator('[data-test="delete-user-button"]');
            await expect(remove).toBeVisible();
            await remove.hover();
            expect(await axe(page, ['color-contrast'])).toEqual([]);
        });
    });
}
