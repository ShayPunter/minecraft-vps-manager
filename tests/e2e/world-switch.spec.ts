import { expect, logIn, openSection, test, uploadZip } from './fixtures';
import { ensureWorldStorage, startAndStop } from './updates';
import { zip } from './zip';

// A wrong upload doesn't cost the played world (#6731). Its own admin (Fortify's login limit).

test('an admin uploads the wrong zip, plays on, and switches back to the played world', async ({
    page,
}) => {
    test.slow();
    await logIn(page, 'worlds-admin@example.com');
    await ensureWorldStorage(page);

    await page.goto('/admin/servers/create');
    await page.getByLabel('Name').fill('Mist');
    await page.getByLabel('Slug').fill('mist');
    await page.getByLabel('Software').selectOption('custom');
    await page.getByLabel('Java version').selectOption('21');
    await page.locator('[data-test="save-server"]').click();
    await expect(page.getByText('Created Mist.')).toBeVisible();
    await startAndStop(page, 'Mist', 'mist');

    await page.goto('/admin/servers/mist/edit');
    await openSection(page, 'world');
    const archives = page.locator('[data-test="archives"] li');
    await expect(archives).toHaveCount(1);
    const played = await archives
        .first()
        .getByRole('link', { name: /^Download / })
        .getAttribute('href');
    const row = page.locator('[data-test="archives"] li').filter({
        has: page.locator(`a[href="${played}"]`),
    });

    // It asks first, and Cancel changes nothing.
    const photos = {
        name: 'holiday-photos.zip',
        mimeType: 'application/zip',
        buffer: zip({ 'cat.jpg': 'meow' }),
    };
    const question = page.locator('[data-test="replace-world"]');
    await uploadZip(page, photos);
    await expect(question).toContainText('Replace the world saved on');
    await expect(question).toContainText("It's kept");
    await question.getByRole('button', { name: 'Cancel' }).click();
    await expect(question).toBeHidden();
    await expect(archives).toHaveCount(1);

    await uploadZip(page, photos);
    await question.locator('[data-test="confirm-replace"]').click();
    await expect(
        page.getByText(/The world from before is kept\. It has no level\.dat/),
    ).toBeVisible();
    await expect(archives).toHaveCount(2);
    await expect(
        archives.first().locator('[data-test="archive-no-level"]'),
    ).toBeVisible();
    await expect(row).toContainText('kept: replaced by another world');

    // Three more saves would have pushed it out.
    for (let i = 0; i < 3; i++) {
        await startAndStop(page, 'Mist', 'mist');
    }

    await page.goto('/admin/servers/mist/edit');
    await openSection(page, 'world');
    await expect(archives).toHaveCount(4);
    await row.getByRole('button', { name: /^Use this world/ }).click();
    await page.locator('[data-test="confirm-use-world"]').click();
    await expect(page.getByText(/Mist starts with .* next time/)).toBeVisible();
    await expect(row).toContainText('current');
    await expect(row).not.toContainText('kept:');
    await expect(row.getByRole('button')).toHaveCount(0);

    // The one it left goes for good, after a question (#6842). The current one has no button for it.
    const wrong = archives.filter({
        hasText: 'kept: replaced by another world',
    });
    await expect(wrong).toHaveCount(1);
    const before = await archives.count();
    await wrong.getByRole('button', { name: /^Delete this world/ }).click();
    const sure = page.locator('[data-test="delete-world"]');
    await expect(sure).toContainText('Delete the world saved on');
    await expect(sure).toContainText(/-save\.zip, \d+ KB/);
    await expect(sure).toContainText("This can't be undone.");
    await sure.getByRole('button', { name: 'Cancel' }).click();
    await expect(archives).toHaveCount(before);
    await wrong.getByRole('button', { name: /^Delete this world/ }).click();
    await sure.locator('[data-test="confirm-delete-archive"]').click();
    await expect(
        page.getByText(/^Deleted .*-save\.zip for good\./),
    ).toBeVisible();
    await expect(wrong).toHaveCount(0);
    await expect(archives).toHaveCount(before - 1);
    await expect(row).toContainText('current');

    // Its next start and stop work with it.
    await startAndStop(page, 'Mist', 'mist');
});
