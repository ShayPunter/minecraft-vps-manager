import { mkdirSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect, logIn, openSection, test } from './fixtures';
import { zip } from './zip';

// Imports from a download link (#6094). In e2e the fetcher is FakeLinkFetcher:
// https://fake-links.invalid/<name> serves `.fake-links/<name>` from the fake world storage
// folder, and the queue is sync, so the import has finished when the page comes back.
// Its own admin (Fortify's login limit).

const STORAGE = join(tmpdir(), 'mvm-e2e', 'world-storage');

test('an admin imports a world from a download link', async ({ page }) => {
    await logIn(page, 'link-admin@example.com');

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
    await page.getByLabel('Name').fill('Link Import');
    await page.getByLabel('Slug').fill('link-import');
    await page.getByLabel('Software').selectOption('custom');
    await page.getByLabel('Java version').selectOption('21');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Link Import.')).toBeVisible();

    // What the old host's download link would serve.
    mkdirSync(join(STORAGE, '.fake-links'), { recursive: true });
    writeFileSync(
        join(STORAGE, '.fake-links', 'old-host-backup.zip'),
        zip({
            'server.properties': 'motd=From the old host\n',
            'world/level.dat': 'level',
        }),
    );

    await page.goto('/admin/servers/link-import/edit');
    await openSection(page, 'world');
    const section = page.locator('[data-test="world-link"]');
    const status = section.locator('[data-test="link-import-status"]');

    // A dead link fails and says why; nothing becomes the world.
    await section
        .getByLabel('Import from a download link')
        .fill('https://fake-links.invalid/missing.zip');
    await section.locator('[data-test="import-link"]').click();
    await expect(status).toHaveAttribute('data-state', 'failed');
    await expect(status).toContainText(
        'The import from fake-links.invalid failed: The link answered HTTP 404.',
    );
    await expect(page.locator('[data-test="no-archives"]')).toBeVisible();

    // A good one, with a signature in it that must not show up anywhere.
    await section
        .getByLabel('Import from a download link')
        .fill(
            'https://fake-links.invalid/old-host-backup.zip?X-Amz-Signature=e2e-signature',
        );
    await section.locator('[data-test="import-link"]').click();
    await expect(
        page.getByText(
            /Imported .*-link\.zip\. Link Import starts with it next time, and that start checks it\./,
        ),
    ).toBeVisible();
    await expect(status).toHaveAttribute('data-state', 'done');
    await expect(status).toContainText('from fake-links.invalid.');

    const archives = page.locator('[data-test="archives"] li');
    await expect(archives).toHaveCount(1);
    await expect(archives.first()).toContainText('current');
    await expect(archives.first()).toContainText('imported by');
    await expect(
        archives.first().locator('[data-test="archive-unchecked"]'),
    ).toBeVisible();
    await expect(section.getByLabel('Import from a download link')).toHaveValue(
        '',
    );

    await page.reload();
    expect(await page.content()).not.toContain('e2e-signature');
});
