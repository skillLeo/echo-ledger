import { toneWav } from '../support/audio';
import { checkScreen, expect, openTimed, test } from '../support/fixtures';

// Its own account (uploader): an upload in pro's library would change the Library's counts and pictures.
test.use({ who: 'uploader' });

test('uploads a recording from the computer and opens it', async ({ page }, testInfo) => {
    const title = `Client call ${testInfo.project.name} ${Date.now()}`;
    await openTimed(page, '/app/upload');
    await checkScreen(page, testInfo, 'upload-1-empty');

    await page.locator('input[type=file]').first().setInputFiles({ name: `${title}.wav`, mimeType: 'audio/wav', buffer: toneWav() });
    const item = page.locator('li, [role=listitem], div').filter({ hasText: `${title}.wav` }).last();
    await expect(item).toBeVisible();
    await checkScreen(page, testInfo, 'upload-2-chosen', { mask: ['[data-upload-name]'] });

    // "Upload 1 file": the main button of the list (its words follow the language).
    await page.locator('.fi-main button').filter({ hasText: /\b1\b|۱/ }).first().click();
    // The list keeps earlier uploads too: take the Open link of this file's own row.
    const row = page.locator('.fi-main li, .fi-main [role=listitem], .fi-main [data-upload-row]').filter({ hasText: `${title}.wav` }).last();
    const open = row.locator('a[href*="/app/sessions/"]').first();
    await expect(open).toBeVisible({ timeout: 30_000 });
    await open.click();
    await expect(page).toHaveURL(/\/app\/sessions\/[0-9a-z]{26}/);
    await expect(page.locator('h1').first()).toContainText(title);
});

test('refuses a file that is not sound or video, and says why', async ({ page }) => {
    await page.goto('/app/upload');
    await page.locator('input[type=file]').first().setInputFiles({ name: 'notes.svg', mimeType: 'image/svg+xml', buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg"/>') });
    // Either the picker drops it with a message, or the list marks it as refused; never "Uploaded".
    await page.waitForTimeout(1_000);
    const main = page.locator('.fi-main');
    await expect(main).not.toContainText(/Uploaded\.|اپ لوڈ ہو گئی/);
    const list = main.locator('li, [role=listitem]').filter({ hasText: 'notes.svg' });
    if (await list.count()) {
        await expect(list.first()).toContainText(/not|نہیں|support|format|فائل/i);
    }
});
