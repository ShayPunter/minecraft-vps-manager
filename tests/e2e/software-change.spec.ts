import { expect, logIn, openSection, test } from './fixtures';
import {
    ensureWorldStorage,
    openUpdate,
    serverWithWorld,
    startAndStop,
} from './updates';

// Other software on a saved world (#6553). APP_ENV=e2e: every software has 26.3, 26.2, 1.21.11.

test('a saved Vanilla world moves to Paper on the next start, and back', async ({
    page,
}) => {
    test.slow();
    await logIn(page, 'switch-admin@example.com');
    await ensureWorldStorage(page);
    const update = await serverWithWorld(page, 'Switch Realm', 'switch-realm');
    const software = page.getByLabel('Software', { exact: true });
    const version = page.getByLabel('Minecraft version');
    const queued = update.locator('[data-test="update-queued"]');

    // Up to 26.2 first, so there's an older version to leave out.
    await update.getByLabel('Update to').selectOption('26.2');
    await update.locator('[data-test="update-next"]').click();
    await expect(queued).toBeVisible();
    await startAndStop(page, 'Switch Realm', 'switch-realm');
    await openUpdate(page, 'switch-realm');

    // The world's own version is picked, and older ones aren't offered.
    await software.selectOption('paper');
    await expect(version).toHaveValue('26.2');
    await expect(version.locator('option')).toHaveText([
        '26.3 (latest)',
        '26.2',
    ]);
    await expect(page.locator('[data-test="install-hint"]')).toContainText(
        'The next start puts Paper on the saved world.',
    );
    await page.locator('[data-test="save-server"]').click();
    await expect(
        page.getByText(
            'The next start changes it from Vanilla 26.2 to Paper 26.2, and keeps the world from before.',
        ),
    ).toBeVisible();

    // Until then the page says what the server runs.
    await openUpdate(page, 'switch-realm');
    await expect(software).toHaveValue('vanilla');
    await expect(queued).toHaveText('The next start updates it to Paper 26.2.');

    // Another change has to wait for this one.
    await software.selectOption('fabric');
    await page.locator('[data-test="save-server"]').click();
    await expect(
        page.getByText(
            'An update to Paper 26.2 is waiting. Cancel it before changing the software.',
        ),
    ).toBeVisible();

    await startAndStop(page, 'Switch Realm', 'switch-realm');
    await openUpdate(page, 'switch-realm');
    await expect(software).toHaveValue('paper');
    await expect(version).toHaveValue('26.2');
    await expect(update.locator('[data-test="update-current"]')).toContainText(
        'On 26.2, build 1.',
    );
    await openSection(page, 'world');
    await expect(page.locator('[data-test="archives"]')).toContainText(
        'before update to Paper 26.2',
    );

    await openSection(page, 'software');
    await update.locator('[data-test="rollback"]').click();
    await expect(
        page.getByRole('heading', { name: 'Go back to Vanilla 26.2?' }),
    ).toBeVisible();
    await page.locator('[data-test="confirm-rollback"]').click();
    await expect(page.getByText('is back on Vanilla 26.2')).toBeVisible();
    await openUpdate(page, 'switch-realm');
    await expect(software).toHaveValue('vanilla');
});

test('a server starts over with an older version, and gets its old world back', async ({
    page,
}) => {
    test.slow();
    await logIn(page, 'over-admin@example.com');
    await ensureWorldStorage(page);
    const update = await serverWithWorld(page, 'Fresh Realm', 'fresh-realm');
    await update.getByLabel('Update to').selectOption('26.2');
    await update.locator('[data-test="update-next"]').click();
    await expect(update.locator('[data-test="update-queued"]')).toBeVisible();
    await startAndStop(page, 'Fresh Realm', 'fresh-realm');
    await openUpdate(page, 'fresh-realm');

    const software = page.getByLabel('Software', { exact: true });
    const version = page.getByLabel('Minecraft version');
    const startOver = page.getByLabel('Start over');
    await software.selectOption('paper');
    await expect(version.locator('option')).toHaveCount(2);

    // Ticked, every version is there; unticked, back to what the world can have.
    await startOver.check();
    await expect(version.locator('option')).toHaveCount(3);
    await version.selectOption('1.21.11');
    await startOver.uncheck();
    await expect(version).toHaveValue('26.2');
    await startOver.check();
    await version.selectOption('1.21.11');
    await expect(page.locator('[data-test="start-over-hint"]')).toContainText(
        'The old world is kept',
    );
    await page.locator('[data-test="save-server"]').click();
    await expect(
        page.getByText(
            'The next start clears its files and installs Paper 1.21.11 with a new world.',
        ),
    ).toBeVisible();

    await startAndStop(page, 'Fresh Realm', 'fresh-realm');
    await openUpdate(page, 'fresh-realm');
    await expect(software).toHaveValue('paper');
    await expect(version).toHaveValue('1.21.11');
    await openSection(page, 'world');
    await expect(page.locator('[data-test="archives"]')).toContainText(
        'before starting over with Paper 1.21.11',
    );

    await openSection(page, 'software');
    await page.locator('[data-test="rollback"]').click();
    await expect(
        page.getByRole('heading', { name: 'Go back to Vanilla 26.2?' }),
    ).toBeVisible();
    await page.locator('[data-test="confirm-rollback"]').click();
    await expect(page.getByText('is back on Vanilla 26.2')).toBeVisible();
    await openUpdate(page, 'fresh-realm');
    await expect(software).toHaveValue('vanilla');
    await expect(version).toHaveValue('26.2');
});
