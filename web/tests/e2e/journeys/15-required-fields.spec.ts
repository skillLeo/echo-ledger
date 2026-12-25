import type { Locator, Page } from '@playwright/test';
import { expect, test } from '../support/fixtures';
import { step } from '../support/sign-in';
import { say, words } from '../support/words';

/**
 * The words a screen reader says after a required field's label, where the field cannot say so itself (lang/vendor/filament
 * for Urdu, Filament's own for English): always in the page's language, never in the other one.
 */
const REQUIRED = { en: '(required)', ur: '(ضروری)' } as const;

async function saysRequiredInItsOwnLanguage(page: Page, language: 'en' | 'ur'): Promise<void> {
    await expect(page.locator('html')).toHaveAttribute('lang', language);
    await expect(page.locator('body')).not.toContainText(REQUIRED[language === 'ur' ? 'en' : 'ur']);
}

/** A field's label by its English words, on a page in [language]. */
function label(page: Page, language: string, english: string): Locator {
    return page.locator('.fi-fo-field-label').filter({ hasText: words(language, english) }).first();
}

/** The star after a required field's label. */
const star = (field: Locator): Locator => field.locator('.fi-fo-field-label-required-mark');

/** How solid [locator] is drawn, 0 to 1: a console page fades in when it opens, and is in the DOM before it shows. */
function solid(locator: Locator): Promise<number> {
    return locator.evaluate((el) => {
        let opacity = 1;
        for (let at: Element | null = el; at; at = at.parentElement) opacity *= Number(getComputedStyle(at).opacity);

        return opacity;
    });
}

test.describe('required fields, signing in', () => {
    test.use({ who: 'visitor' });
    // A try over the sign-in page's limit waits a minute for its turn (step()).
    test.describe.configure({ timeout: 300_000 });

    test('the sign-in steps say what is needed, without a star', async ({ page, people, language }) => {
        await page.goto(`/app/login?lang=${language}`);
        const email = page.locator('input[type=email]');
        await expect(email).toHaveJSProperty('required', true);
        await saysRequiredInItsOwnLanguage(page, language);

        const password = page.locator('input[type=password]');
        await step(page, password, async () => {
            await email.fill(people.pro.email);
            await page.locator('form button[type=submit]').first().click();
        });
        await expect(password).toHaveJSProperty('required', true);
        // The address is set by now and its field no longer asks for it, so its label says it in words.
        await expect(label(page, language, 'Email')).toContainText(REQUIRED[language]);
        await saysRequiredInItsOwnLanguage(page, language);
        // Everything on this card is needed: the star is left out (theme.css).
        for (const mark of await page.locator('.fi-simple-main .fi-fo-field-label-required-mark').all()) await expect(mark).toBeHidden();
    });
});

test('a new project needs a name: the star shows and an empty form is not sent', async ({ page, language }, testInfo) => {
    await page.goto('/app/clients');
    // As a person gets there: the Projects panel beside the page, or on a phone, where it is closed, the top bar's +.
    if (testInfo.project.name.startsWith('phone-')) {
        await page.locator('.v2-tb-create').click();
        await page.locator('[data-create="project"]:visible').click();
    } else {
        await page.locator('[data-new-project]:visible').click();
    }
    await expect(page).toHaveURL(/\/app\/clients\/create$/);

    const name = page.locator('.fi-main form input[required]').first();
    await expect.poll(() => solid(name)).toBe(1);
    await expect(label(page, language, 'Name')).toContainText(say(language, 'Name'));
    await expect(star(label(page, language, 'Name'))).toBeVisible();
    await saysRequiredInItsOwnLanguage(page, language);

    // The browser stops the empty form at the name, and nothing is sent.
    const sent: string[] = [];
    page.on('request', (request) => { if (request.method() === 'POST' && /"create"/.test(request.postData() ?? '')) sent.push(request.url()); });
    await page.locator('.fi-main form button[type=submit]').first().click();
    await expect(name).toBeFocused();
    expect(await name.evaluate((input: HTMLInputElement) => input.validity.valueMissing)).toBe(true);
    await expect(page).toHaveURL(/\/app\/clients\/create$/);
    expect(sent, 'nothing is sent').toEqual([]);
});
