import { expect, logIn, logOut, test } from './fixtures';

// Card 5532: a new email address on the profile page needs the current
// password. Signs in as its own seeded player (Fortify's login limit).

test('changing the email address asks for the current password', async ({
    page,
}) => {
    await logIn(page, 'hardening@example.com');

    await page.goto('/settings/profile');
    const email = page.getByRole('textbox', { name: 'Email address' });
    const current = page.getByLabel('Current password');
    await expect(email).toHaveValue('hardening@example.com');
    await expect(current).toHaveCount(0);

    await email.fill('hardening-moved@example.com');
    await expect(current).toBeVisible();
    await current.fill('not-my-password');
    await page.locator('[data-test="update-profile-button"]').click();
    await expect(page.getByText('The password is incorrect.')).toBeVisible();
    await page.reload();
    await expect(email).toHaveValue('hardening@example.com');

    await email.fill('hardening-moved@example.com');
    await current.fill('password');
    await page.locator('[data-test="update-profile-button"]').click();
    await expect(page.getByText('Profile updated.')).toBeVisible();
    await expect(current).toHaveCount(0);

    await logOut(page);
    await logIn(page, 'hardening-moved@example.com');
});

// Card 7182: the page says the same for an address with and without an account.
test('forgot password never tells who has an account', async ({ page }) => {
    for (const address of ['player@example.com', 'nobody@example.com']) {
        await page.goto('/forgot-password');
        await page.getByLabel('Email address').fill(address);
        await page
            .locator('[data-test="email-password-reset-link-button"]')
            .click();
        await expect(page.locator('div[role="status"]')).toHaveText(
            'We have emailed your password reset link.',
        );
    }
});

// Card 7184: the browser can't show the last pages after logging out.
test('Back shows no page from before logging out', async ({ page }) => {
    await logIn(page, 'leaver@example.com');
    await page.goto('/settings/profile');
    await page.locator('a[href$="/settings/appearance"]').first().click();
    await expect(page).toHaveURL(/\/settings\/appearance$/);
    await page.locator('[data-test="sidebar-menu-button"]').click();
    await page.locator('[data-test="logout-button"]').click();
    await expect(page).toHaveURL(/\/$/);

    await page.goBack();
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByText('leaver@example.com')).toHaveCount(0);
});

// Card 7185: the check in fixtures.ts only says something when the browser reports a break.
test('the browser reports what the full policy would block', async ({
    page,
    consoleErrors,
}) => {
    await page.goto('/login');
    await page.evaluate(() => {
        const script = document.createElement('script');
        script.textContent = 'window.ranWithoutNonce = true';
        document.head.append(script);
    });
    await expect.poll(() => consoleErrors.join()).toContain('script-src');
    consoleErrors.length = 0;
});
