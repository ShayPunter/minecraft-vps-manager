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

test('the form keeps what was picked and says what it changes by itself', async ({
    page,
}) => {
    await logIn(page, 'form-choices-admin@example.com');
    await fillNewServer(page, 'Kept Choices', 'kept-choices');

    // CX53 is only sold in Helsinki: the size changes with the location, and it says so.
    const type = page.getByLabel('Server type');
    const swap = page.locator('[data-test="type-swap"]');
    await page.getByLabel('Location').selectOption('hel1');
    await type.selectOption('cx53');
    await expect(swap).toHaveCount(0);
    await page.getByLabel('Location').selectOption('fsn1');
    await expect(swap).toHaveText("CX53 isn't sold in Falkenstein. Now CX33.");
    await expect(type).toHaveValue('cx33');
    await expect(page.locator('[data-test="type-price"]')).toContainText(
        '€0.0104/hour or €6.49/month, including VAT.',
    );
    // Back in Helsinki the choice is back.
    await page.getByLabel('Location').selectOption('hel1');
    await expect(type).toHaveValue('cx53');
    await expect(swap).toHaveCount(0);
    await page.getByLabel('Location').selectOption('fsn1');
    await type.selectOption('cx43');
    await expect(swap).toHaveCount(0);

    // Looking at other software keeps each one's own fields.
    const software = page.getByLabel('Software');
    await page.getByLabel('Start command').fill('./start-me.sh');
    await software.selectOption('modrinth');
    await page.getByLabel('Modrinth modpack').fill('cobble');
    await page.locator('[data-test="modrinth-search"]').click();
    await page.getByRole('button', { name: 'Pick Cobble Pack' }).click();
    const version = page.getByLabel('Modpack version');
    await expect(version).toBeVisible();
    const older = await version.locator('option').last().getAttribute('value');
    await version.selectOption(older);
    await software.selectOption('pack_url');
    await page.getByLabel('Server pack URL').fill('https://example.com/a.zip');
    await software.selectOption('custom');
    await expect(page.getByLabel('Start command')).toHaveValue('./start-me.sh');
    await software.selectOption('modrinth');
    await expect(page.locator('[data-test="modrinth-picked"]')).toContainText(
        'Cobble Pack',
    );
    await expect(version).toHaveValue(older!);
    await software.selectOption('pack_url');
    await expect(page.getByLabel('Server pack URL')).toHaveValue(
        'https://example.com/a.zip',
    );
    await software.selectOption('custom');

    // The mouse wheel scrolls the page, not the number.
    const idle = page.locator('#idle_minutes');
    await idle.scrollIntoViewIfNeeded();
    await idle.focus();
    await idle.hover();
    await page.mouse.wheel(0, 200);
    await expect(idle).not.toBeFocused();
    await expect(idle).toHaveValue('15');

    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Kept Choices.')).toBeVisible();

    // On a phone the chosen price is readable, and each section says when it applies (#6750).
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/admin/servers/kept-choices/edit');
    const applies = page.locator('[data-test="section-applies"]');
    await expect(applies).toContainText('at once');
    await openSection(page, 'machine');
    await expect(applies).toContainText('The time limits apply at once');
    // A maximum uptime is empty until someone sets it (#7837).
    const maxUptime = page.getByLabel('Stop after a maximum uptime (hours)');
    await expect(maxUptime).toHaveValue('');
    await maxUptime.fill('12');
    // A mod's own port, for the VPS's firewall (#7212).
    const ports = page.getByLabel('Extra open ports');
    await expect(ports).toHaveValue('');
    await ports.fill('24454/udp');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Saved Kept Choices.')).toBeVisible();
    // Saving goes back to the list.
    await page.goto('/admin/servers/kept-choices/edit');
    await openSection(page, 'machine');
    await expect(maxUptime).toHaveValue('12');
    await expect(ports).toHaveValue('24454/udp');
    const price = page.locator('[data-test="type-price"]');
    await expect(price).toContainText('€11.99/month, including VAT.');
    expect((await price.boundingBox())!.width).toBeLessThan(390);
    await openSection(page, 'software');
    await expect(applies).toHaveText('Changes apply from the next start.');
});
