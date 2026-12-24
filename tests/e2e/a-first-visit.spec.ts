import { expect, logIn, test } from './fixtures';

// #6749: a new installation, before world storage and the first server. Named to run first:
// the other specs share this database and add both.

test('a new admin sees what to set up first', async ({ page }) => {
    await logIn(page, 'form-first-admin@example.com');
    const main = page.locator('main');
    await expect(main.getByText('No servers yet.')).toBeVisible();
    await expect(main.getByText('An admin adds them.')).toHaveCount(0);
    await main.getByRole('link', { name: 'New server' }).click();

    await expect(page).toHaveURL(/\/admin\/servers\/create$/);
    const problem = page.locator('[data-test="storage-problem"]');
    await expect(problem).toContainText('No server can start yet.');
    await expect(
        problem.getByRole('link', { name: 'Open World storage' }),
    ).toHaveAttribute('href', '/admin/world-storage');

    await page.goto('/admin/servers');
    const steps = page.locator('[data-test="first-steps"] li');
    await expect(steps).toHaveText([
        /World storage\s*\(needed: no server can start without it\)/,
        /Your first server/,
        /DNS and alerts \(optional/,
    ]);
});
