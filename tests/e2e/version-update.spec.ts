import { expect, logIn, openSection, test } from './fixtures';
import {
    ensureWorldStorage,
    openUpdate,
    serverWithWorld,
    start,
    startAndStop,
} from './updates';

// Safe version updates (#6115). APP_ENV=e2e: the fake versions (26.3, 26.2, 1.21.11), a fake
// VPS that boots on its first check, and a fake shell whose journal says "Done". A server
// with the slug "broken-update" fails every update like a bad download would.

test('a server is updated on its next start, then now, and rolled back', async ({
    page,
}) => {
    test.slow();
    await logIn(page, 'update-admin@example.com');
    await ensureWorldStorage(page);
    const update = await serverWithWorld(page, 'Old Realm', 'old-realm');
    const current = update.locator('[data-test="update-current"]');

    // The form can't move a saved world's version any more.
    await expect(page.getByLabel('Minecraft version')).toBeDisabled();
    await expect(page.getByLabel('Minecraft version')).toHaveValue('1.21.11');
    await expect(current).toContainText('On 1.21.11.');
    await expect(update.locator('[data-test="update-available"]')).toHaveText(
        'Update available: 26.3',
    );

    // Queue, cancel, queue again.
    await update.getByLabel('Update to').selectOption('26.2');
    await update.locator('[data-test="update-next"]').click();
    const queued = update.locator('[data-test="update-queued"]');
    await expect(queued).toHaveText('The next start updates it to 26.2.');
    await update.locator('[data-test="cancel-update"]').click();
    await expect(queued).toHaveCount(0);
    await update.getByLabel('Update to').selectOption('26.2');
    await update.locator('[data-test="update-next"]').click();
    await expect(queued).toBeVisible();

    await startAndStop(page, 'Old Realm', 'old-realm');
    await openUpdate(page, 'old-realm');
    await expect(current).toContainText('On 26.2.');
    await expect(update.locator('[data-test="update-last"]')).toContainText(
        'Last updated to 26.2',
    );

    // Update now: the page follows it, and it stops by itself.
    await update.getByLabel('Update to').selectOption('26.3');
    await update.locator('[data-test="update-now"]').click();
    await expect(current).toContainText('On 26.3.', { timeout: 30_000 });
    await expect(page.getByLabel('Minecraft version')).toHaveValue('26.3');
    await expect(update.locator('[data-test="update-none"]')).toBeVisible();

    // The world from before is marked, and the rollback goes back to it.
    await openSection(page, 'world');
    await expect(page.locator('[data-test="archives"]')).toContainText(
        'before update to 26.3',
    );
    // Deleting that one says what goes with it (#6842).
    await page
        .locator('[data-test="archives"] li')
        .filter({ hasText: 'before update to 26.3' })
        .getByRole('button', { name: /^Delete this world/ })
        .click();
    await expect(
        page.locator('[data-test="delete-world-rollback"]'),
    ).toContainText("that update can't be rolled back");
    await page.getByRole('button', { name: 'Cancel' }).click();
    await openSection(page, 'software');
    await update.locator('[data-test="rollback"]').click();
    await expect(
        page.getByRole('heading', { name: 'Go back to 26.2?' }),
    ).toBeVisible();
    await page.locator('[data-test="confirm-rollback"]').click();
    await expect(current).toContainText('On 26.2.');
    await expect(update.locator('[data-test="rollback"]')).toHaveCount(0);
    await startAndStop(page, 'Old Realm', 'old-realm');
});

test('an update that fails leaves the server on its old version', async ({
    page,
}) => {
    test.slow();
    await logIn(page, 'update-fails-admin@example.com');
    await ensureWorldStorage(page);
    const update = await serverWithWorld(
        page,
        'Broken Update',
        'broken-update',
    );
    await update.locator('[data-test="update-next"]').click();
    await expect(update.locator('[data-test="update-queued"]')).toBeVisible();

    await start(page, 'Broken Update', 'broken-update');
    await expect(
        page.locator('[data-test="server-broken-update"]'),
    ).toContainText('Last start failed', { timeout: 20_000 });

    await openUpdate(page, 'broken-update');
    await expect(update.locator('[data-test="update-last"]')).toContainText(
        "didn't work, so the version and world from before are still in use",
    );
    await expect(update.locator('[data-test="update-last"]')).toContainText(
        "doesn't match the sha1",
    );
    await expect(update.locator('[data-test="update-current"]')).toContainText(
        'On 1.21.11.',
    );

    // It starts as before.
    await startAndStop(page, 'Broken Update', 'broken-update');
});
