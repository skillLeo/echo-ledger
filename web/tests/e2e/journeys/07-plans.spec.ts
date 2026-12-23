import { accounts, statePath } from '../support/accounts';
import { appears, checkScreen, expect, openTimed, settle, test } from '../support/fixtures';
import { signInWithPassword } from '../support/sign-in';
import { say } from '../support/words';

/** A 1x1 PNG standing in for a bank receipt screenshot. */
const RECEIPT = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');

// Its own account (people.buyer), signed in here: it ends the journey on Pro.
test.use({ who: 'visitor' });
test.describe.configure({ mode: 'serial', timeout: 300_000 });

test('Free → Pro: request, pay, send the receipt; staff approve; the plan is Pro', async ({ page, browser, people, language }, testInfo) => {
    await signInWithPassword(page, people.buyer);
    await openTimed(page, '/app/settings/plan');
    await checkScreen(page, testInfo, 'plans-1-free');

    await openTimed(page, '/app/settings/plan/upgrade');
    await page.locator(`button[wire\\:click="choose('pro')"]`).click();
    await checkScreen(page, testInfo, 'plans-2-choose');
    await page.locator('.fi-main button[type=submit], .fi-main button[wire\\:click="submit"]').filter({ hasText: /Pro/ }).first().click();
    await expect(page).toHaveURL(/\/app\/settings\/plan\/requests\/[0-9a-z]{26}\/pay/);
    const reference = (await page.locator('.fi-main').innerText()).match(/EL-[A-Z0-9]{6}/)?.[0];
    expect(reference, 'a payment reference').toBeTruthy();
    await checkScreen(page, testInfo, 'plans-3-pay', { mask: ['.fi-main code, [data-reference]'] });

    await page.locator('.fi-main a[href$="/receipt"]').first().click();
    await page.locator('input[type=file]').first().setInputFiles({ name: 'receipt.png', mimeType: 'image/png', buffer: RECEIPT });
    await expect(page.locator('.fi-main a[href*="/account-media/payment-proofs/"]').first()).toBeVisible();
    await checkScreen(page, testInfo, 'plans-4-receipt');
    await page.locator('.fi-main button[wire\\:click="send"]').click();
    await expect(page).toHaveURL(/\/app\/settings\/plan\/requests\/[0-9a-z]{26}$/);
    await checkScreen(page, testInfo, 'plans-5-in-review', { mask: ['.fi-main code'] });

    // Staff approve it in the admin panel.
    const staff = await browser.newContext({ storageState: statePath(accounts().admin), viewport: { width: 1440, height: 900 } });
    const admin = await staff.newPage();
    await admin.goto('/admin/upgrade-requests');
    const row = admin.locator('.fi-ta-row, tr').filter({ hasText: reference! });
    await expect(row).toBeVisible();
    await row.locator('button[wire\\:click*="approve"]').click();
    const modal = admin.locator('.fi-modal-window:visible');
    await expect(modal).toBeVisible();
    const proof = modal.locator('input[type=password]');
    if (await appears(proof, 3_000)) await proof.fill(people.admin.password);
    await modal.locator('button[type=submit], button.fi-color-primary, button.fi-color-success').last().click();
    await expect(row).toHaveCount(0, { timeout: 15_000 });
    await staff.close();

    await page.goto('/app/settings/plan');
    await settle(page);
    await expect(page.locator('.fi-main')).toContainText(new RegExp(`${say(language, 'Pro plan')}|Pro`));
    await expect(page.locator('.fi-main')).toContainText(/600/);
});

test.describe('on Pro', () => {
    test.use({ who: 'pro' });

    test('Pro → Free: "Change plan" offers the lower plan and says when it starts', async ({ page, language }, testInfo) => {
        await openTimed(page, '/app/settings/plan');
        const change = page.locator('.fi-main a[href*="/app/settings/plan/upgrade?plan=free"]');
        await expect(change).toBeVisible();
        await checkScreen(page, testInfo, 'plans-6-pro');
        await change.click();
        await expect(page).toHaveURL(/plan=free/);
        await settle(page);
        await expect(page.locator('.fi-main')).toContainText(new RegExp(say(language, 'Free')));
        // The button that asks for the change (not pressed here: the other journeys use this account as Pro).
        await expect(page.locator('.fi-main button[type=submit], .fi-main button[wire\\:click="submit"]').first()).toBeVisible();
        await checkScreen(page, testInfo, 'plans-7-change-to-free');
    });
});
