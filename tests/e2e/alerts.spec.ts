import { expect, logIn, test } from './fixtures';

// Admin → Alerts (#6545). APP_ENV=e2e posts nothing (FakeAlertWebhook): a host with "private" in
// it is a private address, and a path with "gone" in it answers 404.

test('an admin saves a webhook, tests it and removes it', async ({ page }) => {
    await logIn(page, 'alerts-admin@example.com');
    await page.getByRole('link', { name: 'Alerts', exact: true }).click();
    const status = page.locator('[data-test="webhook-status"]');
    await expect(status).toHaveText('Webhook: none');
    await expect(page.locator('[data-test="test-webhook"]')).toHaveCount(0);

    const address = page.getByLabel('Webhook address');
    const save = page.locator('[data-test="save-webhook"]');
    await address.fill('https://private.example.com/hook');
    await save.click();
    await expect(
        page.getByText('points at a private or local address'),
    ).toBeVisible();

    await address.fill('https://discord.com/api/webhooks/1/gone');
    await save.click();
    await expect(status).toContainText('discord.com');
    await expect(address).toHaveValue('');
    await page.locator('[data-test="test-webhook"]').click();
    await expect(page.locator('[data-test="test-error"]')).toContainText(
        "The test alert didn't arrive. discord.com says there's no such webhook",
    );

    await address.fill('https://hooks.example.com/in/s3cret');
    await save.click();
    await expect(status).toContainText('hooks.example.com');
    await page.locator('[data-test="test-webhook"]').click();
    await expect(
        page.getByText('The test alert arrived at hooks.example.com.'),
    ).toBeVisible();

    await page.reload();
    expect(await page.content()).not.toContain('s3cret');
    await page.locator('[data-test="remove-webhook"]').click();
    await expect(status).toHaveText('Webhook: none');
});
