import { expect, logIn, logOut, test } from './fixtures';
import { totp } from './totp';

// Turning 2FA on and off (#6760), on a screen like a small iPhone's.
test.use({ viewport: { width: 375, height: 553 } });

test('2FA is set up on a small phone, and turned off only after a question', async ({
    page,
}) => {
    test.slow();
    await logIn(page, 'shell-setup@example.com');
    await page.goto('/settings/security');
    await page.getByLabel('Password', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Confirm password' }).click();
    await expect(page).toHaveURL(/\/settings\/security$/);

    await page.getByRole('button', { name: 'Enable 2FA' }).click();
    const dialog = page.getByRole('dialog');
    const key = dialog.locator('[data-test="two-factor-key"] input');
    const qrCode = dialog.locator('svg[width="192"]');
    await expect(key).toBeVisible();
    await expect(qrCode).toBeVisible();

    // The key is above the QR code, and the window fits on the screen and scrolls.
    const box = (await dialog.boundingBox())!;
    expect(box.y).toBeGreaterThanOrEqual(0);
    expect(box.y + box.height).toBeLessThanOrEqual(553);
    expect((await key.boundingBox())!.y).toBeLessThan(
        (await qrCode.boundingBox())!.y,
    );
    await expect(key).toBeInViewport({ ratio: 1 });
    await qrCode.scrollIntoViewIfNeeded();
    await expect(qrCode).toBeInViewport({ ratio: 0.9 });

    const secret = await key.inputValue();
    await dialog.getByRole('button', { name: 'Continue' }).click();
    await dialog.locator('#otp').click();
    await page.keyboard.type(totp(secret), { delay: 50 });
    await dialog.getByRole('button', { name: 'Confirm' }).click();

    // On: it says so, and the recovery codes are open.
    await expect(
        page.getByText('Two-factor authentication is on.'),
    ).toHaveCount(1);
    const codes = page.getByRole('group', { name: 'Recovery codes' });
    await expect(page.locator('[data-test="save-codes-now"]')).toContainText(
        'Save these now.',
    );
    await expect(codes.locator('> div')).toHaveCount(8);
    await expect(codes).toBeFocused();

    // Hidden codes aren't on the page at all.
    await page.getByRole('button', { name: 'Hide recovery codes' }).click();
    await expect(codes).toHaveCount(0);

    // Off: only after a question.
    await page.locator('[data-test="disable-two-factor"]').click();
    await expect(
        dialog.getByRole('heading', {
            name: 'Turn off two-factor authentication?',
        }),
    ).toBeVisible();
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(dialog).toHaveCount(0);
    await page.reload();
    await page.locator('[data-test="disable-two-factor"]').click();
    await page.locator('[data-test="confirm-disable-two-factor"]').click();
    await expect(
        page.getByText('Two-factor authentication is off.'),
    ).toHaveCount(1);
    await expect(dialog).toHaveCount(0);
    await expect(
        page.getByRole('button', { name: 'Enable 2FA' }),
    ).toBeVisible();

    // The password alone signs in again.
    await logOut(page);
    await logIn(page, 'shell-setup@example.com');
});
