import { expect, test } from './fixtures';

// An old share link or a typo (#6745): the app's own page, light and dark, with a way out.
for (const theme of ['light', 'dark'] as const) {
    test(`an unknown address leads back to the servers (${theme})`, async ({
        page,
        consoleErrors,
    }) => {
        await page.emulateMedia({ colorScheme: theme });
        await page.setViewportSize({ width: 390, height: 844 });
        const response = await page.goto(`/s/${'a'.repeat(40)}`);
        expect(response?.status()).toBe(404);
        // Chrome logs every 404 page as an error; nothing else may be wrong.
        expect(consoleErrors.splice(0)).toHaveLength(1);

        await expect(
            page.getByRole('heading', { name: "This page doesn't exist" }),
        ).toBeVisible();
        await expect(page.getByText('ask them for a new one.')).toBeVisible();
        await expect(page.locator('body')).toHaveCSS(
            'background-color',
            theme === 'dark' ? 'rgb(10, 10, 10)' : 'rgb(255, 255, 255)',
        );
        await page.getByRole('link', { name: 'See the servers' }).click();
        await expect(page).toHaveURL(/\/$/);
    });
}
