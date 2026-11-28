import { mkdirSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect, logIn, openSection, test } from './fixtures';
import { zip } from './zip';

// Imports (#6092): a zip too big for the browser is copied into `<slug>/import/` on world
// storage by hand, then picked on the server page. Here world storage is the local folder
// from playwright.config.ts, so the spec drops the files there itself. Its own admin
// (Fortify's 5 logins a minute per email).

const STORAGE = join(tmpdir(), 'mvm-e2e', 'world-storage');

test('an admin imports a zip from the storage folder and its first start checks it', async ({
    page,
}) => {
    await logIn(page, 'import-admin@example.com');

    await page.goto('/admin/world-storage');
    const storage = page.locator('[data-test="storage-status"]');
    await expect(storage).toBeVisible();
    if ((await storage.textContent())?.includes('Not set up')) {
        await page
            .getByLabel('Host', { exact: true })
            .fill('storage.example.com');
        await page.getByLabel('User').fill('minecraft');
        await page.getByLabel('Password', { exact: true }).fill('storage-pass');
        await page.locator('[data-test="save-storage"]').click();
        await expect(storage).toContainText('Saved here');
    }

    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill('Big Import');
    await page.getByLabel('Slug').fill('big-import');
    await page.getByLabel('Software').selectOption('custom');
    await page.getByLabel('Java version').selectOption('21');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Big Import.')).toBeVisible();

    // What the admin would have copied there with sftp or rsync.
    const folder = join(STORAGE, 'big-import', 'import');
    mkdirSync(folder, { recursive: true });
    writeFileSync(
        join(folder, 'big-world.zip'),
        zip({
            'Big/server.properties': 'motd=Imported MOTD\nlevel-seed=7\n',
            'Big/world/level.dat': 'level',
        }),
    );
    writeFileSync(join(folder, 'needs rename.zip'), zip({ 'a.txt': 'a' }));

    await page.goto('/admin/servers/big-import/edit');
    await openSection(page, 'world');
    const section = page.locator('[data-test="world-import"]');
    await expect(section.locator('[data-test="imports"]')).toHaveCount(0);
    await section.locator('[data-test="look-for-imports"]').click();

    await expect(section.locator('[data-test="import-folder"]')).toContainText(
        'big-import/import/',
    );
    const files = section.locator('[data-test="imports"] li');
    await expect(files).toHaveCount(2);
    await expect(files.filter({ hasText: 'needs rename.zip' })).toContainText(
        'Rename it to letters, digits, dots, dashes and underscores first.',
    );
    await expect(
        section.getByRole('button', { name: 'Use needs rename.zip' }),
    ).toHaveCount(0);

    await section.getByRole('button', { name: 'Use big-world.zip' }).click();
    await expect(
        page.getByText(
            'Imported big-world.zip. Big Import starts with it next time, and that start checks it.',
        ),
    ).toBeVisible();
    const archives = page.locator('[data-test="archives"] li');
    await expect(archives).toHaveCount(1);
    await expect(archives.first()).toContainText('current');
    await expect(archives.first()).toContainText('imported by');
    await expect(
        archives.first().locator('[data-test="archive-unchecked"]'),
    ).toBeVisible();

    // The first start downloads it on the (fake) VPS, which reports its hash and files.
    await page.goto('/dashboard');
    const card = page.locator('[data-test="server-big-import"]');
    await card.getByRole('button', { name: 'Start Big Import' }).click();
    await expect(card.locator('[data-test="server-status"]')).toHaveText(
        'Online',
        { timeout: 20_000 },
    );

    await page.goto('/admin/servers/big-import/edit');
    await openSection(page, 'world');
    await expect(
        page.locator('[data-test="archives"] li').first(),
    ).toContainText('big-world.zip');
    await expect(page.locator('[data-test="archive-unchecked"]')).toHaveCount(
        0,
    );
    await openSection(page, 'properties');
    await expect(page.locator('[data-test="config-source"]')).toContainText(
        'Filled from the saved world.',
    );
    await expect(page.getByLabel('MOTD')).toHaveValue('Imported MOTD');

    // Stop it again, so the next specs aren't held back by the running-server cap.
    await page.goto('/dashboard');
    await card.getByRole('button', { name: 'Stop Big Import' }).click();
    await expect(card.locator('[data-test="server-status"]')).toHaveText(
        'Stopped',
    );
});
