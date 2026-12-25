import {
    expect,
    logIn,
    openSection,
    pressStop,
    test,
    uploadZip,
} from './fixtures';
import { zip } from './zip';

// The file manager (#6116): browse a stopped server's saved folder, change it, and find the
// changes in the world the next stop saves. Then the same on the running server (#6496). Its own admin (Fortify's 5 logins a minute).

test('an admin edits, uploads and deletes files, and a start and stop save them', async ({
    page,
}) => {
    await logIn(page, 'files-admin@example.com');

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
    await page.getByLabel('Name').fill('Filing Cabinet');
    await page.getByLabel('Slug').fill('filing-cabinet');
    await page.getByLabel('Software').selectOption('custom');
    await page.getByLabel('Java version').selectOption('21');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Filing Cabinet.')).toBeVisible();

    // Nothing saved yet: it says so.
    await page.goto('/admin/servers/filing-cabinet/edit#manager');
    const manager = page.locator('[data-test="file-manager"]');
    await expect(manager.locator('[data-test="files-error"]')).toContainText(
        'No saved world yet',
    );

    await uploadZip(page, {
        name: 'cabinet.zip',
        mimeType: 'application/zip',
        buffer: zip({
            'Pack/server.properties': 'motd=Cabinet\n',
            'Pack/config/shop.yml': 'price: 1\nname: Shop\n',
            'Pack/world/level.dat': 'level',
            'Pack/old-notes.txt': 'old',
        }),
    });
    await expect(page.getByText(/Uploaded .*upload\.zip/)).toBeVisible();

    await page.goto('/admin/servers/filing-cabinet/edit');
    await openSection(page, 'manager');
    const files = manager.locator('[data-test="files"] li');
    await expect(files).toHaveCount(4);
    await expect(files.nth(0)).toContainText('config');

    // Edit a text file.
    await manager.getByRole('button', { name: 'config', exact: true }).click();
    await manager
        .getByRole('button', { name: 'shop.yml', exact: true })
        .click();
    const text = manager.getByLabel('config/shop.yml');
    await expect(text).toHaveValue('price: 1\nname: Shop\n');
    await expect(
        manager.getByRole('button', { name: 'Save file' }),
    ).toBeDisabled();
    await text.fill('price: 25\nname: Shop\n');

    // Another section and back: what was typed is still there.
    await openSection(page, 'general');
    await openSection(page, 'manager');
    await expect(text).toHaveValue('price: 25\nname: Shop\n');
    await manager.getByRole('button', { name: 'Save file' }).click();
    await expect(manager.locator('[data-test="files-status"]')).toContainText(
        'Saved config/shop.yml',
    );
    await expect(files.filter({ hasText: 'shop.yml' })).toContainText(
        'changed',
    );

    // A new folder, and a file uploaded into it.
    await manager.getByRole('button', { name: 'Server folder' }).click();
    await expect(files).toHaveCount(4);
    await manager.getByLabel('New folder').fill('plugins');
    await manager.getByRole('button', { name: 'Make folder' }).click();
    await manager.getByRole('button', { name: 'plugins', exact: true }).click();
    await expect(manager.getByText('This folder is empty.')).toBeVisible();
    const chooser = page.waitForEvent('filechooser');
    await manager.locator('[data-test="upload-files"]').click();
    await (
        await chooser
    ).setFiles([
        {
            name: 'shop.jar',
            mimeType: 'application/java-archive',
            buffer: Buffer.from('PK jar'),
        },
        {
            name: 'warps.jar',
            mimeType: 'application/java-archive',
            buffer: Buffer.from('PK jar 2'),
        },
    ]);
    await expect(manager.locator('[data-test="files-status"]')).toContainText(
        'Uploaded 2 files',
    );
    await expect(files).toHaveCount(2);

    // Not text: it says so and stays in the folder.
    await manager
        .getByRole('button', { name: 'shop.jar', exact: true })
        .click();
    await expect(manager.locator('[data-test="files-error"]')).toContainText(
        "shop.jar isn't a text file",
    );

    // Delete two, and take one of them back.
    await manager.getByRole('button', { name: 'Server folder' }).click();
    await manager.getByRole('button', { name: 'Delete old-notes.txt' }).click();
    await expect(files.filter({ hasText: 'old-notes.txt' })).toHaveCount(0);
    await manager.getByRole('button', { name: 'Delete world' }).click();
    const pending = manager.locator('[data-test="pending-changes"]');
    await expect(pending.locator('li')).toHaveCount(6);
    await pending
        .getByRole('button', { name: 'Discard: Delete world' })
        .click();
    await expect(pending.locator('li')).toHaveCount(5);
    await expect(files.filter({ hasText: 'world' })).toHaveCount(1);

    // A file its own section writes over says so.
    await manager
        .getByRole('button', { name: 'server.properties', exact: true })
        .click();
    await expect(manager.locator('[data-test="file-note"]')).toContainText(
        'win over the same lines here',
    );
    await manager.getByRole('button', { name: 'Close' }).click();

    // They're still there after a reload, and the menu counts them.
    await openSection(page, 'general');
    await page.reload();
    await expect(page.locator('[data-section="manager"]')).toContainText('5');

    // Start: the changes are in this run and can't be touched.
    await page.goto('/dashboard');
    const card = page.locator('[data-test="server-filing-cabinet"]');
    await card.getByRole('button', { name: 'Start Filing Cabinet' }).click();
    await expect(card).toContainText('Online', { timeout: 30_000 });
    await page.goto('/admin/servers/filing-cabinet/edit#manager');
    const live = manager.locator('[data-test="live-files"]');
    await expect(live).toContainText("the running server's files");
    await expect(pending).toContainText('This run started with these changes');
    await expect(pending.getByRole('button', { name: /Discard/ })).toHaveCount(
        0,
    );

    // The running server's folder (#6496): a change is there at once.
    await manager.getByRole('button', { name: 'config', exact: true }).click();
    await manager
        .getByRole('button', { name: 'shop.yml', exact: true })
        .click();
    await expect(text).toHaveValue('price: 25\nname: Shop\n');
    await text.fill('price: 30\nname: Shop\n');
    await manager.getByRole('button', { name: 'Save file' }).click();
    await expect(manager.locator('[data-test="files-status"]')).toContainText(
        'Saved config/shop.yml on the server.',
    );
    await expect(live).toContainText('so it reads your changes');

    // World files Minecraft has open stay as they are.
    await manager.getByRole('button', { name: 'Server folder' }).click();
    await manager.getByRole('button', { name: 'world', exact: true }).click();
    await manager.getByRole('button', { name: 'Delete level.dat' }).click();
    const confirmDelete = page.locator('[data-test="delete-dialog"]');
    await confirmDelete
        .getByRole('button', { name: 'Delete', exact: true })
        .click();
    await expect(manager.locator('[data-test="files-error"]')).toContainText(
        'Minecraft is using',
    );

    // Deleting asks first, since it can't be taken back.
    await manager.getByRole('button', { name: 'Server folder' }).click();
    await manager.getByRole('button', { name: 'plugins', exact: true }).click();
    await expect(files).toHaveCount(2);
    await manager.getByRole('button', { name: 'Delete warps.jar' }).click();
    await confirmDelete.getByRole('button', { name: 'Cancel' }).click();
    await expect(confirmDelete).toHaveCount(0);
    await expect(files).toHaveCount(2);
    await manager.getByRole('button', { name: 'Delete warps.jar' }).click();
    await confirmDelete
        .getByRole('button', { name: 'Delete', exact: true })
        .click();
    await expect(files).toHaveCount(1);

    await live.getByRole('button', { name: 'Restart Minecraft' }).click();
    await page
        .locator('[data-test="restart-dialog"]')
        .getByRole('button', { name: 'Restart', exact: true })
        .click();
    await expect(manager.locator('[data-test="files-status"]')).toContainText(
        'Minecraft is restarting',
    );
    await expect(
        live.getByRole('button', { name: 'Restart Minecraft' }),
    ).toBeDisabled();

    await page.goto('/dashboard');
    await pressStop(card, 'Filing Cabinet');
    await expect(card).toContainText('Stopped', { timeout: 30_000 });

    // The world the stop saved has them, and nothing waits any more.
    await page.goto('/admin/servers/filing-cabinet/edit#manager');
    await expect(files.filter({ hasText: 'plugins' })).toHaveCount(1);
    await expect(pending).toHaveCount(0);
    await manager.getByRole('button', { name: 'config', exact: true }).click();
    await manager
        .getByRole('button', { name: 'shop.yml', exact: true })
        .click();
    await expect(text).toHaveValue('price: 30\nname: Shop\n');
});
