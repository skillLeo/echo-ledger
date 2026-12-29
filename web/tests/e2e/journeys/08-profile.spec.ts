import type { Locator, Page } from '@playwright/test';
import { checkScreen, expect, openTimed, settle, test } from '../support/fixtures';
import { solidPng } from '../support/images';

test.use({ who: 'free' });

test('profile: change the name and the initials colour; they stay after a reload', async ({ page }, testInfo) => {
    await openTimed(page, '/app/settings/profile');
    await checkScreen(page, testInfo, 'profile-1');

    const name = page.locator('.fi-main input[type=text]').first();
    const newName = `Hina ${testInfo.project.name.split('-')[0]}`;
    await name.fill(newName);
    // The form saves with Enter or its Save button (it appears once something changed). Reload only once the server
    // has answered the save, which carries the new name.
    const saved = page.waitForResponse((r) => r.url().includes('/livewire') && (r.request().postData() ?? '').includes(newName), { timeout: 30_000 });
    await name.press('Enter');
    await saved;
    await settle(page);
    await page.reload();
    await settle(page);
    await expect(page.locator('.fi-main input[type=text]').first()).toHaveValue(newName);
});

test('profile: the language switch turns the console to Urdu (right to left) and back', async ({ page, language }) => {
    await page.goto('/app/settings/profile');
    const other = language === 'ur' ? 'en' : 'ur';
    await page.locator(`.fi-main button[lang="${other}"], .fi-main [role=radio][lang="${other}"], .fi-main button:has-text("${other === 'ur' ? 'اردو' : 'English'}")`).first().click();
    await expect(page.locator('html')).toHaveAttribute('dir', other === 'ur' ? 'rtl' : 'ltr', { timeout: 15_000 });
    // The switch reloads the page: a press before its scripts listen does nothing, and leaves the account in the other
    // language for the tests after this one.
    await settle(page);
    await page.locator(`.fi-main button[lang="${language}"], .fi-main button:has-text("${language === 'ur' ? 'اردو' : 'English'}")`).first().click();
    await expect(page.locator('html')).toHaveAttribute('dir', language === 'ur' ? 'rtl' : 'ltr', { timeout: 15_000 });
});

test('settings on a phone: the list is in the page, and its search keeps the field while one types', async ({ page, language }, testInfo) => {
    test.skip(!testInfo.project.name.startsWith('phone'), 'a computer has the list in the panel');
    await page.goto('/app/settings');
    await settle(page);
    const field = page.locator('[data-settings-search]:visible');
    await expect(page.locator('.el-settings-nav [data-nav]:visible').first()).toBeVisible();

    const word = language === 'ur' ? 'زبان' : 'password';
    await field.tap();
    await page.keyboard.type(word, { delay: 110 });
    await expect(page.locator('.el-settings')).toHaveAttribute('data-mode', 'search');
    await expect(field).toHaveValue(word);
    await expect(field).toBeFocused();
    await expect(page.locator('#el-set-results a').first()).toBeVisible();

    await page.locator('.el-set-clear').tap();
    await expect(field).toHaveValue('');
    await expect(page.locator('.el-settings-nav [data-nav]:visible').first()).toBeVisible();
});

/** The colour in the middle of a canvas or picture on the page, or null when there is none or it has not loaded. */
async function middle(target: Locator): Promise<[number, number, number] | null> {
    if ((await target.count()) === 0) return null;
    return target.first().evaluate((node) => {
        const canvas = document.createElement('canvas');
        const source = node as HTMLCanvasElement | HTMLImageElement;
        const width = source instanceof HTMLImageElement ? source.naturalWidth : source.width;
        const height = source instanceof HTMLImageElement ? source.naturalHeight : source.height;
        if (!width || !height) return null;
        canvas.width = width;
        canvas.height = height;
        const context = canvas.getContext('2d');
        if (!context) return null;
        context.drawImage(source, 0, 0);
        const [r, g, b] = context.getImageData(Math.floor(width / 2), Math.floor(height / 2), 1, 1).data;
        return [r, g, b] as [number, number, number];
    });
}

const RED: [number, number, number] = [200, 40, 40];
const BLUE: [number, number, number] = [40, 60, 200];
const near = (seen: [number, number, number] | null, want: [number, number, number]) =>
    seen !== null && seen.every((value, i) => Math.abs(value - want[i]) <= 40);

