import { expect, logIn, test } from './fixtures';

test.use({ viewport: { width: 390, height: 844 } });

const people = [
    { email: 'shell-player@example.com', links: ['Dashboard'] },
    {
        email: 'shell-admin@example.com',
        links: ['Users', 'World storage', 'Dashboard'],
    },
];

for (const { email, links } of people) {
    test(`the phone menu closes once a page is picked (${email})`, async ({
        page,
    }) => {
        await logIn(page, email);
        const open = page.getByRole('button', { name: 'Toggle sidebar' });
        const menu = page.getByRole('dialog', { name: 'Menu' });

        // The first link of the player's menu is the page they are already on.
        for (const link of links) {
            await open.click();
            await expect(menu).toBeVisible();
            await menu.getByRole('link', { name: link, exact: true }).click();
            await expect(menu).toHaveCount(0);
        }

        // The user menu opens on top of it: Settings closes both.
        await open.click();
        await menu.locator('[data-test="sidebar-menu-button"]').click();
        await page.getByRole('menuitem', { name: 'Settings' }).click();
        await expect(page).toHaveURL(/\/settings\/profile$/);
        await expect(menu).toHaveCount(0);

        // A close button you can see and tap.
        await open.click();
        const close = menu.getByRole('button', { name: 'Close' });
        await expect(close).toBeInViewport();
        const box = await close.boundingBox();
        expect(box!.width).toBeGreaterThanOrEqual(36);
        expect(box!.height).toBeGreaterThanOrEqual(36);
        await close.click();
        await expect(menu).toHaveCount(0);
        await expect(page).toHaveURL(/\/settings\/profile$/);
    });
}
