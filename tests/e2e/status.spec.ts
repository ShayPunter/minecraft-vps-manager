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

test('a start in three steps, a reason after the stop, and a Start that says why not', async ({
    page,
    browser,
}) => {
    test.setTimeout(90_000);
    await logIn(page, 'status-words-admin@example.com');
    await ensureWorldStorage(page);
    await createServer(page, 'Aardvark Hall', 'aardvark-hall', 'public');

    const guestContext = await browser.newContext();
    const guest = await guestContext.newPage();
    await guest.goto('/');
    const card = guest.locator('[data-test="server-aardvark-hall"]');
    await expect(status(card)).toHaveText('Stopped');
    await expect(status(card)).toHaveAttribute('data-look', 'off');

    // One guest page through a start, held at the middle step.
    const hold = async (changes: Record<string, unknown> | null) => {
        await guest.unrouteAll();
        if (changes !== null) {
            await guest.route(
                (url) => url.pathname === '/',
                async (route) => {
                    if (!isPoll(route.request())) {
                        return route.continue();
                    }
                    const response = await route.fetch();
                    const body = await response.json();
                    Object.assign(
                        body.props.servers.find(
                            (server: { slug: string }) =>
                                server.slug === 'aardvark-hall',
                        ),
                        changes,
                    );
                    await route.fulfill({ response, json: body });
                },
            );
        }
        await checkNow(guest);
    };
    await hold({
        status: 'booting',
        status_label: 'Starting',
        look: 'moving',
        progress: 'Step 2 of 3: setting it up.',
        can_start: false,
        last_stop: null,
    });
    await expect(status(card)).toHaveText('Starting');
    await expect(status(card)).toHaveAttribute('data-look', 'moving');
    await expect(card.locator('[data-test="server-progress"]')).toContainText(
        'Step 2 of 3: setting it up.',
    );

    // Every slot in use: the reason is there before anyone presses, and Start waits.
    await hold({
        start_blocked: {
            reason: 'All 2 server slots are in use. You can start it when another server has stopped.',
            login: false,
        },
    });
    const start = card.getByRole('button', { name: 'Start Aardvark Hall' });
    await expect(card.locator('[data-test="start-blocked"]')).toHaveText(
        /^\s*All 2 server slots are in use\. You can start it when another server has stopped\.\s*$/,
    );
    await expect(start).toBeDisabled();

    // A guest limit: Log in is right there.
    await hold({
        start_blocked: {
            reason: 'Guests have started it 3 times today, the most allowed.',
            login: true,
        },
    });
    await expect(card.locator('[data-test="start-blocked"]')).toContainText(
        'Log in to start it, or ask an admin.',
    );
    await expect(card.getByRole('link', { name: 'Log in' })).toHaveAttribute(
        'href',
        /\/login$/,
    );
    await hold(null);
    await expect(start).toBeEnabled();

    // The admin's own start and stop: the guest reads why it's off, without a name.
    await page.goto('/dashboard');
    const own = page.locator('[data-test="server-aardvark-hall"]');
    await own.getByRole('button', { name: 'Start Aardvark Hall' }).click();
    await expect(status(own)).toHaveText('Online', { timeout: 20_000 });
    await expect(status(own)).toHaveAttribute('data-look', 'online');
    // The card stays where it was, though what's on goes first from the next page load.
    const names = async () =>
        page.locator('li[data-test^="server-"] p.font-medium').allInnerTexts();
    const before = await names();
    await pressStop(own, 'Aardvark Hall');
    await expect(status(own)).toHaveText('Stopped', { timeout: 20_000 });
    expect(await names()).toEqual(before);

    await checkNow(guest);
    await expect(card.locator('[data-test="server-stopped"]')).toHaveText(
        /^\s*Stopped by an admin at \d\d:\d\d\. The world is saved\.\s*$/,
    );
    await guestContext.close();
});

test('Log in on a share page comes back to that server', async ({
    page,
    browser,
}) => {
    await logIn(page, 'status-share-admin@example.com');
    await createServer(page, 'Hidden Garden', 'hidden-garden', 'link');
    await page.goto('/admin/servers/hidden-garden/edit');
    const shareUrl = (await page
        .locator('[data-test="share-url"]')
        .textContent())!.trim();

    const context = await browser.newContext();
    const friend = await context.newPage();
    await friend.goto(shareUrl);
    await friend.getByRole('link', { name: 'Log in' }).click();
    await expect(friend).toHaveURL(/\/login$/);
    await friend.getByLabel('Email address').fill('starter@example.com');
    await friend.getByLabel('Password', { exact: true }).fill('password');
    await friend.getByRole('button', { name: 'Log in' }).click();
    await expect(friend).toHaveURL(shareUrl);
    await expect(
        friend.locator('[data-test="server-hidden-garden"]'),
    ).toBeVisible();
    await expect(friend.getByRole('link', { name: 'Log in' })).toHaveCount(0);
    await context.close();
});

