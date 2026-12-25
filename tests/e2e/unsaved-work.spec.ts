import type { Locator, Page } from '@playwright/test';
import {
    confirmReplace,
    ensureWorldStorage,
    expect,
    logIn,
    openSection,
    test,
    uploadZip,
} from './fixtures';
import { zip } from './zip';

// Leaving never drops typed text, settings or an upload without a question (#6736), whichever
// way: the menu, Log, Cancel, Back, Forward, a reload, and the settings' own Save.

const EDIT = /\/admin\/servers\/half-typed\/edit/;

/** The app's own question, for everything but a reload. */
async function asks(page: Page, lost: string | RegExp): Promise<Locator> {
    const dialog = page.locator('[data-test="leave-dialog"]');
    await expect(dialog).toContainText(lost);
    await expect(page).toHaveURL(EDIT);

    return dialog;
}

async function stay(page: Page, lost: string | RegExp): Promise<void> {
    const dialog = await asks(page, lost);
    await dialog.getByRole('button', { name: 'Stay' }).click();
    await expect(dialog).toHaveCount(0);
    await expect(page).toHaveURL(EDIT);
}

async function leave(page: Page, lost: string | RegExp): Promise<void> {
    const dialog = await asks(page, lost);
    await dialog.getByRole('button', { name: 'Leave' }).click();
    await expect(page).not.toHaveURL(EDIT);
    await expect(dialog).toHaveCount(0);
}

/** A reload, answered with "stay": the browser's own question. */
async function reloadAsks(page: Page): Promise<void> {
    const asked = page.waitForEvent('dialog');
    const reload = page.evaluate(() => window.location.reload());
    const dialog = await asked;
    expect(dialog.type()).toBe('beforeunload');
    await dialog.dismiss();
    await reload.catch(() => null);
}

/** Through the app's own links, so there's a page to go back to. */
async function toEdit(page: Page): Promise<void> {
    await page.goto('/dashboard');
    await page.getByRole('link', { name: 'Servers', exact: true }).click();
    await page
        .locator('[data-test="server-row-half-typed"]')
        .getByRole('link', { name: /Edit/ })
        .click();
    await expect(page).toHaveURL(EDIT);
}

