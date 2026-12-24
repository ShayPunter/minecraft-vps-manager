import type { Page } from '@playwright/test';
import { expect, logIn, openSection, test } from './fixtures';

// The server form's own behaviour (#6732, #6748). One admin per test (Fortify's 5 logins a
// minute per email). Unknown players start with "nobody" (the fake lookup).

async function fillNewServer(
    page: Page,
    title: string,
    slug: string,
): Promise<void> {
    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill(title);
    await page.getByLabel('Slug').fill(slug);
    await page.getByLabel('Software').selectOption('custom');
}

test('Save goes to a mistake in another section', async ({ page }) => {
    await logIn(page, 'form-errors-admin@example.com');
    await fillNewServer(page, 'Hidden Mistake', 'hidden-mistake');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Hidden Mistake.')).toBeVisible();

    await page.goto('/admin/servers/hidden-mistake/edit');
    await openSection(page, 'machine');
    const idle = page.locator('#idle_minutes');
    await idle.fill('3');
    await openSection(page, 'players');
    await page.locator('[data-test="save-server"]').click();

    // The section opens, the field has the focus and the message is there.
    await expect(
        page.locator('[data-test="server-sections"] [data-section="machine"]'),
    ).toHaveAttribute('aria-current', 'page');
    await expect(idle).toBeFocused();
    await expect(idle).toBeInViewport();
    await expect(idle).toHaveValue('3');
    await expect(page.getByText('must be at least 5')).toBeVisible();
    await expect(page.locator('[data-test="form-problems"]')).toHaveText(
        'Not saved: 1 problem in Machine',
    );

    // The same mistake again, from another section again.
    await openSection(page, 'players');
    await page.locator('[data-test="save-server"]').click();
    await expect(idle).toBeFocused();

    // Two sections: both are named, and the first one opens.
    await openSection(page, 'general');
    await page.getByLabel('Name', { exact: true }).fill('');
    await openSection(page, 'players');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.locator('[data-test="form-problems"]')).toHaveText(
        'Not saved: 2 problems in General and Machine',
    );
    await expect(page.getByLabel('Name', { exact: true })).toBeFocused();

    await page.getByLabel('Name', { exact: true }).fill('Hidden Mistake');
    await openSection(page, 'machine');
    await idle.fill('20');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Saved Hidden Mistake.')).toBeVisible();
});

test('a refused new server goes to the first mistake and counts them', async ({
    page,
}) => {
    await logIn(page, 'form-create-admin@example.com');
    await fillNewServer(page, 'Far Mistake', 'far-mistake');
    const players = page.getByLabel('Whitelisted players');
    await players.fill('nobody_here');
    await page.locator('[data-test="save-server"]').click();

    await expect(
        page.getByText('No Minecraft account is called nobody_here.'),
    ).toBeInViewport();
    await expect(players).toBeFocused();
    const problems = page.locator('[data-test="form-problems"]');
    await expect(problems).toHaveText('Not created: 1 problem above');

    // A second one higher up: that comes first now.
    await page.locator('#idle_minutes').fill('3');
    await page.locator('[data-test="save-server"]').click();
    await expect(problems).toHaveText('Not created: 2 problems above');
    await expect(page.locator('#idle_minutes')).toBeFocused();
    await expect(page.locator('#idle_minutes')).toBeInViewport();

    await page.locator('#idle_minutes').fill('15');
    await players.fill('Steve');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Far Mistake.')).toBeVisible();
});
