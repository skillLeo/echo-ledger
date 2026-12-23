import { appears, checkScreen, expect, openTimed, settle, test } from '../support/fixtures';
import { freshCode, signInWithPassword } from '../support/sign-in';

// Its own account (people.guard): turning on two-step sign-in and "sign out everywhere" would otherwise end the
// sessions other journeys run with. Each test signs in for itself; the steps run in order.
test.use({ who: 'visitor' });
test.describe.configure({ mode: 'serial', timeout: 300_000 });

let secret = '';

test('the security page shows two-step sign-in, passkeys, signed-in browsers and sign-in activity', async ({ page, people }, testInfo) => {
    await signInWithPassword(page, people.guard);
    await openTimed(page, '/app/settings/security');
    // The page scrolls to its security part as it opens, and a part above still grows a little after that, so where
    // the part lands varies by a line: the picture is taken at the bottom of the page, where the part ends.
    await settle(page);
    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
    await checkScreen(page, testInfo, 'security-1', { mask: ['.el-set-row:has(time)'] });
    await openTimed(page, '/app/settings/security/activity');
    await expect(page.locator('.fi-ta-row, tr').first()).toBeVisible();
    await checkScreen(page, testInfo, 'security-2-activity', { mask: ['.fi-ta-content-ctn, .fi-ta-content', '.fi-pagination-overview, .fi-pagination-items'] });
});

test('turn on two-step sign-in with an authenticator app; sign-in then asks for its code', async ({ page, browser, people }, testInfo) => {
    await signInWithPassword(page, people.guard);
    await page.goto('/app/settings/security');
    await page.locator('button[wire\\:click="setUpTwoStep"]').click();
    const modal = page.locator('.fi-modal-window:visible');
    await expect(modal).toBeVisible();
    // "Confirm it's you" first, unless the password was given a moment ago.
    const confirm = modal.locator('input[type=password]:visible');
    if (await appears(confirm, 4_000)) {
        await confirm.fill(people.guard.password);
        await modal.locator('.fi-modal-footer-actions button:not([x-on\\:click="close()"])').first().click();
    }
    // Then a wizard: the QR code and a code from the app, Next, the recovery codes, "Enable authenticator app".
    const secretText = modal.locator('.fi-copyable').filter({ hasText: /^\s*[A-Z2-7]{16,}\s*$/ }).first();
    await expect(secretText).toBeVisible();
    secret = (await secretText.innerText()).trim();
    await checkScreen(page, testInfo, 'security-3-two-step', { mask: ['.fi-modal-window img, .fi-modal-window svg, .fi-modal-window .fi-copyable'] });
    await modal.locator('input[autocomplete="one-time-code"]').first().fill(await freshCode(page, secret));
    await modal.locator('button[wire\\:target*="nextStep"]:visible').click();

    await expect(modal).toContainText(/[A-Za-z0-9]{10}-[A-Za-z0-9]{10}/, { timeout: 15_000 });
    await checkScreen(page, testInfo, 'security-4-recovery-codes', { mask: ['.fi-modal-window .fi-sc-text, .fi-modal-window code, .fi-modal-window li'] });
    const password = modal.locator('input[type=password]:visible');
    if (await appears(password, 2_000)) await password.fill(people.guard.password);
    await modal.locator('button[wire\\:click="callMountedAction"]:visible').click();
    await expect(page.locator('.fi-modal-window:visible')).toHaveCount(0, { timeout: 15_000 });

    const fresh = await browser.newContext();
    const other = await fresh.newPage();
    await signInWithPassword(other, { ...people.guard, totp: secret });
    await expect(other).not.toHaveURL(/login/);
    await fresh.close();
});

test('sign out everywhere ends the other browsers', async ({ page, browser, people }) => {
    test.skip(!secret, 'needs the two-step sign-in from the previous test');
    const account = { ...people.guard, totp: secret };
    const elsewhere = await browser.newContext();
    const other = await elsewhere.newPage();
    await signInWithPassword(other, account);
    await signInWithPassword(page, account);
    await page.goto('/app/settings/security');
    await page.locator(`button[wire\\:click="mountAction('signOutEverywhere')"]`).click();
    const modal = page.locator('.fi-modal-window:visible');
    const password = modal.locator('input[type=password]');
    if (await appears(password, 4_000)) await password.fill(people.guard.password);
    await modal.locator('.fi-modal-footer-actions button:not([x-on\\:click="close()"])').first().click();
    await settle(page);
    // The other browser may already be on its way to the sign-in page by itself (its page checks in the background),
    // which cancels this visit: either way it must end there.
    await other.goto('/app/sessions').catch(() => {});
    await expect(other).toHaveURL(/\/app\/login/, { timeout: 15_000 });
    await elsewhere.close();
});
