import { expect, test as base } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';

/** Every test fails on a console error, an uncaught page error or a break of the page's policy. */
export const test = base.extend<{ consoleErrors: string[] }>({
    consoleErrors: [
        async ({ page }, use) => {
            const errors: string[] = [];
            page.on('console', (msg) => {
                if (msg.type() === 'error') {
                    errors.push(msg.text());
                }
            });
            page.on('pageerror', (err) => errors.push(err.message));
            // What the full Content-Security-Policy would block (#7185): browsers don't log a
            // report-only policy as an error.
            await page.addInitScript(() =>
                document.addEventListener('securitypolicyviolation', (event) =>
                    console.error(
                        `Policy: ${event.violatedDirective} ${event.blockedURI} ${event.sourceFile}:${event.lineNumber}`,
                    ),
                ),
            );
            await use(errors);
            expect(errors, 'console errors').toEqual([]);
        },
        { auto: true },
    ],
});

export { expect };

export async function logIn(
    page: Page,
    email: string,
    password = 'password',
): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(email);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByRole('button', { name: 'Log in' }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
}

export async function logOut(page: Page): Promise<void> {
    await page.context().clearCookies();
}

/**
 * Press Stop on a card or an admin row. A server that just came online has no player count
 * yet, so Stop asks first (#6734).
 */
export async function pressStop(scope: Locator, name: string): Promise<void> {
    await scope.getByRole('button', { name: `Stop ${name}` }).click();
    await scope
        .page()
        .getByRole('dialog')
        .getByRole('button', { name: 'Stop server' })
        .click();
}

/** Make the page check the statuses now, like coming back to its tab does (#6733). */
export async function checkNow(page: Page): Promise<void> {
    // Not before the page is there to hear it.
    await expect(
        page.locator('[data-test="server-status"], table').first(),
    ).toBeVisible();
    await page.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    );
}

/**
 * The server edit page shows one section at a time (side menu): open one by its key
 * (general, machine, software, address, properties, players, files, world).
 */
export async function openSection(page: Page, key: string): Promise<void> {
    const item = page.locator(
        `[data-test="server-sections"] [data-section="${key}"]`,
    );
    await item.click();
    await expect(item).toHaveAttribute('aria-current', 'page');
}

/**
 * Upload a zip the way an admin does: open the World section, press the upload button,
 * pick the file in the chooser (picking it starts the upload).
 */
export async function uploadZip(
    page: Page,
    file: { name: string; mimeType: string; buffer: Buffer },
    scope: Page | Locator = page,
): Promise<void> {
    await openSection(page, 'world');
    const chooser = page.waitForEvent('filechooser');
    await scope.locator('[data-test="upload-world"]').click();
    await (await chooser).setFiles(file);
}

/** World storage, set up once by whichever spec needs it first. */
export async function ensureWorldStorage(page: Page): Promise<void> {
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
}

/** The question before another world takes the current one's place (#6731). */
export async function confirmReplace(page: Page): Promise<void> {
    await page.locator('[data-test="confirm-replace"]').click();
}
