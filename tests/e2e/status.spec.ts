import type { Locator, Page, Request, Route } from '@playwright/test';
import { checkNow, expect, logIn, pressStop, test } from './fixtures';
import { ensureWorldStorage } from './updates';

// What the server lists do when a check, a Start or a Stop goes wrong (#6733), and Stop's
// question while people play (#6734). One seeded admin per test (Fortify's login limit).

async function createServer(
    page: Page,
    name: string,
    slug: string,
    visibility: 'public' | 'private' | 'link' = 'private',
): Promise<void> {
    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill(name);
    await page.getByLabel('Slug').fill(slug);
    await page.getByLabel('Visibility').selectOption(visibility);
    await page.getByLabel('Software').selectOption('custom');
    await page.getByLabel('Java version').selectOption('17');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText(`Created ${name}.`)).toBeVisible();
}

const isPoll = (request: Request): boolean =>
    request.headers()['x-inertia-partial-data'] !== undefined;

/** The browser logs every failed request itself; that's what these tests ask for. */
function forgetFailedRequests(errors: string[]): void {
    const others = errors.filter(
        (error) => !error.startsWith('Failed to load resource'),
    );
    errors.splice(0, errors.length, ...others);
}

/** Answer the page's checks with the real answer, changed for one server. */
async function changeAnswers(
    page: Page,
    slug: string,
    changes: Record<string, unknown>,
): Promise<void> {
    await page.unroute('**/dashboard');
    await page.route('**/dashboard', async (route) => {
        if (!isPoll(route.request())) {
            return route.continue();
        }
        const response = await route.fetch();
        const body = await response.json();
        for (const server of body.props.servers) {
            if (server.slug === slug) {
                Object.assign(server, changes);
            }
        }
        await route.fulfill({ response, json: body });
    });
    await checkNow(page);
}

const status = (card: Locator): Locator =>
    card.locator('[data-test="server-status"]');

test('failed checks leave the page alone and say so after a few', async ({
    page,
    consoleErrors,
}) => {
    test.setTimeout(90_000);
    await logIn(page, 'status-checks-admin@example.com');
    await createServer(page, 'Quiet Corner', 'quiet-corner', 'link');
    await page.goto('/admin/servers/quiet-corner/edit');
    const shareUrl = (await page
        .locator('[data-test="share-url"]')
        .textContent())!.trim();
    await page.clock.install();

    for (const url of ['/dashboard', '/admin/servers', '/', shareUrl]) {
        await page.goto(url);
        const now = await page.evaluate(() => Date.now());
        await page.clock.pauseAt(now + 500);
        const note = page.locator('[data-test="stale-note"]');
        let failed = 0;
        const fail = async (route: Route) => {
            if (!isPoll(route.request())) {
                return route.continue();
            }
            failed++;
            await route.fulfill({
                status: 502,
                contentType: 'text/html',
                body: '<h1>502 Bad Gateway</h1>',
            });
        };
        await page.route('**/*', fail);

        // Two misses: nothing to see. The third brings the line, and never a box.
        for (const n of [1, 2]) {
            await page.clock.runFor(30_000);
            await expect.poll(() => failed).toBe(n);
        }
        await expect(note).toHaveCount(0);
        await page.clock.runFor(30_000);
        await expect(note).toHaveText(
            "Can't update right now. Last checked 1 min ago.",
        );
        await expect(page.locator('dialog')).toHaveCount(0);

        // The next good answer takes it away.
        await page.unroute('**/*', fail);
        await page.clock.runFor(30_000);
        await expect(note).toHaveCount(0);
        await page.clock.resume();
    }

    forgetFailedRequests(consoleErrors);
});

test('Start says what went wrong: no connection, too many tries, signed out', async ({
    page,
    context,
    consoleErrors,
}) => {
    await logIn(page, 'status-start-admin@example.com');
    await createServer(page, 'Shaky Line', 'shaky-line');
    await page.goto('/dashboard');
    const start = page.getByRole('button', { name: 'Start Shaky Line' });

    // The whole page first, its script chunks included.
    await expect(start).toBeVisible();
    await page.waitForLoadState('networkidle');
    await context.setOffline(true);
    await start.click();
    await expect(
        page.getByText(
            "Couldn't reach the site. Check your connection and try again.",
        ),
    ).toBeVisible();
    await context.setOffline(false);

    for (const [code, message] of [
        [429, 'Too many tries. Wait a minute, then try again.'],
        [503, 'Something went wrong on the site. Try again in a minute.'],
    ] as const) {
        await page.route('**/servers/shaky-line/start', (route) =>
            route.fulfill({ status: code, body: 'error page' }),
        );
        await start.click();
        await expect(page.getByText(message)).toBeVisible();
        await expect(page.locator('dialog')).toHaveCount(0);
        await page.unroute('**/servers/shaky-line/start');
    }

    // Signed out in the meantime: to the login page, which comes back to the dashboard.
    await context.clearCookies();
    await start.click();
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByLabel('Email address')).toBeVisible();

    forgetFailedRequests(consoleErrors);
});

test('Stop asks first while people are playing, and when nobody knows', async ({
    page,
}) => {
    test.setTimeout(90_000);
    await logIn(page, 'status-stop-admin@example.com');
    await ensureWorldStorage(page);
    await createServer(page, 'Busy Server', 'busy-server');
    await page.goto('/dashboard');
    const card = page.locator('[data-test="server-busy-server"]');
    await card.getByRole('button', { name: 'Start Busy Server' }).click();
    await expect(status(card)).toHaveText('Online', { timeout: 20_000 });

    const stop = card.getByRole('button', { name: 'Stop Busy Server' });
    const dialog = page.getByRole('dialog');

    // Just online: no ping yet, so the count isn't known.
    await stop.click();
    await expect(dialog).toContainText('Stop Busy Server?');
    await expect(dialog).toContainText(
        "The app can't tell whether anyone is playing. Anyone who is will be disconnected. The world is saved first.",
    );
    const keep = dialog.getByRole('button', { name: 'Keep playing' });
    await expect(keep).toBeFocused();
    await keep.click();
    await expect(dialog).toHaveCount(0);

    // Coming back to the tab brings the new count straight away, long before the next check.
    await changeAnswers(page, 'busy-server', { players_online: 3 });
    await expect(card).toContainText('3 playing');
    await stop.click();
    await expect(dialog).toContainText(
        '3 people are playing and will be disconnected. The world is saved first.',
    );
    await expect(keep).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(dialog).toHaveCount(0);
    await expect(status(card)).toHaveText('Online');

    // Admin → Servers asks the same.
    await page.goto('/admin/servers');
    const row = page.locator('[data-test="server-row-busy-server"]');
    await row.getByRole('button', { name: 'Stop Busy Server' }).click();
    await expect(dialog).toContainText('Stop Busy Server?');
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);

    // Nobody on: no question.
    await page.goto('/dashboard');
    await changeAnswers(page, 'busy-server', { players_online: 0 });
    await expect(card).not.toContainText('Checking');
    await page.unroute('**/dashboard');
    await stop.click();
    await expect(
        page.getByText(
            'Stopped Busy Server. The world is saved and the VPS is deleted.',
        ),
    ).toBeVisible();
    await expect(status(card)).toHaveText('Stopped');

    // And "Stop server" in the question does stop it.
    await card.getByRole('button', { name: 'Start Busy Server' }).click();
    await expect(status(card)).toHaveText('Online', { timeout: 20_000 });
    await pressStop(card, 'Busy Server');
    await expect(status(card)).toHaveText('Stopped', { timeout: 20_000 });
});
