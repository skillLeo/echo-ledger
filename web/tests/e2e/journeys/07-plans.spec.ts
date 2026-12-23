import { accounts, statePath } from '../support/accounts';
import { appears, checkScreen, expect, openTimed, settle, test } from '../support/fixtures';
import { freshCode, oneAtATime, signInWithPassword } from '../support/sign-in';
import { say } from '../support/words';

/** A 1x1 PNG standing in for a bank receipt screenshot. */
const RECEIPT = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');

// Its own account (people.buyer), signed in here: it ends the journey on Pro.
test.use({ who: 'visitor' });
// Up to a few minutes more when other projects' staff are typing the admin's codes (oneAtATime).
test.describe.configure({ mode: 'serial', timeout: 420_000 });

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
    // The reference is new on each run: its box and the line under it that repeats it.
    await checkScreen(page, testInfo, 'plans-3-pay', {
        mask: ['.fi-main code, [data-reference]', '.el-copy-value', '.el-set-section:has(.el-copy-value) .el-set-foot'],
    });

    await page.locator('.fi-main a[href$="/receipt"]').first().click();
    // A file given before the page's scripts listen is never uploaded: wait for the page to load first.
    await expect(page).toHaveURL(/\/receipt$/);
    await settle(page);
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
    const approve = modal.locator('button[type=submit], button.fi-color-primary, button.fi-color-success').last();
    // Staff confirm it's them before a plan changes: the admin, with two-step on, by a code from the authenticator app
    // (one test at a time: the app takes each code once, each newer than the last), unless this browser just did.
    const code = modal.locator('input[autocomplete="one-time-code"]');
    const secret = people.admin.totp;
    if (secret && (await appears(code, 3_000))) {
        await oneAtATime(secret, async () => {
            await code.fill(await freshCode(admin, secret));
            await approve.click();
            await expect(row).toHaveCount(0, { timeout: 15_000 });
        });
    } else {
        const password = modal.locator('input[type=password]');
        if (await appears(password, 1_000)) await password.fill(people.admin.password);
        await approve.click();
        await expect(row).toHaveCount(0, { timeout: 15_000 });
    }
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
