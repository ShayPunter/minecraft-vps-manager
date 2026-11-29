import type { Page } from '@playwright/test';
import { expect, logIn, openSection, test } from './fixtures';

// Fallback locations (Shay, Nov 29): when Hetzner has no room for the type in a server's
// location, the start tries the ticked fallbacks in order. The fake provider has no room in
// a location whose name follows "full-" in the VPS name, so the slug "full-nbg1" makes
// Nuremberg full for this server only.

/** Starts need world storage (#5288): set it up when this spec runs alone. */
async function ensureWorldStorage(page: Page): Promise<void> {
    await page.goto('/admin/world-storage');
    const status = page.locator('[data-test="storage-status"]');
    await expect(status).toBeVisible();
    if (!(await status.textContent())?.includes('Not set up')) {
        return;
    }
    await page.getByLabel('Host', { exact: true }).fill('storage.example.com');
    await page.getByLabel('User').fill('minecraft');
    await page.getByLabel('Password', { exact: true }).fill('storage-pass');
    await page.locator('[data-test="save-storage"]').click();
    await expect(status).toContainText('Saved here');
}

test('a server whose location is full starts in its fallback', async ({
    page,
}) => {
    await logIn(page, 'fallback-admin@example.com');
    await ensureWorldStorage(page);

    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill('Full Nuremberg');
    await page.getByLabel('Slug').fill('full-nbg1');
    await page.getByLabel('Location').selectOption('nbg1');

    const fallbacks = page.locator('[data-test="fallback-locations"]');
    await expect(fallbacks.locator('legend')).toHaveText(
        'If Nuremberg, DE (nbg1) has no room, try',
    );
    // Its own location isn't offered.
    await expect(fallbacks.getByRole('checkbox')).toHaveCount(2);
    const falkenstein = fallbacks.getByRole('checkbox', {
        name: 'Falkenstein, DE (fsn1)',
    });
    const helsinki = fallbacks.getByRole('checkbox', {
        name: /^Helsinki, FI \(hel1\)/,
    });

    // Dedicated types aren't sold in Helsinki: that fallback can't be ticked.
    await page.getByLabel('Server type').selectOption('ccx23');
    await expect(helsinki).toBeDisabled();
    await expect(fallbacks).toContainText("(ccx23 isn't sold there)");
    await page.getByLabel('Server type').selectOption('cx33');
    await expect(helsinki).toBeEnabled();

    await falkenstein.check();
    await page.getByLabel('Software').selectOption('custom');
    await page.getByLabel('Java version').selectOption('17');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Full Nuremberg.')).toBeVisible();

    // Saved: the edit form shows the same choice.
    await page.goto('/admin/servers/full-nbg1/edit');
    await openSection(page, 'machine');
    await expect(falkenstein).toBeChecked();
    await expect(helsinki).not.toBeChecked();

    // Nuremberg has no room, so the VPS is made in Falkenstein, and the admin is told.
    await page.goto('/dashboard');
    const card = page.locator('[data-test="server-full-nbg1"]');
    await card.getByRole('button', { name: 'Start Full Nuremberg' }).click();
    await expect(card.locator('[data-test="server-status"]')).toHaveText(
        'Online',
        { timeout: 20_000 },
    );
    await expect(card.locator('[data-test="server-location-note"]')).toHaveText(
        'Running in fsn1: nbg1 had no room for cx33.',
    );

    await page.goto('/admin/servers');
    const row = page.locator('[data-test="server-row-full-nbg1"]');
    await row.getByRole('button', { name: 'Stop Full Nuremberg' }).click();
    await expect(row).toContainText('Stopped');
});