test('every way out asks first, and says nothing when nothing is lost', async ({
    page,
}) => {
    test.setTimeout(120_000);
    await logIn(page, 'unsaved-admin@example.com');
    await ensureWorldStorage(page);
    await page.goto('/admin/servers/create');
    const menu = page.locator('[data-test="server-sections"]');
    const sidebar = (name: string): Locator =>
        page.getByRole('link', { name, exact: true }).first();

    // A new server: half of it typed.
    await expect(page.locator('[data-test="form-unsaved"]')).toHaveCount(0);
    await page.getByLabel('Name').fill('Half Typed');
    await expect(page.locator('[data-test="form-unsaved"]')).toBeVisible();
    await page.getByRole('link', { name: 'Cancel' }).click();
    const dialog = page.locator('[data-test="leave-dialog"]');
    await expect(dialog).toContainText("The new server isn't created yet.");
    await dialog.getByRole('button', { name: 'Stay' }).click();
    await page.getByLabel('Slug').fill('half-typed');
    await page.getByLabel('Software').selectOption('custom');
    await page.getByLabel('Java version').selectOption('21');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Half Typed.')).toBeVisible();

    // The settings.
    await toEdit(page);
    const name = page.getByLabel('Name', { exact: true });
    const unsaved = page.locator('[data-test="form-unsaved"]');
    const settings = "Your changes to Half Typed's settings aren't saved.";
    await name.fill('Half Typed 2');
    await expect(unsaved).toHaveText('Unsaved changes');
    await sidebar('Users').click();
    await stay(page, settings);
    await menu.getByRole('link', { name: 'Log' }).click();
    await stay(page, settings);
    await page.getByRole('link', { name: 'Cancel' }).click();
    await stay(page, settings);
    await page.goBack();
    await stay(page, settings);
    await page.locator('[data-test="sidebar-menu-button"]').click();
    await page.locator('[data-test="logout-button"]').click();
    await stay(page, settings);
    await reloadAsks(page);
    await expect(name).toHaveValue('Half Typed 2');

    // Put back as it was: nothing to lose, so nothing is asked.
    await name.fill('Half Typed');
    await expect(unsaved).toHaveCount(0);
    await menu.getByRole('link', { name: 'Log' }).click();
    await expect(page).toHaveURL(/\/log$/);

    // Leaving anyway does what was asked for: a link, and Back.
    await toEdit(page);
    await name.fill('Half Typed 3');
    await sidebar('Users').click();
    await leave(page, settings);
    await expect(page).toHaveURL(/\/admin\/users$/);
    await toEdit(page);
    await name.fill('Half Typed 3');
    await page.goBack();
    await leave(page, settings);
    await expect(page).toHaveURL(/\/admin\/servers$/);

    // Saving asks nothing, and goes to the list as before.
    await toEdit(page);
    await name.fill('Half Typed 4');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Saved Half Typed 4.')).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/servers$/);

    // A world, so there are files.
    await toEdit(page);
    await uploadZip(page, {
        name: 'half.zip',
        mimeType: 'application/zip',
        buffer: zip({
            'config/shop.yml': 'price: 1\n',
            'world/level.dat': 'l',
        }),
    });
    await expect(page.getByText(/Uploaded .*upload\.zip/)).toBeVisible();

    // Text in the file editor.
    await toEdit(page);
    await openSection(page, 'manager');
    const files = page.locator('[data-test="files"]');
    await files.getByRole('button', { name: 'config', exact: true }).click();
    await files.getByRole('button', { name: 'shop.yml', exact: true }).click();
    const text = page.getByRole('textbox', { name: 'config/shop.yml' });
    await expect(page.locator('[data-test="file-unsaved"]')).toHaveCount(0);
    await text.fill('price: 2\n');
    await expect(page.locator('[data-test="file-unsaved"]')).toBeVisible();
    const file = "Your text in config/shop.yml isn't saved.";
    await sidebar('Users').click();
    await stay(page, file);
    await menu.getByRole('link', { name: 'Log' }).click();
    await stay(page, file);
    await reloadAsks(page);
    // Back within the page only changes the folder behind the editor; one more leaves.
    await page.goBack();
    await expect(text).toHaveValue('price: 2\n');
    await page.goBack();
    await stay(page, file);
    await expect(text).toHaveValue('price: 2\n');

    // The settings' Save keeps it open, on this page.
    await openSection(page, 'general');
    await name.fill('Half Typed 5');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Saved Half Typed 5.')).toBeVisible();
    await expect(page).toHaveURL(EDIT);
    await expect(unsaved).toHaveCount(0);
    await openSection(page, 'manager');
    await expect(text).toHaveValue('price: 2\n');
    await page.getByRole('button', { name: 'Save file' }).click();
    await expect(page.locator('[data-test="files-status"]')).toContainText(
        'Saved config/shop.yml',
    );
    await sidebar('Users').click();
    await expect(page).toHaveURL(/\/admin\/users$/);
});

test('a running upload is not stopped without a question', async ({ page }) => {
    await logIn(page, 'unsaved-admin@example.com');
    await page.goto('/admin/servers');
    await page
        .locator('[data-test="server-row-half-typed"]')
        .getByRole('link', { name: /Edit/ })
        .click();
    // Never answered: the upload goes on for as long as the test wants.
    await page.route('**/admin/servers/half-typed/world', () => {});
    const world = {
        name: 'slow.zip',
        mimeType: 'application/zip',
        buffer: zip({ 'world/level.dat': 'slow' }),
    };
    await uploadZip(page, world);
    await confirmReplace(page);
    const progress = page.locator('[data-test="upload-progress"]');
    await expect(progress).toContainText("Keep this page open until it's done");
    await expect(progress).toContainText(/\d+%/);

    const lost = 'slow.zip is still uploading, and this stops it.';
    await page.getByRole('link', { name: 'Users', exact: true }).click();
    await stay(page, lost);
    await reloadAsks(page);
    // Saving the settings would stop it too: Inertia runs one request at a time.
    await openSection(page, 'general');
    await page.locator('[data-test="save-server"]').click();
    await stay(page, lost);
    await openSection(page, 'world');
    await expect(progress).toBeVisible();

    await page.locator('[data-test="cancel-upload"]').click();
    await expect(page.locator('[data-test="upload-error"]')).toHaveText(
        'Upload cancelled.',
    );
    await expect(progress).toHaveCount(0);
    await uploadZip(page, world);
    await confirmReplace(page);
    await expect(progress).toBeVisible();
    await page.getByRole('link', { name: 'Users', exact: true }).click();
    await leave(page, lost);
});
