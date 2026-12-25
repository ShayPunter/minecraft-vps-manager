import { expect, logIn, test } from './fixtures';

// The password rules are on the page, and a refusal names every broken one (#6759). E2E
// runs with the rules of a local copy (8 characters); PasswordHintTest has production's.
test('a new password: the rules are shown, and the current one stays filled in', async ({
    page,
}) => {
    await logIn(page, 'shell-password@example.com');
    await page.goto('/settings/security');
    await page.getByLabel('Password', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Confirm password' }).click();

    await expect(page.locator('[data-test="password-hint"]')).toHaveText(
        'At least 8 characters.',
    );

    const current = page.getByLabel('Current password');
    const next = page.getByLabel('New password');
    const again = page.getByLabel('Confirm password');
    await current.fill('password');
    await next.fill('short');
    await again.fill('other');
    await page.locator('[data-test="update-password-button"]').click();
    await expect(
        page.getByText('must be at least 8 characters.'),
    ).toContainText('confirmation does not match');
    await expect(next).toHaveValue('');
    await expect(current).toHaveValue('password');

    // A wrong current password is emptied.
    await current.fill('not-my-password');
    await next.fill('long-enough');
    await again.fill('long-enough');
    await page.locator('[data-test="update-password-button"]').click();
    await expect(page.getByText('The password is incorrect.')).toBeVisible();
    await expect(current).toHaveValue('');
});
