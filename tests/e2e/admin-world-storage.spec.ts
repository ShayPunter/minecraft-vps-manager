import {
    expect,
    logIn,
    openSection,
    pressStop,
    test,
    uploadZip,
} from './fixtures';
import { zip } from './zip';

// World storage (#5288). APP_ENV=e2e: the "storage server" is a local folder and the
// connection test never opens a connection; the host "unreachable.invalid" fails it.
// The fake VPS's save.sh writes a small zip there (FakeRemoteShell).
// Signs in as its own admin (Fortify's 5 logins a minute per email).
// Named to run first: it checks the "Not set up" state, and servers.spec needs storage set
// (it sets it up itself when run alone).

test('an admin sets up world storage, uploads a world and downloads it again', async ({
    page,
}) => {
    await logIn(page, 'storage-admin@example.com');
    await page
        .getByRole('link', { name: 'World storage', exact: true })
        .click();
    await expect(page).toHaveURL(/\/admin\/world-storage$/);

    const status = page.locator('[data-test="storage-status"]');
    await expect(status).toContainText('Not set up');
    await expect(page.locator('[data-test="storage-problem"]')).toContainText(
        "World storage isn't set up yet",
    );

    // Port follows the type while it's a default.
    await expect(page.getByLabel('Port')).toHaveValue('22');
    await page.getByLabel('Type').selectOption('ftp');
    await expect(page.getByLabel('Port')).toHaveValue('21');
    await expect(page.getByLabel('Use TLS (FTPS)')).toBeChecked();
    await page.getByLabel('Use TLS (FTPS)').uncheck();
    await expect(page.locator('[data-test="plain-ftp-warning"]')).toBeVisible();
    await page.getByLabel('Type').selectOption('sftp');
    await expect(page.getByLabel('Port')).toHaveValue('22');

    // A failed test says why and saves nothing.
    await page.getByLabel('Host', { exact: true }).fill('unreachable.invalid');
    await page.getByLabel('Port').fill('23');
    await page.getByLabel('User').fill('u123456-sub1');
    await page.getByLabel('Password', { exact: true }).fill('storage-pass-123');
    await page.locator('[data-test="test-storage"]').click();
    await expect(page.locator('[data-test="test-result"]')).toContainText(
        "Couldn't connect to unreachable.invalid:23",
    );
    // It stays (a toast is gone after 4 s) until a field changes (#6752).
    await page.waitForTimeout(5000);
    await expect(page.locator('[data-test="test-result"]')).toContainText(
        "Couldn't connect",
    );
    await page.getByLabel('Host', { exact: true }).fill('storage.example.com');
    await expect(page.locator('[data-test="test-result"]')).toBeHidden();
    await page.route('**/admin/world-storage/test', async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 500));
        await route.continue();
    });
    await page.locator('[data-test="test-storage"]').click();
    await expect(page.locator('[data-test="test-storage"]')).toHaveText(
        'Testing…',
    );
    await expect(page.locator('[data-test="test-result"]')).toContainText(
        'Connected, and the base folder is writable.',
    );
    await page.unroute('**/admin/world-storage/test');
    await expect(status).toContainText('Not set up');

    // A refused sign-in says so, with what to check on a Storage Box (#5348).
    await page
        .getByLabel('Host', { exact: true })
        .fill('u123456.your-storagebox.de');
    await page.getByLabel('Port').fill('22');
    await page.getByLabel('Password', { exact: true }).fill('wrong-password');
    await page.locator('[data-test="save-storage"]').click();
    await expect(
        page.getByText(
            'Not saved. Reached u123456.your-storagebox.de:22, but it refused to sign in user "u123456-sub1" with that password.',
        ),
    ).toBeVisible();
    await expect(
        page.getByText('"External reachability" must be on'),
    ).toBeVisible();
    await page.getByLabel('Password', { exact: true }).fill('wrong-again');
    await expect(page.locator('[data-test="connection-error"]')).toBeHidden();
    await expect(status).toContainText('Not set up');
    await page.getByLabel('Port').fill('23');

    // Test and save pins the host key.
    await page
        .getByLabel('Host', { exact: true })
        .fill('u123456.your-storagebox.de');
    await page.getByLabel('Password', { exact: true }).fill('storage-pass-123');
    await page.locator('[data-test="save-storage"]').click();
    await expect(
        page.getByText('Saved. Connected, and the base folder is writable.'),
    ).toBeVisible();
    await expect(status).toContainText('Saved here');
    await expect(status).toContainText(
        'Ready: starts and stops use these settings.',
    );
    await expect(page.locator('[data-test="host-key"]')).toHaveText(/^SHA256:/);

    // The password never comes back to the browser.
    await page.reload();
    await expect(page.getByLabel('Password', { exact: true })).toHaveValue('');
    await expect(page.getByLabel('Password', { exact: true })).toHaveAttribute(
        'placeholder',
        'Saved: leave empty to keep it',
    );
    expect(await page.content()).not.toContain('storage-pass-123');

    // Nor does it go to another server (#7198): it has to be entered again.
    const again = page.locator('[data-test="enter-again"]');
    await expect(again).toHaveCount(0);
    await page.getByLabel('Host', { exact: true }).fill('other.example.com');
    await expect(again).toContainText('enter the password or private key');
    await expect(page.getByLabel('Password', { exact: true })).toHaveAttribute(
        'placeholder',
        '',
    );
    await expect(page.getByLabel(/^Remove the saved/)).toHaveCount(0);
    await page.locator('[data-test="test-storage"]').click();
    await expect(
        page.getByText('The saved one only goes where it was saved for.', {
            exact: false,
        }),
    ).toHaveCount(2);
    await expect(page.locator('[data-test="test-result"]')).toBeHidden();
    await page
        .getByLabel('Host', { exact: true })
        .fill('u123456.your-storagebox.de');
    await expect(again).toHaveCount(0);
    await page.locator('[data-test="test-storage"]').click();
    await expect(page.locator('[data-test="test-result"]')).toContainText(
        'Connected, and the base folder is writable.',
    );

    // A server to give a world to.
    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill('Storage Test');
    await page.getByLabel('Slug').fill('storage-test');
    await page.getByLabel('Software').selectOption('custom');
    await page.getByLabel('Java version').selectOption('21');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Storage Test.')).toBeVisible();
    await page.getByRole('link', { name: 'Edit Storage Test' }).click();
    await openSection(page, 'world');
    await expect(page.locator('[data-test="no-archives"]')).toBeVisible();

    // A zip that would unpack outside the server folder is refused.
    await uploadZip(page, {
        name: 'evil.zip',
        mimeType: 'application/zip',
        buffer: zip({ 'ok.txt': 'fine', '../../etc/cron.d/x': 'bad' }),
    });
    await expect(
        page.getByText(
            'The zip has an entry that would unpack outside the server folder',
        ),
    ).toBeVisible();
    await expect(page.locator('[data-test="no-archives"]')).toBeVisible();

    // A good one becomes the current world.
    const world = zip({
        'server.properties': 'motd=Storage Test',
        'world/level.dat': 'pretend level data',
    });
    await uploadZip(page, {
        name: 'world.zip',
        mimeType: 'application/zip',
        buffer: world,
    });
    await expect(
        page.getByText(
            /Uploaded .*-upload\.zip\. Storage Test starts with it next time\./,
        ),
    ).toBeVisible();
    const archives = page.locator('[data-test="archives"] li');
    await expect(archives).toHaveCount(1);
    await expect(archives.first()).toContainText('current');
    await expect(archives.first()).toContainText('uploaded by Sam Storage');

    // Download streams it back byte for byte.
    const href = await archives
        .first()
        .getByRole('link', { name: /^Download / })
        .getAttribute('href');
    expect(href).toMatch(/\/admin\/servers\/storage-test\/world\/\d+$/);
    const download = await page.request.get(href!);
    expect(download.status()).toBe(200);
    expect(download.headers()['content-disposition']).toContain('-upload.zip');
    expect(Buffer.compare(await download.body(), world)).toBe(0);

    // A start puts that world on the VPS; the stop saves a new archive before the VPS goes.
    await page.goto('/dashboard');
    const card = page.locator('[data-test="server-storage-test"]');
    await card.getByRole('button', { name: 'Start Storage Test' }).click();
    await expect(card.locator('[data-test="server-status"]')).toHaveText(
        'Online',
        { timeout: 20_000 },
    );
    await pressStop(card, 'Storage Test');
    await expect(
        page.getByText(
            'Stopped Storage Test. The world is saved and the VPS is deleted.',
        ),
    ).toBeVisible();

    await page.goto('/admin/servers');
    await page.getByRole('link', { name: 'Edit Storage Test' }).click();
    await openSection(page, 'world');
    await expect(archives).toHaveCount(2);
    await expect(archives.first()).toContainText('saved on stop');
    await expect(archives.first()).toContainText('current');
    await expect(archives.nth(1)).toContainText('uploaded by Sam Storage');
    await expect(archives.nth(1)).not.toContainText('current');
    const savedHref = await archives
        .first()
        .getByRole('link', { name: /^Download / })
        .getAttribute('href');
    const saved = await page.request.get(savedHref!);
    expect(saved.status()).toBe(200);
    expect(saved.headers()['content-disposition']).toContain('-save.zip');
    expect((await saved.body()).subarray(0, 2).toString()).toBe('PK');

    // Delete the server and its worlds.
    await page.goto('/admin/servers');
    await page.getByRole('button', { name: 'Delete Storage Test' }).click();
    await page.getByLabel(/Also delete its saved worlds from storage/).check();
    await page.locator('[data-test="confirm-delete-server"]').click();
    await expect(
        page.getByText(
            'Deleted Storage Test. Its newest world stays in Admin → World storage for 30 days.',
        ),
    ).toBeVisible();
    expect((await page.request.get(href!)).status()).toBe(404);

    // Its newest world is still there (#6559): download it, then bring the server back.
    await page.goto('/admin/world-storage');
    const keptWorld = page
        .locator('[data-test="deleted-world"]')
        .filter({ hasText: 'Storage Test' });
    await expect(keptWorld).toHaveCount(1);
    await expect(
        keptWorld.locator('[data-test="deleted-world-day"]'),
    ).toHaveText(/Goes for good on .*\d/);
    const kept = await page.request.get(
        (await keptWorld
            .getByRole('link', { name: "Download Storage Test's world" })
            .getAttribute('href'))!,
    );
    expect(kept.status()).toBe(200);
    expect((await kept.body()).subarray(0, 2).toString()).toBe('PK');
    await keptWorld
        .getByRole('button', { name: 'Restore Storage Test as a new server' })
        .click();
    await expect(
        page.getByText(
            'Restored Storage Test. Its next start uses this world.',
        ),
    ).toBeVisible();
    await openSection(page, 'world');
    await expect(archives).toHaveCount(1);
    await expect(archives.first()).toContainText('current');

    // Once more, without the box (#6755): the dialog says where its world is, and it's there.
    await page.goto('/admin/servers');
    await page.getByRole('button', { name: 'Delete Storage Test' }).click();
    await expect(page.getByRole('dialog')).toContainText(
        'Its saved worlds stay in Admin → World storage until you delete them there, unless you tick the box.',
    );
    await page.locator('[data-test="confirm-delete-server"]').click();
    await expect(
        page.getByText(
            'Deleted Storage Test. Its saved worlds stay in Admin → World storage until you delete them there.',
        ),
    ).toBeVisible();
    await page.goto('/admin/world-storage');
    await expect(
        keptWorld.locator('[data-test="deleted-world-day"]'),
    ).toHaveText('Kept until you delete it');
    await expect(
        keptWorld.getByRole('button', {
            name: 'Restore Storage Test as a new server',
        }),
    ).toBeVisible();
    await keptWorld
        .getByRole('button', { name: "Delete Storage Test's world now" })
        .click();
    await page.locator('[data-test="confirm-delete-world"]').click();
    await expect(
        page.getByText("Deleted Storage Test's world for good."),
    ).toBeVisible();
    await expect(keptWorld).toHaveCount(0);
});