test('the wait: how long, past the usual time, the tab title, and how to join', async ({
    page,
}) => {
    test.setTimeout(90_000);
    await logIn(page, 'status-wait-admin@example.com');
    await ensureWorldStorage(page);
    await createServer(page, 'Waiting Room', 'waiting-room');
    await page.goto('/dashboard');
    const card = page.locator('[data-test="server-waiting-room"]');
    await expect(page).toHaveTitle(/^Dashboard - /);
    await expect(card.locator('[data-test="server-game"]')).toHaveText(
        'Java Edition',
    );

    // The same minutes before and after Start.
    const stopped = {
        status: 'stopped',
        can_start: true,
        typical_boot_seconds: 190,
        boot_elapsed_seconds: null,
    };
    await changeAnswers(page, 'waiting-room', stopped);
    await expect(card.locator('[data-test="server-boot-estimate"]')).toHaveText(
        'Usually ready in about 3 min.',
    );
    const starting = {
        ...stopped,
        status: 'starting',
        status_label: 'Starting',
        look: 'moving',
        can_start: false,
        boot_elapsed_seconds: 1,
    };
    await changeAnswers(page, 'waiting-room', starting);
    const progress = card.locator('[data-test="server-progress"]');
    await expect(progress).toContainText('About 3 min left.');
    await expect(progress).toContainText(
        'You can close this page, it keeps going.',
    );
    // Someone else's start leaves this tab's title alone.
    await expect(page).toHaveTitle(/^Dashboard - /);

    await changeAnswers(page, 'waiting-room', {
        ...starting,
        boot_elapsed_seconds: 18 * 60,
    });
    await expect(progress).toContainText(
        'Taking longer than usual (18 min so far).',
    );
    await changeAnswers(page, 'waiting-room', {
        ...starting,
        typical_boot_seconds: null,
        installs_pack: true,
    });
    await expect(progress).toContainText(
        'The first start of a modpack can take up to an hour',
    );

    // Started from this tab: the title follows it, also after a reload.
    await page.unrouteAll();
    await checkNow(page);
    await card.getByRole('button', { name: 'Start Waiting Room' }).click();
    await expect(page).toHaveTitle(/^(Starting\.\.\.|Ready: Waiting Room) - /);
    await expect(status(card)).toHaveText('Online', { timeout: 20_000 });
    await expect(page).toHaveTitle(/^Ready: Waiting Room - /);
    await page.reload();
    await expect(page).toHaveTitle(/^Ready: Waiting Room - /);

    // How to join: closed until asked for, and it fits a phone.
    await page.setViewportSize({ width: 390, height: 844 });
    const steps = card.locator('[data-test="how-to-join"] li');
    await expect(steps.first()).toBeHidden();
    await card.getByText('How to join').click();
    await expect(steps).toHaveText([
        'Open Minecraft Java Edition, in the version an admin tells you.',
        'Choose Multiplayer, then Add Server.',
        'Paste the address and press Done.',
        'Pick the server in the list and press Join Server.',
    ]);
    await changeAnswers(page, 'waiting-room', {
        whitelist: true,
        game: {
            label: 'Java Edition · All the Mods 10',
            version: '1.21.1',
            kind: 'pack',
            pack: 'All the Mods 10',
        },
    });
    await expect(steps.first()).toHaveText(
        'Install the modpack All the Mods 10 first.',
    );
    await expect(card.locator('[data-test="server-whitelist"]')).toHaveText(
        'Only invited players can join. Ask an admin to add your Minecraft name.',
    );
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    await page.unrouteAll();

    await pressStop(card, 'Waiting Room');
    await expect(status(card)).toHaveText('Stopped', { timeout: 20_000 });
    await expect(page).toHaveTitle(/^Dashboard - /);

    // A start that goes wrong.
    await changeAnswers(page, 'waiting-room', { start_failed: true });
    await expect(page).toHaveTitle(/^Didn't start - /);
});
