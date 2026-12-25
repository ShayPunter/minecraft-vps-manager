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

// The file manager never drops what someone typed or uploaded without asking (#6753, #6754):
// two admins on one file, and a server that starts and stops while a file is open.

const EDIT = '/admin/servers/two-desks/edit';

async function openFile(page: Page): Promise<void> {
    await page.goto('about:blank');
    await page.goto(`${EDIT}#manager`);
    const manager = page.locator('[data-test="file-manager"]');
    await manager.getByRole('button', { name: 'config', exact: true }).click();
    await manager
        .getByRole('button', { name: 'shop.yml', exact: true })
        .click();
    await expect(
        manager.getByRole('textbox', { name: 'config/shop.yml' }),
    ).toBeVisible();
}

async function pickFile(page: Page, contents: string): Promise<void> {
    const chooser = page.waitForEvent('filechooser');
    await page.locator('[data-test="upload-files"]').click();
    await (
        await chooser
    ).setFiles({
        name: 'shop.yml',
        mimeType: 'text/yaml',
        buffer: Buffer.from(contents),
    });
}

test('typed text survives another admin, a start and a stop', async ({
    page,
    browser,
}) => {
    test.setTimeout(120_000);
    await logIn(page, 'desk-admin@example.com');
    await ensureWorldStorage(page);
    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill('Two Desks');
    await page.getByLabel('Slug').fill('two-desks');
    await page.getByLabel('Software').selectOption('custom');
    await page.getByLabel('Java version').selectOption('21');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Two Desks.')).toBeVisible();
    await page.goto(EDIT);
    await uploadZip(page, {
        name: 'desks.zip',
        mimeType: 'application/zip',
        buffer: zip({
            'config/shop.yml': 'price: 1\n',
            'world/level.dat': 'level',
        }),
    });
    await expect(page.getByText(/Uploaded .*upload\.zip/)).toBeVisible();

    const context = await browser.newContext();
    const other = await context.newPage();
    await logIn(other, 'bureau-admin@example.com');

    // Both open the file; the other one saves first.
    await openFile(page);
    await openFile(other);
    const mine = page.getByRole('textbox', { name: 'config/shop.yml' });
    const theirs = other.getByRole('textbox', { name: 'config/shop.yml' });
    await theirs.fill('price: 2\n');
    await other.getByRole('button', { name: 'Save file' }).click();
    await expect(other.locator('[data-test="files-status"]')).toContainText(
        'Saved config/shop.yml',
    );
    await mine.fill('price: 3\n');
    await page.getByRole('button', { name: 'Save file' }).click();
    const conflict = page.locator('[data-test="file-conflict"]');
    await expect(conflict).toContainText('Bea Bureau changed this file at');
    await expect(mine).toHaveValue('price: 3\n');
    // Recorded in the page: the machine's own clipboard is left alone.
    await page.evaluate(() => {
        const copied: string[] = [];
        (window as unknown as { copied: string[] }).copied = copied;
        navigator.clipboard.writeText = async (text: string) => {
            copied.push(text);
        };
    });
    await conflict.getByRole('button', { name: 'Copy my text' }).click();
    await expect(
        conflict.getByRole('button', { name: 'Copied' }),
    ).toBeVisible();
    expect(
        await page.evaluate(
            () => (window as unknown as { copied: string[] }).copied,
        ),
    ).toEqual(['price: 3\n']);
    await conflict.getByRole('button', { name: 'Load theirs' }).click();
    await expect(mine).toHaveValue('price: 2\n');
    await expect(conflict).toHaveCount(0);

    // Again, and this time over theirs.
    await openFile(other);
    await theirs.fill('price: 4\n');
    await other.getByRole('button', { name: 'Save file' }).click();
    await expect(other.locator('[data-test="files-status"]')).toBeVisible();
    await mine.fill('price: 5\n');
    await page.getByRole('button', { name: 'Save file' }).click();
    await conflict.getByRole('button', { name: 'Overwrite' }).click();
    await expect(page.locator('[data-test="files-status"]')).toContainText(
        'Saved config/shop.yml',
    );
    const pending = page.locator('[data-test="pending-changes"]');
    await expect(pending.locator('[data-test="change-author"]')).toHaveText(
        /^by Dee Desk, \d/,
    );

    // The server starts while the file is open: the text goes to the running server.
    await openFile(page);
    await mine.fill('price: 6\n');
    await other.goto('/dashboard');
    const card = other.locator('[data-test="server-two-desks"]');
    await card.getByRole('button', { name: 'Start Two Desks' }).click();
    await expect(card).toContainText('Online', { timeout: 30_000 });
    const moved = page.locator('[data-test="file-moved"]');
    // Over the limit: only that is said, nothing about where the server is.
    await page.route('**/files/content', (route) =>
        route.fulfill({ json: { error: 'Too many tries. Wait a minute.' } }),
    );
    await page.getByRole('button', { name: 'Save file' }).click();
    await expect(page.locator('[data-test="files-error"]')).toHaveText(
        'Too many tries. Wait a minute.',
    );
    await expect(moved).toHaveCount(0);
    await page.unroute('**/files/content');
    await page.getByRole('button', { name: 'Save file' }).click();
    await expect(moved).toContainText('The server has started');
    await expect(page.locator('[data-test="files-error"]')).toHaveCount(0);
    await expect(mine).toHaveValue('price: 6\n');
    await expect(page.locator('[data-test="live-files"]')).toBeVisible();
    await moved
        .getByRole('button', { name: 'Save on the running server' })
        .click();
    await expect(page.locator('[data-test="files-status"]')).toHaveText(
        'Saved config/shop.yml on the server.',
    );

    // An upload over a live file asks, and Cancel leaves the file alone.
    const replace = page.locator('[data-test="replace-dialog"]');
    await pickFile(page, 'price: 7\n');
    await expect(replace).toContainText(
        'Replace shop.yml on the running server?',
    );
    await replace.getByRole('button', { name: 'Cancel' }).click();
    await page
        .locator('[data-test="files"]')
        .getByRole('button', { name: 'shop.yml', exact: true })
        .click();
    await expect(mine).toHaveValue('price: 6\n');
    await page.getByRole('button', { name: 'Close' }).click();
    await pickFile(page, 'price: 7\n');
    await replace.getByRole('button', { name: 'Replace' }).click();
    await expect(page.locator('[data-test="files-status"]')).toHaveText(
        'Uploaded shop.yml to the server.',
    );

    // It stops while the file is open: the saved world takes the text.
    await page
        .locator('[data-test="files"]')
        .getByRole('button', { name: 'shop.yml', exact: true })
        .click();
    await expect(mine).toHaveValue('price: 7\n');
    await mine.fill('price: 8\n');
    await card.getByRole('button', { name: 'Stop Two Desks' }).click();
    await expect(card).toContainText('Stopped', { timeout: 30_000 });
    await page.getByRole('button', { name: 'Save file' }).click();
    await expect(moved).toContainText('The server has stopped');
    await expect(page.locator('[data-test="live-files"]')).toHaveCount(0);
    await moved
        .getByRole('button', { name: 'Save to the saved world' })
        .click();
    await expect(page.locator('[data-test="files-status"]')).toContainText(
        'It goes in on the next start.',
    );

    // Stopped: an upload over a file asks nothing. Discarding does.
    await pickFile(page, 'price: 9\n');
    await expect(page.locator('[data-test="files-status"]')).toContainText(
        'Uploaded shop.yml. Goes in on the next start.',
    );
    await page.getByLabel('New folder').fill('extra');
    await page.getByRole('button', { name: 'Make folder' }).click();
    await expect(pending.locator('li')).toHaveCount(2);
    const discard = page.locator('[data-test="discard-dialog"]');
    await pending
        .getByRole('button', { name: 'Discard: Upload config/shop.yml' })
        .click();
    await discard.getByRole('button', { name: 'Keep it' }).click();
    await expect(pending.locator('li')).toHaveCount(2);
    await pending.getByRole('button', { name: 'Discard all' }).click();
    await expect(discard).toContainText('Discard all 2 changes?');
    await discard.getByRole('button', { name: 'Discard changes' }).click();
    await expect(page.locator('[data-test="files-status"]')).toHaveText(
        'Discarded 2 changes.',
    );
    await expect(pending).toHaveCount(0);

    // A waiting folder goes without a question.
    await page.getByLabel('New folder').fill('extra');
    await page.getByRole('button', { name: 'Make folder' }).click();
    await pending.getByRole('button', { name: /^Discard: New folder/ }).click();
    await expect(page.locator('[data-test="files-status"]')).toHaveText(
        'Discarded: New folder config/extra.',
    );

    await context.close();
    await openSection(page, 'general');
});
