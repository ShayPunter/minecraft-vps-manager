import { expect, logIn, test } from './fixtures';

// The menu and breadcrumbs (#6761), and the wording around signing in (#6763).

test('an admin sees where they are, also on sub-pages', async ({ page }) => {
    await logIn(page, 'shell-menu@example.com');
    const menu = page.locator('[data-slot="sidebar"]');
    const current = menu.locator('a[aria-current="page"]');
    const crumbs = page.getByRole('navigation', { name: 'breadcrumb' });

    await expect(current).toHaveText(['Dashboard']);
    await expect(menu.getByText('Admin', { exact: true })).toBeVisible();
    await expect(menu.getByText('Platform')).toHaveCount(0);

    await page.goto('/admin/servers/create');
    await expect(current).toHaveText(['Servers']);

    // A server of its own, for the edit and log pages.
    await page.getByLabel('Name').fill('Menu Plots');
    await page.getByLabel('Slug').fill('menu-plots');
    await page.getByLabel('Software').selectOption('custom');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Menu Plots.')).toBeVisible();

    await page.goto('/admin/servers/menu-plots/edit');
    await expect(current).toHaveText(['Servers']);
    await expect(crumbs.getByRole('listitem')).toHaveText([
        'Servers',
        'Menu Plots',
    ]);

    await page.goto('/admin/servers/menu-plots/log');
    await expect(current).toHaveText(['Servers']);
    await expect(crumbs.getByRole('listitem')).toHaveText([
        'Servers',
        'Menu Plots',
        'Log',
    ]);
    await crumbs.getByRole('link', { name: 'Menu Plots' }).click();
    await expect(page).toHaveURL(/\/admin\/servers\/menu-plots\/edit$/);
    await crumbs.getByRole('link', { name: 'Servers' }).click();
    await expect(page).toHaveURL(/\/admin\/servers$/);

    // Leave no server behind: other specs count them.
    await page.getByRole('button', { name: 'Delete Menu Plots' }).click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: /^Delete/ })
        .click();
    await expect(page.getByText('Deleted Menu Plots.')).toBeVisible();

    await page.goto('/admin/users');
    await page.getByRole('link', { name: 'Edit Shelly Menu' }).click();
    await expect(current).toHaveText(['Users']);
    await expect(crumbs.getByRole('listitem')).toHaveText([
        'Users',
        'Shelly Menu',
    ]);
});

test('a player has no admin group and no code link, and reads what deleting an account does', async ({
    page,
}) => {
    await logIn(page, 'shell-wording@example.com');
    const menu = page.locator('[data-slot="sidebar"]');
    await expect(menu.getByRole('link', { name: 'Dashboard' })).toBeVisible();
    await expect(menu.getByText('Admin', { exact: true })).toHaveCount(0);
    await expect(menu.getByRole('link', { name: 'Repository' })).toHaveCount(0);
    await expect(
        page.getByText('It stops by itself when nobody is playing.'),
    ).toBeVisible();

    await page.goto('/settings/profile');
    await page.locator('[data-test="delete-user-button"]').click();
    await expect(page.getByRole('dialog')).toContainText(
        'Your account goes. Servers and worlds stay. Only an admin can make you a new one.',
    );

    // Signed in, the home page doesn't tell you to log in.
    await page.goto('/');
    await expect(page).toHaveTitle(/^Minecraft servers - /);
    await expect(page.getByRole('main')).not.toContainText(/log in/i);
});

test('a guest reads who has an account', async ({ page }) => {
    await page.goto('/');
    const main = page.getByRole('main');
    await expect(main).toContainText('or log in for the private ones');
    await expect(main).toContainText(
        'It stops by itself when nobody is playing',
    );

    await page.goto('/login');
    await expect(
        page.getByText('Accounts are made by an admin.'),
    ).toContainText("You don't need one for the public servers.");
    await page.getByRole('link', { name: 'public servers' }).click();
    await expect(page).toHaveURL(/\/$/);
});
