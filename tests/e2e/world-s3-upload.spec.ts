import { expect, logIn, openSection, test, uploadZip } from './fixtures';
import { zip } from './zip';

// A direct upload to a real S3 API on another origin (#7185), which the page's policy has to
// name. Its own copy of the app, and only where the S3 test server runs: playwright.config.ts.

const endpoint = process.env.MVM_S3_TEST_ENDPOINT ?? '';

test('a world goes straight to the bucket, and the page sends to nowhere else', async ({
    page,
    consoleErrors,
}) => {
    test.setTimeout(120_000);
    await logIn(page, 'direct-admin@example.com');
    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill('Real Bucket');
    await page.getByLabel('Slug').fill('real-bucket');
    await page.getByLabel('Software').selectOption('custom');
    await page.getByLabel('Java version').selectOption('21');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Real Bucket.')).toBeVisible();

    // By a link, as people get there: the policy is only read with a whole page.
    const opened = page.waitForResponse(
        (response) =>
            response.url().endsWith('/admin/servers/real-bucket/edit') &&
            response.request().isNavigationRequest(),
    );
    await page
        .locator('a[href$="/admin/servers/real-bucket/edit"]')
        .first()
        .click();
    const headers = (await opened).headers();
    expect(headers['content-security-policy']).toContain(
        `connect-src 'self' ${new URL(endpoint).origin};`,
    );
    expect(headers['content-security-policy-report-only']).toBeUndefined();

    const sent: string[] = [];
    page.on('response', (response) => {
        if (response.request().method() === 'PUT') {
            sent.push(`${response.status()} ${new URL(response.url()).origin}`);
        }
    });

    // zip() only stores, so this is an 11 MB zip: three parts.
    const world = zip({
        'server.properties': 'motd=Bucket\n',
        'world/region/r.0.0.mca': 'x'.repeat(11 * 1024 * 1024),
    });
    await openSection(page, 'world');
    await uploadZip(
        page,
        { name: 'world.zip', mimeType: 'application/zip', buffer: world },
        page.locator('[data-test="direct-upload"]'),
    );
    const archives = page.locator('[data-test="archives"] li');
    await expect(archives).toHaveCount(1, { timeout: 30_000 });
    expect(sent).toEqual(Array(3).fill(`200 ${new URL(endpoint).origin}`));

    // What the bucket holds is the file, byte for byte.
    const href = await archives
        .first()
        .getByRole('link', { name: /^Download / })
        .getAttribute('href');
    const download = await page.request.get(href ?? '');
    expect(Buffer.compare(await download.body(), world)).toBe(0);

    // Anywhere else is blocked, also an address that would answer.
    await page.route('https://elsewhere.invalid/**', (route) =>
        route.fulfill({
            headers: { 'Access-Control-Allow-Origin': '*' },
            body: 'reached',
        }),
    );
    expect(
        await page.evaluate(() =>
            fetch('https://elsewhere.invalid/').then(
                () => 'sent',
                () => 'blocked',
            ),
        ),
    ).toBe('blocked');
    const blocked = consoleErrors.filter((e) =>
        e.includes('elsewhere.invalid'),
    );
    expect(blocked.length).toBeGreaterThan(0);
    // Chrome logs the 409 that makes Inertia open the edit page as a whole page.
    blocked.push(...consoleErrors.filter((e) => /status of 409/.test(e)));
    consoleErrors.splice(
        0,
        consoleErrors.length,
        ...consoleErrors.filter((e) => !blocked.includes(e)),
    );
});
