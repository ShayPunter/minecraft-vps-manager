import { expect, logIn, test } from './fixtures';
import { ensureWorldStorage } from './updates';

// Card 6758. Its own file: it leaves a server and world storage behind, and accounts.spec
// and admin-world-storage.spec, which run first, expect neither.

test('Start and Stop from the keyboard: the focus stays, and the news is announced', async ({
    page,
}) => {
    test.setTimeout(90_000);
    await logIn(page, 'shell-focus@example.com');
    await ensureWorldStorage(page);
    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill('Key Corner');
    await page.getByLabel('Slug').fill('key-corner');
    await page.getByLabel('Software').selectOption('custom');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Key Corner.')).toBeVisible();

    await page.goto('/dashboard');
    const card = page.locator('[data-test="server-key-corner"]');
    const start = card.getByRole('button', { name: 'Start Key Corner' });
    const stop = card.getByRole('button', { name: 'Stop Key Corner' });
    const news = page.locator('[data-test="server-news"]');
    await expect(news).toHaveText('');

    await start.focus();
    await page.keyboard.press('Enter');
    await expect(stop).toBeFocused();
    await expect(news).toHaveText('Key Corner is online.', { timeout: 20_000 });
    await expect(stop).toBeFocused();

    // Stop, through its question.
    await page.keyboard.press('Enter');
    const confirm = page
        .getByRole('dialog')
        .getByRole('button', { name: 'Stop server' });
    await expect(confirm).toBeVisible();
    await confirm.focus();
    await page.keyboard.press('Enter');
    await expect(news).toHaveText('Key Corner has stopped.', {
        timeout: 20_000,
    });
    await expect(start).toBeFocused();
});
