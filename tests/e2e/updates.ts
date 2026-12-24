import type { Locator, Page } from '@playwright/test';
import { expect, openSection } from './fixtures';

// What the version update (#6115) and software change (#6553) specs share.

/** Starts need world storage (#5288): set it up when this spec runs alone. */
export async function ensureWorldStorage(page: Page): Promise<void> {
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

export async function start(
    page: Page,
    name: string,
    slug: string,
): Promise<Locator> {
    await page.goto('/dashboard');
    const card = page.locator(`[data-test="server-${slug}"]`);
    await card
        .getByRole('button', { name: `Start ${name}`, exact: true })
        .click();

    return card.locator('[data-test="server-status"]');
}

export async function startAndStop(
    page: Page,
    name: string,
    slug: string,
): Promise<void> {
    const status = await start(page, name, slug);
    await expect(status).toHaveText('Online', { timeout: 20_000 });
    await page
        .locator(`[data-test="server-${slug}"]`)
        .getByRole('button', { name: `Stop ${name}`, exact: true })
        .click();
    await expect(status).toHaveText('Stopped', { timeout: 20_000 });
}

/** A Vanilla 1.21.11 server that ran once, so it has a saved world. */
export async function serverWithWorld(
    page: Page,
    name: string,
    slug: string,
): Promise<Locator> {
    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill(name);
    await page.getByLabel('Slug').fill(slug);
    await page.getByLabel('Minecraft version').selectOption('1.21.11');
    // A first start needs it (#6749).
    await page.getByLabel('I accept the Minecraft EULA').check();
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText(`Created ${name}.`)).toBeVisible();
    await startAndStop(page, name, slug);

    return openUpdate(page, slug);
}

export async function openUpdate(page: Page, slug: string): Promise<Locator> {
    await page.goto(`/admin/servers/${slug}/edit`);
    await openSection(page, 'software');

    return page.locator('[data-test="version-update"]');
}