// The photo journeys change the account's picture: the sweep account's, which no picture test reads.
test.describe('profile photo', () => {
    test.use({ who: 'sweep' });
    test.describe.configure({ mode: 'serial' });

    const openDialog = async (page: Page) => {
        await page.goto('/app/settings/profile');
        await page.locator('.fi-main button[wire\\:click="mountAction(\'changePhoto\')"]').last().click();
        const dialog = page.locator('.fi-modal-window:visible');
        // The picker (FilePond) takes files once it has started: its drop area shows then.
        await expect(dialog.locator('.filepond--drop-label')).toBeVisible({ timeout: 15_000 });
        return dialog;
    };
    const choose = (dialog: Locator, file: { name: string; mimeType: string; buffer: Buffer }) =>
        dialog.locator('input.filepond--browser').setInputFiles(file);
    const avatar = (page: Page) => page.locator('.fi-main .v2-profile-avatar img, .fi-main img.el-profile-avatar');
    const save = (dialog: Locator) => dialog.locator('.fi-modal-footer-actions button:not([x-on\\:click="close()"])').first();

    // The preview's own check, apart from the steps after it (it was BW-18).
    test('BW-18: the chosen picture shows in the dialog before Save', async ({ page }, testInfo) => {
        const dialog = await openDialog(page);
        await choose(dialog, { name: 'red.png', mimeType: 'image/png', buffer: solidPng(RED) });
        await expect.poll(async () => near(await middle(dialog.locator('.filepond--item canvas, .filepond--item img')), RED), { message: 'the preview shows the red picture', timeout: 10_000 })
            .toBe(true);
        // The picture once the upload is done: mid-upload its percentage differs from run to run.
        await expect(dialog.locator('.filepond--item')).toHaveAttribute('data-filepond-item-state', /idle|complete/, { timeout: 10_000 });
        await checkScreen(page, testInfo, 'profile-2-photo-preview');
    });

    test('add a photo and Save: the avatar shows it; change it; remove it', async ({ page }) => {
        let dialog = await openDialog(page);
        await choose(dialog, { name: 'red.png', mimeType: 'image/png', buffer: solidPng(RED) });
        await expect(dialog.locator('.filepond--item')).toHaveAttribute('data-filepond-item-state', /idle|complete/, { timeout: 10_000 });

        // Save: the avatar is the picture now.
        await save(dialog).click();
        await expect(dialog).toBeHidden({ timeout: 15_000 });
        await expect.poll(() => middle(avatar(page)), { message: 'the avatar shows the saved picture', timeout: 15_000 }).not.toBeNull();
        expect(near(await middle(avatar(page)), RED)).toBe(true);
        const first = await avatar(page).first().getAttribute('src');

        // Change: another picture replaces it.
        dialog = await openDialog(page);
        await choose(dialog, { name: 'blue.png', mimeType: 'image/png', buffer: solidPng(BLUE) });
        await expect(dialog.locator('.filepond--item')).toHaveAttribute('data-filepond-item-state', /idle|complete/, { timeout: 10_000 });
        await save(dialog).click();
        await expect(dialog).toBeHidden({ timeout: 15_000 });
        await expect.poll(async () => near(await middle(avatar(page)), BLUE), { message: 'the avatar shows the new picture', timeout: 15_000 }).toBe(true);
        expect(await avatar(page).first().getAttribute('src')).not.toBe(first);

        // Remove: the initials come back.
        await page.locator('.fi-main [wire\\:click="mountAction(\'removePhoto\')"]').click();
        const confirm = page.locator('.fi-modal-window:visible');
        await confirm.locator('.fi-modal-footer-actions button:not([x-on\\:click="close()"])').first().click();
        await expect(avatar(page)).toHaveCount(0, { timeout: 15_000 });
        await expect(page.locator('.fi-main .v2-profile-avatar, .fi-main .el-profile-avatar.is-initials').first()).toBeVisible();
    });

    test('a picture over 5 MB and a file that is not a picture are refused', async ({ page }) => {
        for (const file of [
            { name: 'big.png', mimeType: 'image/png', buffer: Buffer.concat([solidPng(RED), Buffer.alloc(5 * 1024 * 1024 + 1024)]) },
            { name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('not a picture') },
        ]) {
            const dialog = await openDialog(page);
            await choose(dialog, file);
            // The picker refuses it (FilePond marks the file invalid and says why), and Save keeps nothing.
            const refused = dialog.locator('.filepond--item[data-filepond-item-state*="invalid"], .filepond--item[data-filepond-item-state*="error"]');
            const accepted = dialog.locator('.filepond--item');
            await expect.poll(async () => (await refused.count()) > 0 || (await accepted.count()) === 0, { message: `${file.name} is refused`, timeout: 10_000 }).toBe(true);
            await save(dialog).click();
            await expect(dialog, `${file.name}: the dialog stays open`).toBeVisible();
            await page.keyboard.press('Escape');
            await expect(avatar(page), `${file.name}: no photo saved`).toHaveCount(0);
        }
    });
});
