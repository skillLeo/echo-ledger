import { toneWav } from '../support/audio';
import { checkScreen, expect, openTimed, test } from '../support/fixtures';

// Its own account (uploader): an upload in pro's library would change the Library's counts and pictures.
test.use({ who: 'uploader' });

test('uploads a recording from the computer and opens it', async ({ page }, testInfo) => {
    const title = `Client call ${testInfo.project.name} ${Date.now()}`;
    await openTimed(page, '/app/upload');
    await checkScreen(page, testInfo, 'upload-1-empty');

    await page.locator('input[type=file]').first().setInputFiles({ name: `${title}.wav`, mimeType: 'audio/wav', buffer: toneWav() });
    // The file is a row of the group from its first second, under its name without the ending.
    const row = page.locator('[data-way]').filter({ hasText: title });
    await expect(row).toBeVisible();
    await checkScreen(page, testInfo, 'upload-2-chosen', { mask: ['[data-way] .v2-row-title'] });

    // "Upload 1 file": the one main button (its words follow the language).
    await page.locator('[data-way-start]').click();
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

test('takes a file off the list again, with the keyboard', async ({ page }, testInfo) => {
    await page.route('**/admin-upload/recordings/*/chunks/*', () => new Promise(() => {}));
    for (const path of ['/app/sessions', '/app/upload']) {
        const title = `Not this one ${testInfo.project.name} ${Date.now()}`;
        await page.goto(path);
        await page.locator('[data-uploader] input[type=file]').first().setInputFiles({ name: `${title}.wav`, mimeType: 'audio/wav', buffer: toneWav() });
        await page.locator('[data-way-start]').click();
        const row = page.locator('[data-way="up"][data-way-id]').filter({ hasText: title });
        await expect(row).toBeVisible();
        await page.waitForTimeout(1_000);
        await row.locator('[data-way-cancel]').focus();
        // The page asks for its list anew, and the keyboard stays near, though the row and its button are gone.
        const anew = page.waitForResponse((r) => r.request().method() === 'POST' && /livewire/.test(r.url()));
        await page.keyboard.press('Enter');
        await expect(row).toHaveCount(0);
        await anew;
        await expect.poll(() => page.evaluate(() => document.activeElement === document.body)).toBe(false);
        await page.goto('/app/sessions');
        await expect(page.locator('.fi-main').getByText(title)).toHaveCount(0);
    }
});

test('says what is true when the tab of an upload is closed, and goes on with the same file', async ({ page, context }, testInfo) => {
    const title = `Closed tab ${testInfo.project.name} ${Date.now()}`;
    const file = { name: `${title}.wav`, mimeType: 'audio/wav', buffer: toneWav() };
    // The sound waits at the door: its recording is there, and nothing of it yet.
    await page.route('**/admin-upload/recordings/*/chunks/*', () => new Promise(() => {}));
    await page.goto('/app/sessions');
    await page.locator('[data-uploader] input[type=file]').first().setInputFiles(file);
    await page.locator('[data-way-start]').click();
    // Until its recording is there (data-way-id) no other tab can know of it.
    await expect(page.locator('[data-way="up"][data-way-id]').filter({ hasText: title })).toBeVisible();
    await expect(page.locator('[data-way-note]')).toBeVisible();

    const other = await context.newPage();
    await other.goto('/app/sessions');
    const row = other.locator('[data-way]').filter({ hasText: title });
    await expect(row).toHaveAttribute('data-way', 'up');
    await page.close();
    // Nobody sends it any more: it says so, with its one button, which asks for the same file, and Needs you has it.
    await expect(row).toHaveAttribute('data-way', 'stopped', { timeout: 20_000 });
    const needs = await context.newPage();
    await expect(async () => {
        await needs.goto('/app/sessions?tab=needs_you');
        await expect(needs.locator('[data-way="stopped"]').filter({ hasText: title })).toBeVisible({ timeout: 3_000 });
    }).toPass({ timeout: 20_000 });
    await needs.close();

    const heading = await other.locator('#v2-way-title span').first().innerText();
    // Another sound under the same name and as large: nothing of it is sent, it is ready to upload beside the stopped one.
    const sent: string[] = [];
    other.on('request', (r) => r.method() === 'POST' && r.url().includes('/admin-upload/recordings') && sent.push(r.url()));
    const choose = async (buffer: Buffer) => {
        const [picker] = await Promise.all([other.waitForEvent('filechooser'), row.and(other.locator('[data-way="stopped"]')).locator('[data-way-again]').click()]);
        await picker.setFiles({ ...file, buffer });
    };
    const another = Buffer.from(file.buffer);
    another[another.length - 1] ^= 1;
    await choose(another);
    await expect(row.and(other.locator('[data-way="chosen"]'))).toHaveCount(1);
    await expect(row.and(other.locator('[data-way="stopped"]'))).toHaveCount(1);
    expect(sent).toEqual([]);
    // Nothing is on its way, so the heading doesn't say so (the same words as over the stopped one alone).
    await expect(other.locator('#v2-way-title span').first()).toHaveText(heading);
    await row.and(other.locator('[data-way="chosen"]')).locator('[data-way-cancel]').click({ force: true });
    await expect(row).toHaveCount(1);

    // The same one goes on by itself.
    await choose(file.buffer);
    await expect(row).toHaveCount(1);
    await expect(row).not.toHaveAttribute('data-way', 'stopped');
    await expect(row.or(other.locator('.v2-lib-row').filter({ hasText: title })).first()).toBeVisible();
});
