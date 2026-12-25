import type { Page } from '@playwright/test';
import { expect, logIn, test } from './fixtures';
import { axe, openWithServers, server } from './shell';

// Screen readers, keyboards and touch (#6758, #6767).

async function checkPage(page: Page, path: string): Promise<void> {
    if (new URL(page.url()).pathname !== path) {
        await page.goto(path);
    }
    await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1);
    await expect(page.getByRole('main')).toHaveCount(1);
    expect(await axe(page), path).toEqual([]);
}

test('signing in: names, structure, errors and the keyboard', async ({
    page,
}) => {
    await checkPage(page, '/');
    await checkPage(page, '/forgot-password');
    await checkPage(page, '/login');

    // Tab: email, password, show password.
    const email = page.getByLabel('Email address');
    const password = page.getByLabel('Password', { exact: true });
    await expect(email).toBeFocused();
    await page.keyboard.type('nobody@example.com');
    await page.keyboard.press('Tab');
    await expect(password).toBeFocused();
    await page.keyboard.type('wrong-password');
    await page.keyboard.press('Tab');
    await expect(
        page.getByRole('button', { name: 'Show password' }),
    ).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(password).toHaveAttribute('type', 'text');

    // A refusal: announced, tied to its field, and that field gets the focus.
    await page.getByRole('button', { name: 'Log in' }).click();
    await expect(page.getByRole('alert')).toContainText('do not match');
    await expect(email).toHaveAttribute('aria-invalid', 'true');
    await expect(email).toHaveAccessibleDescription(/do not match/);
    await expect(email).toBeFocused();
    await expect(password).not.toHaveAttribute('aria-invalid', 'true');
});

test('the reset link message is a status, there before it has text', async ({
    page,
}) => {
    await page.goto('/forgot-password');
    const status = page.locator('div[role="status"]');
    await expect(status).toHaveCount(1);
    await expect(status).toHaveText('');
    await page.getByLabel('Email address').fill('shell-player@example.com');
    await page
        .locator('[data-test="email-password-reset-link-button"]')
        .click();
    await expect(status).toContainText('emailed');
});

test('the 2FA fields have names', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Email address').fill('two-factor-named@example.com');
    await page.getByLabel('Password', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Log in' }).click();
    await expect(page).toHaveURL(/\/two-factor-challenge$/);

    const code = page.getByRole('textbox', { name: 'Authentication code' });
    await expect(code).toBeVisible();
    await checkPage(page, '/two-factor-challenge');
    await code.fill('000000');
    await page.getByRole('button', { name: 'Continue' }).click();
    await expect(page.getByRole('alert')).toBeVisible();
    await expect(code).toHaveAttribute('aria-invalid', 'true');
    await expect(code).toBeFocused();

    await page
        .getByRole('button', { name: 'log in with a recovery code' })
        .click();
    await expect(page.getByLabel('Recovery code')).toBeFocused();
    await checkPage(page, '/two-factor-challenge');
});

test('settings and admin pages: names and structure', async ({ page }) => {
    test.slow();
    await logIn(page, 'shell-axe@example.com');
    await openWithServers(page, '/dashboard', [
        server(),
        server({
            id: 9002,
            name: 'Skyblock',
            slug: 'skyblock',
            status: 'online',
            status_label: 'Online',
            address: 'skyblock.example.com',
            can_start: false,
            can_stop: true,
        }),
    ]);
    await checkPage(page, '/dashboard');
    const menu = page.getByRole('navigation', { name: 'Main' });
    await expect(menu.getByRole('link', { name: 'Servers' })).toBeVisible();

    await checkPage(page, '/settings/appearance');
    const dark = page.getByRole('button', { name: 'Dark' });
    await expect(dark).toHaveAttribute('aria-pressed', 'false');
    await dark.click();
    await expect(dark).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByRole('button', { name: 'System' })).toHaveAttribute(
        'aria-pressed',
        'false',
    );

    for (const path of [
        '/settings/profile',
        '/admin/servers',
        '/admin/servers/create',
        '/admin/users',
        '/admin/users/create',
        '/admin/world-storage',
        '/admin/dns',
        '/admin/alerts',
    ]) {
        await checkPage(page, path);
    }

    // Save keeps the focus, though it's off while the form is being sent.
    await page.goto('/settings/profile');
    const save = page.locator('[data-test="update-profile-button"]');
    await save.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByText('Profile updated.')).toBeVisible();
    await expect(save).toBeFocused();

    // Password managers.
    await page.goto('/.well-known/change-password');
    await page.getByLabel('Password', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Confirm password' }).click();
    await expect(page).toHaveURL(/\/settings\/security$/);
    await checkPage(page, '/settings/security');
    await page.getByRole('button', { name: 'Enable 2FA' }).click();
    await expect(page.getByLabel('Setup key', { exact: true })).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Copy the setup key' }),
    ).toBeVisible();
    expect(await axe(page), '2FA setup').toEqual([]);
});

test('on a phone, the buttons people tap are 44 px high', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await logIn(page, 'shell-touch@example.com');
    await openWithServers(page, '/dashboard', [
        server(),
        server({
            id: 9002,
            name: 'Skyblock',
            slug: 'skyblock',
            status: 'online',
            status_label: 'Online',
            address: 'skyblock.example.com',
            can_start: false,
            can_stop: true,
        }),
    ]);
    const tall = async (name: string, role: 'button' | 'link' = 'button') => {
        const target = page.getByRole(role, { name, exact: true });
        await expect(target).toBeVisible();
        expect(
            (await target.boundingBox())!.height,
            name,
        ).toBeGreaterThanOrEqual(44);
    };
    await tall('Start Friday Survival');
    await tall('Stop Skyblock');
    await tall('Copy the address of Skyblock');
    await tall('Toggle sidebar');
    await page.getByRole('button', { name: 'Toggle sidebar' }).click();
    await expect(page.getByRole('dialog', { name: 'Menu' })).toBeVisible();
    await tall('Dashboard', 'link');
    await tall('Close');
});