test('an admin switches world storage to S3 and back (#5347)', async ({
    page,
}) => {
    await logIn(page, 'storage-admin@example.com');
    await page.goto('/admin/world-storage');

    await page.getByLabel('Type').selectOption('s3');
    await expect(page.getByLabel('Host', { exact: true })).toHaveCount(0);
    await expect(page.getByLabel('Port')).toHaveCount(0);
    // Nothing of the SFTP login is offered as an S3 key (#6752), and switching back has it again.
    await expect(page.getByLabel('Access key')).toHaveValue('');
    await expect(
        page.getByLabel('Secret key', { exact: true }),
    ).toHaveAttribute('placeholder', '');
    await expect(page.getByLabel(/^Remove the saved/)).toHaveCount(0);
    await page.getByLabel('Type').selectOption('sftp');
    await expect(page.getByLabel('User')).toHaveValue('u123456-sub1');
    await expect(page.getByLabel('Password', { exact: true })).toHaveAttribute(
        'placeholder',
        'Saved: leave empty to keep it',
    );
    await page.getByLabel('Type').selectOption('s3');
    await expect(page.getByLabel('Folder prefix (optional)')).toBeVisible();
    await page.getByLabel('Endpoint').fill('http://minio.example.com:9000');
    await expect(
        page.locator('[data-test="plain-http-warning"]'),
    ).toBeVisible();
    await page.getByLabel('Endpoint').fill('');

    await page
        .getByLabel('Endpoint')
        .fill('https://fsn1.your-objectstorage.com');
    await page.getByLabel('Region').fill('fsn1');
    await page.getByLabel('Bucket', { exact: true }).fill('Not A Bucket');
    await page.getByLabel('Access key').fill('AKIAE2EEXAMPLE');
    await page.getByLabel('Secret key', { exact: true }).fill('e2e-secret-key');
    await page.getByLabel('Folder prefix (optional)').fill('');
    await page.locator('[data-test="save-storage"]').click();
    await expect(page.getByText('A bucket name: 3 to 63')).toBeVisible();

    await page.getByLabel('Bucket', { exact: true }).fill('mvm-worlds');
    await page.locator('[data-test="save-storage"]').click();

    const status = page.locator('[data-test="storage-status"]');
    await expect(status).toContainText('Saved here');
    await expect(status).toContainText(
        'Ready: starts and stops use these settings.',
    );
    await page.reload();
    await expect(page.getByLabel('Type')).toHaveValue('s3');
    await expect(page.getByLabel('Bucket', { exact: true })).toHaveValue(
        'mvm-worlds',
    );
    await expect(page.getByLabel('Secret key', { exact: true })).toHaveValue(
        '',
    );
    await expect(
        page.getByLabel('Secret key', { exact: true }),
    ).toHaveAttribute('placeholder', 'Saved: leave empty to keep it');
    expect(await page.content()).not.toContain('e2e-secret-key');

    // Back to SFTP, so the specs after this one start and stop with it.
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
    await expect(page.getByLabel('Type')).toHaveValue('sftp');
});
