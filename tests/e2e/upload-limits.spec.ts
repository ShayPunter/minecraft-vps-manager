import {
    confirmReplace,
    expect,
    logIn,
    openSection,
    test,
    uploadZip,
} from './fixtures';
import { tarGz } from './tar';
import { zip } from './zip';

// The upload form never just does nothing (#6092 follow-up). Its one button opens the file
// picker and picking a file uploads it. In production Cloudflare cuts a request over 100 MB
// off mid-upload, which Inertia treats as a network error and shows nothing for. Here the
// browser limit is 1 MB (playwright.config.ts). Its own admin (Fortify's login limit).

test('the upload button picks a file, uploads it, and says why when it cannot', async ({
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
    await openSection(page, 'world');
    const posts: string[] = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && request.url().endsWith('/world')) {
            posts.push(request.url());
        }
    });
    const error = page.locator('[data-test="upload-error"]');
    await expect(page.getByText('Up to 1 MB.')).toBeVisible();
    await expect(page.locator('[data-test="upload-world"]')).toHaveText(
        'Choose a file and upload',
    );
    // ".gz", not ".tar.gz": macOS file dialogs only match the last extension, so a
    // ".tar.gz" entry greys every backup.tar.gz out.
    await expect(
        page.getByLabel('Upload a world or modpack (.zip or .tar.gz)'),
    ).toHaveAttribute('accept', /(^|,)\.gz(,|$)/);

    // Over the browser limit: refused before anything is sent.
    await uploadZip(page, {
        name: 'big.zip',
        mimeType: 'application/zip',
        buffer: zip({ 'world/region.mca': 'x'.repeat(1536 * 1024) }),
    });
    await expect(error).toHaveText(
        'That file is 1.5 MB, and uploads from the browser stop at 1 MB. Use "Import a big world" or "Import from a download link" below.',
    );
    expect(posts).toEqual([]);

    // The connection drops mid-upload, the way Cloudflare's cut-off looks to the browser.
    await page.route('**/admin/servers/upload-limits/world', (route) =>
        route.abort('connectionreset'),
    );
    await uploadZip(page, {
        name: 'small.zip',
        mimeType: 'application/zip',
        buffer: zip({ 'level.dat': 'level' }),
    });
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

    // One click and a pick: a small zip goes straight up, and the page stays on World.
    await uploadZip(page, {
        name: 'small.zip',
        mimeType: 'application/zip',
        buffer: zip({ 'level.dat': 'level' }),
    });
    await expect(
        page.getByText(
            /Uploaded .*-upload\.zip\. Upload Limits starts with it next time\./,
        ),
    ).toBeVisible();
    await expect(error).toBeHidden();
    await expect(page.locator('[data-test="archives"] li')).toHaveCount(1);
    await expect(
        page.locator('[data-test="server-sections"] [data-section="world"]'),
    ).toHaveAttribute('aria-current', 'page');

    // A .tar.gz goes up too, kept as one (the first stop saves a zip), and its
    // server.properties fills the form.
    await uploadZip(page, {
        name: 'old-host-backup.tar.gz',
        mimeType: 'application/gzip',
        buffer: tarGz({
            'Backup/server.properties': 'motd=From a tarball\n',
            'Backup/world/level.dat': 'level',
        }),
    });
    await confirmReplace(page);
    await expect(
        page.getByText(
            /Uploaded .*-upload\.tar\.gz\. Upload Limits starts with it next time\. The world from before is kept\./,
        ),
    ).toBeVisible();
    await expect(page.locator('[data-test="archives"] li')).toHaveCount(2);
    await expect(
        page.locator('[data-test="archives"] li').first(),
    ).toContainText('-upload.tar.gz');
    await page.goto('/admin/servers/upload-limits/edit');
    await openSection(page, 'properties');
    await expect(page.locator('[data-test="config-source"]')).toContainText(
        'Filled from the saved world.',
    );
    await expect(page.getByLabel('MOTD')).toHaveValue('From a tarball');
});
