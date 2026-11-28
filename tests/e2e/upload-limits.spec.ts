import { expect, logIn, test } from './fixtures';
import { zip } from './zip';

// The upload form never just does nothing (#6092 follow-up). In production Cloudflare cuts a
// request over 100 MB off mid-upload, which Inertia treats as a network error and shows
// nothing for. Here the browser limit is 1 MB (playwright.config.ts). Its own admin
// (Fortify's login limit).

test('the upload form says why it did not upload', async ({
    page,
    consoleErrors,
}) => {
    await logIn(page, 'upload-admin@example.com');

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
    await page.getByLabel('Name').fill('Upload Limits');
    await page.getByLabel('Slug').fill('upload-limits');
    await page.getByLabel('Software').selectOption('custom');
    await page.getByLabel('Java version').selectOption('21');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Upload Limits.')).toBeVisible();

    await page.goto('/admin/servers/upload-limits/edit');
    const posts: string[] = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && request.url().endsWith('/world')) {
            posts.push(request.url());
        }
    });
    const error = page.locator('[data-test="upload-error"]');
    const upload = page.locator('[data-test="upload-world"]');
    await expect(page.getByText('Up to 1 MB.')).toBeVisible();

    // No file picked.
    await upload.click();
    await expect(error).toHaveText('Choose a .zip file first.');

    // Over the browser limit: refused before anything is sent.
    await page.getByLabel('Upload a world or modpack (.zip)').setInputFiles({
        name: 'big.zip',
        mimeType: 'application/zip',
        buffer: zip({ 'world/region.mca': 'x'.repeat(1536 * 1024) }),
    });
    await upload.click();
    await expect(error).toHaveText(
        'That zip is 1.5 MB, and uploads from the browser stop at 1 MB. Use "Import a big world" or "Import from a download link" below.',
    );
    expect(posts).toEqual([]);

    // The connection drops mid-upload, the way Cloudflare's cut-off looks to the browser.
    await page.route('**/admin/servers/upload-limits/world', (route) =>
        route.abort('connectionreset'),
    );
    await page.getByLabel('Upload a world or modpack (.zip)').setInputFiles({
        name: 'small.zip',
        mimeType: 'application/zip',
        buffer: zip({ 'level.dat': 'level' }),
    });
    await upload.click();
    await expect(error).toHaveText(
        'The upload didn\'t reach the app (the connection dropped or the file was too big). Use "Import a big world" or "Import from a download link" below.',
    );
    await page.unroute('**/admin/servers/upload-limits/world');
    // Chrome logs the reset itself (so does a real cut-off): the one console error expected.
    const reset = consoleErrors.findIndex((e) =>
        e.includes('net::ERR_CONNECTION_RESET'),
    );
    expect(reset).toBeGreaterThanOrEqual(0);
    consoleErrors.splice(reset, 1);

    // A small zip still goes through.
    await upload.click();
    await expect(
        page.getByText(
            /Uploaded .*-upload\.zip\. Upload Limits starts with it next time\./,
        ),
    ).toBeVisible();
    await expect(error).toBeHidden();
});
