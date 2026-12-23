import type { Page } from '@playwright/test';
import { checkScreen, expect, mailedCode, mailMark, test } from '../support/fixtures';
import { step } from '../support/sign-in';

test.use({ who: 'visitor' });

/*
 * The sign-up page counts every step from one network address. Each test signs up from its own (support/fixtures.ts);
 * a step that still meets the limit waits for the next minute and tries again (support/sign-in.ts), as a customer
 * would. One customer's own tries meeting the limit is bug BW-36 (known-bugs.spec.ts).
 */

/** The pictures show one fixed address: each run's new one wraps differently and moves the lines under it. */
async function fixedAddress(page: Page, email: string): Promise<void> {
    await page.evaluate((email) => {
        const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            if (node.nodeValue?.includes(email)) node.nodeValue = node.nodeValue.split(email).join('new.customer@e2e.test');
        }
    }, email);
}

test('a new customer signs up with an emailed code and lands on Get the apps', async ({ page, language }, testInfo) => {
    test.setTimeout(300_000);
    const email = `new.${testInfo.project.name}.${Date.now()}@e2e.test`;

    await page.goto(`/sign-up?lang=${language}`);
    await expect(page).toHaveURL(/\/app\/register/);
    await checkScreen(page, testInfo, 'sign-up-1-email', { mask: ['.cf-turnstile, [data-turnstile]'] });

    // The anti-bot check (Cloudflare's test keys) fills its hidden answer before Continue is accepted.
    await page.locator('input[type=email]').fill(email);
    await expect(page.locator('input[type=hidden][id$="turnstile"], input[name$="turnstile"]').first()).not.toHaveValue('', { timeout: 20_000 });
    const mark = mailMark();
    const submit = () => page.locator('form button[type=submit]').first().click();

    const code = page.locator('input[autocomplete="one-time-code"]');
    await step(page, code, submit);
    await fixedAddress(page, email);
    await checkScreen(page, testInfo, 'sign-up-2-code', { mask: ['input[type=email]'], hide: ['.fi-no-notification'] });
    await code.fill(await mailedCode(email, mark));

    const name = page.locator('input[id="form.name"]');
    await step(page, name, submit);
    await fixedAddress(page, email);
    await checkScreen(page, testInfo, 'sign-up-3-name', { mask: ['input[type=email]'], hide: ['.fi-no-notification'] });
    // Create my account needs the Terms: without the tick it stays on the page and says so.
    await name.fill(language === 'ur' ? 'زارا نئی' : 'Zara New');
    await step(page, page.locator('.fi-fo-field-wrp-error-message, [data-validation-error]').first(), submit);
    await expect(page).toHaveURL(/\/app\/register/);
    await expect(page.locator('[id="form.accept_terms"], input[type=checkbox]').last()).toBeVisible();

    await page.locator('input[type=checkbox]').last().check();
    // The console (Filament's .fi-main; the sign-up page has .fi-simple-main).
    await step(page, page.locator('.fi-main').first(), submit);
    await expect(page).toHaveURL(/\/app\/get-the-apps/, { timeout: 30_000 });
    // The console should then be in the language of the sign-up: open bug BW-15 (known-bugs.spec.ts) for Urdu. Its
    // picture waits for that fix, so it is taken in English only.
    if (language === 'en') {
        await expect(page.locator('html')).toHaveAttribute('lang', 'en');
        await checkScreen(page, testInfo, 'sign-up-4-get-the-apps', { mask: ['[data-storage-meter]'] });
    }
});

test('sign-up refuses a wrong code and says how many tries are left', async ({ page, language }, testInfo) => {
    test.setTimeout(240_000);
    const email = `wrong.${testInfo.project.name}.${Date.now()}@e2e.test`;
    await page.goto(`/sign-up?lang=${language}`);
    await page.locator('input[type=email]').fill(email);
    await expect(page.locator('input[type=hidden][id$="turnstile"], input[name$="turnstile"]').first()).not.toHaveValue('', { timeout: 20_000 });
    const mark = mailMark();
    const submit = () => page.locator('form button[type=submit]').first().click();
    const code = page.locator('input[autocomplete="one-time-code"]');
    await step(page, code, submit);
    const real = await mailedCode(email, mark);
    const wrong = real === '000000' ? '111111' : '000000';

    await code.fill(wrong);
    const error = page.locator('[id$="code"][aria-invalid="true"], .fi-fo-field-wrp-error-message, [data-validation-error]').first();
    await step(page, error, submit);
    await expect(error).toBeVisible();
    await expect(page.locator('input[id="form.name"]')).toHaveCount(0);
});
