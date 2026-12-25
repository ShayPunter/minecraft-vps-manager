import {
    confirmReplace,
    expect,
    logIn,
    openSection,
    test,
    uploadZip,
} from './fixtures';
import { zip } from './zip';

// Direct uploads to an S3 bucket (#6093). In e2e the part links are the app's own fake part
// endpoint (FakeS3PartController), and playwright.config.ts sets 5 MB parts, so an 11 MB zip
// goes up in three parts, three at a time. Its own admin (Fortify's login limit). It
// switches world storage to S3 and back to SFTP at the end, like admin-world-storage.spec.

test('an admin uploads a world straight to the S3 bucket in parts', async ({
    page,
}) => {
    await logIn(page, 'direct-admin@example.com');
    await page.goto('/admin/world-storage');
    await page.getByLabel('Type').selectOption('s3');
    await page
        .getByLabel('Endpoint')
        .fill('https://fsn1.your-objectstorage.com');
    await page.getByLabel('Region').fill('fsn1');
    await page.getByLabel('Bucket', { exact: true }).fill('mvm-worlds');
    await page.getByLabel('Access key').fill('AKIAE2EEXAMPLE');
    await page.getByLabel('Secret key', { exact: true }).fill('e2e-secret-key');
    await page.getByLabel('Folder prefix (optional)').fill('');
    await page.locator('[data-test="save-storage"]').click();
    await expect(page.locator('[data-test="storage-status"]')).toContainText(
        'Saved here',
    );

    // The CORS rule the bucket needs, with this site's origin.
    const cors = page.locator('[data-test="cors-rule"] pre');
    await expect(cors).toContainText('"ExposeHeaders": [\n      "ETag"');
    expect(
        JSON.parse((await cors.textContent()) ?? '')[0].AllowedOrigins,
    ).toEqual([new URL(page.url()).origin]);

    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill('Direct Upload');
    await page.getByLabel('Slug').fill('direct-upload');
    await page.getByLabel('Software').selectOption('custom');
    await page.getByLabel('Java version').selectOption('21');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Direct Upload.')).toBeVisible();

    await page.goto('/admin/servers/direct-upload/edit');
    await openSection(page, 'world');
    const direct = page.locator('[data-test="direct-upload"]');
    await expect(direct).toContainText('straight to the S3 bucket');

    // zip() only stores, so this is an 11 MB zip.
    const world = zip({
        'server.properties': 'motd=Direct\n',
        'world/region/r.0.0.mca': 'x'.repeat(11 * 1024 * 1024),
    });
    expect(world.length).toBeGreaterThan(10 * 1024 * 1024);

    const parts: string[] = [];
    page.on('request', (request) => {
        if (
            request.method() === 'PUT' &&
            request.url().includes('/_fake-s3/')
        ) {
            parts.push(request.url());
        }
    });

    await uploadZip(
        page,
        {
            name: 'big-world.zip',
            mimeType: 'application/zip',
            buffer: world,
        },
        direct,
    );
    await expect(
        page.getByText(
            /Uploaded .*-upload\.zip\. Direct Upload starts with it next time, and that start checks it\./,
        ),
    ).toBeVisible({ timeout: 30_000 });
    expect(parts).toHaveLength(3);

    const archives = page.locator('[data-test="archives"] li');
    await expect(archives).toHaveCount(1);
    await expect(archives.first()).toContainText('current');
    await expect(archives.first()).toContainText('uploaded by');
    await expect(
        archives.first().locator('[data-test="archive-unchecked"]'),
    ).toBeVisible();

    // Download streams it back byte for byte.
    const href = await archives
        .first()
        .getByRole('link', { name: /^Download / })
        .getAttribute('href');
    const download = await page.request.get(href ?? '');
    expect(Buffer.compare(await download.body(), world)).toBe(0);

    // A reload stops an upload, so the browser asks first (#6736). The app's own links don't.
    await page.route('**/_fake-s3/**', () => {});
    await uploadZip(
        page,
        { name: 'slow.zip', mimeType: 'application/zip', buffer: world },
        direct,
    );
    await confirmReplace(page);
    await expect(page.locator('[data-test="direct-progress"]')).toContainText(
        "Keep this page open until it's done",
    );
    const asked = page.waitForEvent('dialog');
    const reload = page.evaluate(() => window.location.reload());
    const question = await asked;
    expect(question.type()).toBe('beforeunload');
    await question.dismiss();
    await reload.catch(() => null);
    await page.locator('[data-test="cancel-direct-upload"]').click();
    await expect(direct.getByText('Upload cancelled.')).toBeVisible();
    await page.unroute('**/_fake-s3/**');

    // A file that isn't a zip is refused before anything is sent.
    await uploadZip(
        page,
        {
            name: 'notes.txt',
            mimeType: 'text/plain',
            buffer: Buffer.from('hi'),
        },
        direct,
    );
    await confirmReplace(page);
    await expect(
        direct.getByText('Upload a .zip or .tar.gz file.'),
    ).toBeVisible();

    // Back to SFTP, so the specs after this one start and stop with it.
    await page.goto('/admin/world-storage');
    await page.getByLabel('Type').selectOption('sftp');
    await page
        .getByLabel('Host', { exact: true })
        .fill('u123456.your-storagebox.de');
    await page.getByLabel('Port').fill('23');
    await page.getByLabel('User').fill('u123456-sub1');
    await page.getByLabel('Password', { exact: true }).fill('storage-pass-123');
    await page.getByLabel('Base folder').fill('minecraft-worlds');
    await page.locator('[data-test="save-storage"]').click();
    await expect(page.locator('[data-test="host-key"]')).toHaveText(/^SHA256:/);
});
