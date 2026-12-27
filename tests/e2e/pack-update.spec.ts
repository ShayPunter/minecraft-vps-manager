import { expect, logIn, openSection, test } from './fixtures';
import { ensureWorldStorage, startAndStop } from './updates';

// Safe modpack updates (#7095). APP_ENV=e2e: the fake Modrinth (Cobble Pack 1.0.0 and 2.0.0),
// a fake VPS and a fake shell, so no pack is really installed (UpdateScriptTest runs the steps).

const oldPack = 'https://example.com/files/ServerFiles-8.6.zip';
const newPack = 'https://example.com/files/ServerFiles-8.7.zip';

test('a server pack is updated with a new link, keeps its world, and rolls back', async ({
    page,
}) => {
    test.slow();
    await logIn(page, 'pack-url-admin@example.com');
    await ensureWorldStorage(page);
    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill('Mod Realm');
    await page.getByLabel('Slug').fill('mod-realm');
    await page.getByLabel('Software').selectOption('pack_url');
    await page.getByLabel('Server pack URL').fill(oldPack);
    await page.getByLabel('Java version').selectOption('21');
    await page.getByLabel('I accept the Minecraft EULA').check();
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Mod Realm.')).toBeVisible();

    // Before its first start the form decides, and there's nothing to update.
    await page.goto('/admin/servers/mod-realm/edit');
    await openSection(page, 'software');
    const update = page.locator('[data-test="pack-update"]');
    await expect(update.locator('[data-test="update-no-world"]')).toBeVisible();
    await expect(page.getByLabel('Server pack URL')).toBeEnabled();

    await startAndStop(page, 'Mod Realm', 'mod-realm');
    await page.goto('/admin/servers/mod-realm/edit');
    await openSection(page, 'software');
    await expect(page.getByLabel('Server pack URL')).toBeDisabled();
    await expect(page.locator('[data-test="pack-hint"]')).toContainText(
        'Use Update below',
    );
    const current = update.locator('[data-test="update-current"]');
    await expect(current).toHaveText('On ServerFiles-8.6.zip.');
    await expect(
        update.locator('[data-test="pack-update-notes"]'),
    ).toContainText(
        "Blocks and items of a mod that isn't in the new pack disappear",
    );

    // The rest of the form still saves with the pack locked.
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Saved Mod Realm.')).toBeVisible();
    await page.goto('/admin/servers/mod-realm/edit');
    await openSection(page, 'software');

    // Wait for the next start, cancel, then do it now.
    const link = page.getByLabel('Link to the new server pack');
    await link.fill(newPack);
    await page.getByLabel('Java for the new pack').selectOption('25');
    await update.locator('[data-test="update-next"]').click();
    await expect(update.locator('[data-test="update-queued"]')).toHaveText(
        'The next start updates it to ServerFiles-8.7.zip.',
    );
    await update.locator('[data-test="cancel-update"]').click();
    await link.fill(newPack);
    await page.getByLabel('Java for the new pack').selectOption('25');
    await update.locator('[data-test="update-now"]').click();
    await expect(current).toHaveText('On ServerFiles-8.7.zip.', {
        timeout: 30_000,
    });
    await expect(update.locator('[data-test="update-last"]')).toContainText(
        'Last updated to ServerFiles-8.7.zip',
    );
    await expect(link).toHaveValue('');

    await update.locator('[data-test="rollback"]').click();
    await expect(
        page.getByRole('heading', { name: 'Go back to ServerFiles-8.6.zip?' }),
    ).toBeVisible();
    await page.locator('[data-test="confirm-rollback"]').click();
    await expect(current).toHaveText('On ServerFiles-8.6.zip.');
    await startAndStop(page, 'Mod Realm', 'mod-realm');
});

test('a Modrinth pack is updated to a newer version on its next start', async ({
    page,
}) => {
    test.slow();
    await logIn(page, 'pack-modrinth-admin@example.com');
    await ensureWorldStorage(page);
    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill('Cobble Realm');
    await page.getByLabel('Slug').fill('cobble-realm');
    await page.getByLabel('Software').selectOption('modrinth');
    await page.getByLabel('Modrinth modpack').fill('cobble');
    await page.locator('[data-test="modrinth-search"]').click();
    await page.getByRole('button', { name: 'Pick Cobble Pack' }).click();
    await page.getByLabel('Modpack version').selectOption('AAAAAAA1');
    await page.getByLabel('I accept the Minecraft EULA').check();
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Cobble Realm.')).toBeVisible();
    await startAndStop(page, 'Cobble Realm', 'cobble-realm');

    await page.goto('/admin/servers/cobble-realm/edit');
    await openSection(page, 'software');
    const update = page.locator('[data-test="pack-update"]');
    const current = update.locator('[data-test="update-current"]');
    await expect(current).toHaveText('On Cobble Pack 1.0.0.');
    await expect(page.getByLabel('Modrinth modpack')).toBeDisabled();
    await expect(update.getByLabel('Update to').locator('option')).toHaveText([
        '2.0.0 · Minecraft 26.3 (latest)',
    ]);
    await update.locator('[data-test="update-next"]').click();
    await expect(update.locator('[data-test="update-queued"]')).toHaveText(
        'The next start updates it to 2.0.0.',
    );

    await startAndStop(page, 'Cobble Realm', 'cobble-realm');
    await page.goto('/admin/servers/cobble-realm/edit');
    await openSection(page, 'software');
    await expect(current).toHaveText('On Cobble Pack 2.0.0.');
    await expect(update.locator('[data-test="update-none"]')).toHaveText(
        "That's the newest one.",
    );
});
