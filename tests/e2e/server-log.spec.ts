import { readFileSync } from 'node:fs';
import { expect, logIn, test } from './fixtures';

// Run logs and the EULA box (#5367). APP_ENV=e2e: the VPS is the fake, whose prepare.sh
// answers "prepared", so that is the first line of the run's log. Its own admin (Fortify's
// 5 logins a minute per email). World storage is set by admin-world-storage.spec, which
// runs first; when this spec runs alone it sets it up itself.

test('an admin accepts the EULA, starts a server and reads its log', async ({
    page,
    consoleErrors,
}) => {
    test.setTimeout(90_000);
    await logIn(page, 'log-admin@example.com');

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

    // A new server with the EULA accepted.
    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill('Paper Logs');
    await page.getByLabel('Slug').fill('paper-logs');
    await page.getByLabel('Software').selectOption('custom');
    await page.getByLabel('Java version').selectOption('25');
    await page
        .getByLabel('I accept the Minecraft EULA for this server')
        .check();
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Paper Logs.')).toBeVisible();

    await page.goto('/admin/servers/paper-logs/edit');
    await expect(
        page.getByLabel('I accept the Minecraft EULA for this server'),
    ).toBeChecked();
    await expect(page.locator('[data-test="eula-hint"]')).toContainText(
        'Accepted by Lee Logs',
    );

    // Never started: the log page says so.
    await page.goto('/admin/servers');
    await page.locator('[data-test="log-paper-logs"]').click();
    await expect(page).toHaveURL(/\/admin\/servers\/paper-logs\/log$/);
    await expect(page.locator('[data-test="no-runs"]')).toBeVisible();

    // This page stays open while the server is started somewhere else (#6574).
    const waiting = await page.context().newPage();
    await waiting.goto('/admin/servers/paper-logs/log');
    await expect(waiting.locator('[data-test="no-runs"]')).toBeVisible();

    // Start it; the fake VPS boots and prepare.sh's output lands in the log.
    await page.goto('/dashboard');
    const card = page.locator('[data-test="server-paper-logs"]');
    await card.getByRole('button', { name: 'Start Paper Logs' }).click();
    await expect(card.locator('[data-test="server-status"]')).toHaveText(
        'Online',
        { timeout: 30_000 },
    );

    await waiting.bringToFront();
    await expect(waiting.locator('[data-test="log-lines"]')).toContainText(
        '[prepare] prepared',
        { timeout: 15_000 },
    );
    await expect(waiting.locator('[data-test="log-lines"]')).toContainText(
        'Waiting for it to boot.',
    );
    await waiting.close();

    // Admins get a link to the live log on the card (Shay, Nov 29).
    await card.locator('[data-test="server-log-link"]').click();
    await expect(page).toHaveURL(/\/admin\/servers\/paper-logs\/log$/);
    await expect(page.locator('[data-test="run-status"]')).toContainText(
        'Online',
    );
    await expect(page.locator('[data-test="log-lines"]')).toContainText(
        '[prepare] prepared',
    );

    // Filtering: by text (any case), and errors and warnings only.
    const filter = page.locator('[data-test="log-filter"]');
    await filter.fill('nothing like this');
    await expect(page.locator('[data-test="log-no-match"]')).toBeVisible();
    await filter.fill('PREPARED');
    await expect(page.locator('[data-test="log-lines"]')).toContainText(
        '[prepare] prepared',
    );
    await filter.fill('');
    await page.locator('[data-test="log-errors-only"]').check();
    await expect(page.locator('[data-test="log-no-match"]')).toBeVisible();
    await page.locator('[data-test="log-errors-only"]').uncheck();
    await expect(page.locator('[data-test="log-no-match"]')).toHaveCount(0);
    await expect(page.locator('[data-test="run-picker"] option')).toHaveCount(
        1,
    );
    // "24 Dec, 21:43", not "12/24/2026, 9:43:15 PM" (#6763).
    await expect(page.locator('[data-test="run-picker"] option')).toHaveText(
        /^\s*\d{1,2} \p{L}+, \d{2}:\d{2}\s·/u,
    );
    await expect(page.locator('[data-test="log-clock"]')).toContainText('UTC');

    // How much the filter found, a copy of just that, and the whole run as a file (#6757).
    const count = page.locator('[data-test="log-count"]');
    await expect(count).toHaveText(/^\d+ lines$/);
    await filter.fill('PREPARED');
    await expect(count).toHaveText(/^1 of \d+ lines$/);
    await page.evaluate(() => {
        const copied: string[] = [];
        (window as unknown as { copied: string[] }).copied = copied;
        navigator.clipboard.writeText = async (text: string) => {
            copied.push(text);
        };
    });
    await page.getByRole('button', { name: 'Copy', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Copied' })).toBeVisible();
    expect(
        await page.evaluate(
            () => (window as unknown as { copied: string[] }).copied,
        ),
    ).toEqual(['[prepare] prepared']);
    await filter.fill('');
    const saving = page.waitForEvent('download');
    await page.locator('[data-test="log-download"]').click();
    const file = await saving;
    expect(file.suggestedFilename()).toMatch(/^paper-logs-run-\d+\.log$/);
    expect(readFileSync(await file.path(), 'utf8')).toContain(
        '[prepare] prepared\n',
    );

    // The box can be reached and scrolled with the keyboard.
    const box = page.getByRole('region', { name: 'Log lines' });
    await box.evaluate((el) => (el.style.height = '40px'));
    await box.focus();
    const scrolled = (): Promise<number> => box.evaluate((el) => el.scrollTop);
    await page.keyboard.press('End');
    await expect.poll(scrolled).toBeGreaterThan(40);
    await page.keyboard.press('Home');
    await expect.poll(scrolled).toBe(0);
    await expect(page.locator('[data-test="log-follow"]')).not.toBeChecked();
    await page.keyboard.press('End');
    await expect(page.locator('[data-test="log-follow"]')).toBeChecked();

    // A dead connection says so, and the next good answer clears it.
    const status = page.locator('[data-test="run-status"]');
    const notUpdating = page.locator('[data-test="log-not-updating"]');
    await expect(status).toContainText('updating live');
    await page.context().setOffline(true);
    await expect(notUpdating).toHaveText(
        'Not updating: no connection. Trying again.',
        { timeout: 15_000 },
    );
    await expect(status).not.toContainText('updating live');
    await page.context().setOffline(false);
    await expect(notUpdating).toBeEmpty();
    await expect(status).toContainText('updating live');

    // Signed out (the cookies are kept to come back with).
    const cookies = await page.context().cookies();
    await page.context().clearCookies();
    await expect(notUpdating).toContainText('you were signed out');
    await page.context().addCookies(cookies);
    await expect(notUpdating).toBeEmpty();
    // The failed requests above are the only errors the console may have.
    expect(
        consoleErrors.filter(
            (text) => !/ERR_INTERNET_DISCONNECTED|status of 401/.test(text),
        ),
    ).toEqual([]);
    consoleErrors.length = 0;

    // The VPS's endpoint: no session or CSRF (a 419 would mean it never reached the
    // controller), and the same 404 for a wrong token as for an unknown run.
    const wrong = await page.request.post('/runs/1/log', {
        headers: {
            Authorization: 'Bearer wrong-token',
            'Content-Type': 'text/plain',
        },
        data: 'hello',
    });
    expect(wrong.status()).toBe(404);
    expect(wrong.headers()['set-cookie']).toBeUndefined();
    const unknown = await page.request.post('/runs/999999/log', {
        headers: {
            Authorization: 'Bearer wrong-token',
            'Content-Type': 'text/plain',
        },
        data: 'hello',
    });
    expect(unknown.status()).toBe(404);

    // Stop it again, so later specs see the usual number of running servers.
    await page.goto('/admin/servers');
    const row = page.locator('[data-test="server-row-paper-logs"]');
    await row.getByRole('button', { name: 'Stop Paper Logs' }).click();
    await expect(row).toContainText('Stopped');

    await page.goto('/admin/servers/paper-logs/log');
    await expect(page.locator('[data-test="run-status"]')).toContainText(
        'Stopped',
    );
    await expect(page.locator('[data-test="log-lines"]')).toContainText(
        '[prepare] prepared',
    );
});
