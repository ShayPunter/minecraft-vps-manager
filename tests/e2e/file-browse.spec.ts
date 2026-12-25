import { readFileSync } from 'node:fs';
import type { Page } from '@playwright/test';
import {
    ensureWorldStorage,
    expect,
    logIn,
    openSection,
    test,
    uploadZip,
} from './fixtures';
import { zip } from './zip';

// Finding your way in the file manager (#6765): any file can be downloaded, the folder is in the
// address, long folders have a filter, and Ctrl+S saves.

async function saved(
    page: Page,
    click: () => Promise<void>,
): Promise<{ name: string; contents: string }> {
    const saving = page.waitForEvent('download');
    await click();
    const file = await saving;

    return {
        name: file.suggestedFilename(),
        contents: readFileSync(await file.path(), 'utf8'),
    };
}

test('files download, and Back and reload keep the folder', async ({
    page,
}) => {
    await logIn(page, 'shelf-admin@example.com');
    await ensureWorldStorage(page);
    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill('Long Shelf');
    await page.getByLabel('Slug').fill('long-shelf');
    await page.getByLabel('Software').selectOption('custom');
    await page.getByLabel('Java version').selectOption('21');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Long Shelf.')).toBeVisible();
    await page.goto('/admin/servers/long-shelf/edit');
    await uploadZip(page, {
        name: 'shelf.zip',
        mimeType: 'application/zip',
        buffer: zip({
            'server.properties': 'motd=Shelf\n',
            'world/level.dat': 'level',
            ...Object.fromEntries(
                Array.from({ length: 30 }, (_, i) => [
                    `my config/part ${i + 1}.yml`,
                    `part: ${i + 1}\n`,
                ]),
            ),
        }),
    });
    await expect(page.getByText(/Uploaded .*upload\.zip/)).toBeVisible();

    // Typed in the settings form, to see that Back leaves it alone.
    await openSection(page, 'general');
    const name = page.getByLabel('Name', { exact: true });
    await name.fill('Longer Shelf');
    await openSection(page, 'manager');
    const files = page.locator('[data-test="files"]');
    const rows = files.locator('li');
    await expect(rows).toHaveCount(3);
    await expect(page.locator('[data-test="files-filter"]')).toHaveCount(0);

    // Not text: the message offers the download.
    await files.getByRole('button', { name: 'world', exact: true }).click();
    await files.getByRole('button', { name: 'level.dat', exact: true }).click();
    await expect(page.locator('[data-test="files-error"]')).toContainText(
        "level.dat isn't a text file",
    );
    expect(
        await saved(page, () =>
            page.locator('[data-test="download-unopened"]').click(),
        ),
    ).toEqual({ name: 'level.dat', contents: 'level' });
    await expect(page.locator('[data-test="files-error"]')).toHaveCount(0);

    await page
        .locator('[data-test="file-crumbs"]')
        .getByRole('button', { name: 'Server folder' })
        .click();
    await expect(rows).toHaveCount(3);
    await files.getByRole('button', { name: 'my config', exact: true }).click();
    await expect(rows).toHaveCount(30);
    await expect(page).toHaveURL(/#manager\/my%20config$/);

    // The filter counts, and is gone in the next folder.
    const filter = page.locator('[data-test="files-filter"]');
    await filter.fill('PART 1');
    await expect(rows).toHaveCount(11);
    await expect(page.locator('[data-test="files-count"]')).toHaveText(
        '11 of 30',
    );
    await filter.fill('nothing');
    await expect(
        page.getByText('Nothing here has that in its name.'),
    ).toBeVisible();
    await filter.fill('part 12');
    expect(
        await saved(page, () =>
            files.getByRole('button', { name: 'Download part 12.yml' }).click(),
        ),
    ).toEqual({ name: 'part 12.yml', contents: 'part: 12\n' });

    // Ctrl+S (Cmd+S on a Mac) saves, once there is something to save.
    await files
        .getByRole('button', { name: 'part 12.yml', exact: true })
        .click();
    const text = page.getByRole('textbox', { name: 'my config/part 12.yml' });
    await text.press('ControlOrMeta+s');
    await expect(text).toBeVisible();
    await text.fill('part: twelve\n');
    await text.press('ControlOrMeta+s');
    await expect(page.locator('[data-test="files-status"]')).toContainText(
        'Saved my config/part 12.yml',
    );

    // Back goes up through the folders, Forward down again, and the form keeps what was typed.
    await page.goBack();
    await expect(rows).toHaveCount(3);
    await expect(page).toHaveURL(/#manager$/);
    await page.goBack();
    await expect(rows).toHaveCount(1);
    await expect(page).toHaveURL(/#manager\/world$/);
    await page.goForward();
    await page.goForward();
    await expect(rows).toHaveCount(30);
    await openSection(page, 'general');
    await expect(name).toHaveValue('Longer Shelf');
    await openSection(page, 'manager');
    await expect(page).toHaveURL(/#manager\/my%20config$/);

    // Reload: the same folder. One that isn't there any more: the top one, and it says so.
    await page.reload();
    await expect(rows).toHaveCount(30);
    await page.goto('about:blank');
    await page.goto('/admin/servers/long-shelf/edit#manager/gone');
    await expect(page.locator('[data-test="files-error"]')).toHaveText(
        "There's no folder gone.",
    );
    await expect(rows).toHaveCount(3);
    await expect(page).toHaveURL(/#manager$/);

    // From another page, Back returns to the folder.
    await files.getByRole('button', { name: 'world', exact: true }).click();
    await expect(rows).toHaveCount(1);
    await page.getByRole('link', { name: 'Log', exact: true }).click();
    await expect(page).toHaveURL(/\/log$/);
    await page.goBack();
    await expect(page).toHaveURL(/#manager\/world$/);
    await expect(rows).toHaveCount(1);
});
