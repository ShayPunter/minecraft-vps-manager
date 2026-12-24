import type { Page } from '@playwright/test';
import { expect, test } from './fixtures';
import { totp } from './totp';

// Card 5432: the 2FA challenge's code input (vue-input-otp) takes a typed and a pasted
// code. Each seeded user has its own secret and signs in once: Fortify refuses a code
// anyone used in the last minute.

/** E2ESeeder::TOTP_SECRETS. */
const SECRETS = {
    typed: 'JBSWY3DPEHPK3PXP',
    pasted: 'KRSXG5CTMVRXEZLU',
};

async function toChallenge(page: Page, email: string): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(email);
    await page.getByLabel('Password', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Log in' }).click();
    await expect(page).toHaveURL(/\/two-factor-challenge$/);
}

test('a typed authentication code signs in', async ({ page }) => {
    await toChallenge(page, 'two-factor-typed@example.com');

    await page.locator('#otp').click();
    await page.keyboard.type(totp(SECRETS.typed), { delay: 50 });
    await page.getByRole('button', { name: 'Continue' }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
});

test('a pasted authentication code signs in', async ({ page }) => {
    await toChallenge(page, 'two-factor-pasted@example.com');

    // The whole code arrives in one input event, as a paste does. A real paste would go
    // through the machine's clipboard, which tests leave alone. (vue-input-otp's own paste
    // handler only runs on iOS; elsewhere the browser's paste is an ordinary input.)
    const code = totp(SECRETS.pasted);
    await page.locator('#otp').click();
    await page.keyboard.insertText(code);
    await expect(page.locator('#otp')).toHaveValue(code);
    await page.getByRole('button', { name: 'Continue' }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
});
