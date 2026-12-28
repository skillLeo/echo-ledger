import AxeBuilder from '@axe-core/playwright';
import { expect, mailedCode, mailMark, settle, test } from '../support/fixtures';
import { solidPng } from '../support/images';
import { step } from '../support/sign-in';
import { say } from '../support/words';

/**
 * Website bugs (ids BW-xx), one test each. An open bug's test is marked test.fail() with the bug's id. When a fix lands
 * the test passes, Playwright reports it as "unexpectedly passed", and the test.fail() line comes off: the test stays and
 * keeps the bug from coming back.
 */

test('BW-01: Urdu console names untitled calls in Urdu', async ({ page, language }) => {
    test.skip(language !== 'ur', 'Urdu only');
    await page.goto('/app/sessions');
    await settle(page);
    await expect(page.locator('.fi-ta-content')).not.toContainText(/Phone call|WhatsApp Business call/);
});

test('BW-03: Get the apps sends no one to a page that does not open', async ({ page }) => {
    await page.goto('/app/get-the-apps');
    await settle(page);
    const text = await page.locator('.fi-main').innerText();
    const mentionsKey = /Transcription key|ٹرانسکرپشن کی/.test(text);
    const keyPage = await page.request.get('/app/settings/transcription-key');
    expect(mentionsKey && keyPage.status() === 404, 'tells the person about a page that answers 404').toBe(false);
    expect(text).not.toContain('Account → Transcription key');
});

test('BW-05: the recording-consent notice reads in Urdu', async ({ page, language }) => {
    test.skip(language !== 'ur', 'Urdu only');
    await page.goto('/app/welcome');
    await settle(page);
    await expect(page.locator('.fi-main')).not.toContainText('Before you record');
    await expect(page.locator('.fi-main')).not.toContainText('I understand and will get consent where required');
});

test('BW-06: Sign-in activity names its events in Urdu', async ({ page, language }) => {
    test.skip(language !== 'ur', 'Urdu only');
    await page.goto('/app/settings/security/activity');
    await settle(page);
    await expect(page.locator('.fi-main')).not.toContainText(/Signed in|Password changed|Device signed in with a code/);
});

test('BW-28: the photo picker\'s own words read in Urdu', async ({ page, language }) => {
    test.skip(language !== 'ur', 'Urdu only');
    await page.goto('/app/settings/profile');
    await page.locator('.fi-main button[wire\\:click="mountAction(\'changePhoto\')"]').last().click();
    const dialog = page.locator('.fi-modal-window:visible');
    await expect(dialog.locator('.filepond--drop-label')).toBeVisible({ timeout: 15_000 });
    await expect(dialog.locator('.filepond--drop-label')).not.toContainText(/Drag & Drop|Browse/);
    // Chosen, not saved: the dialog is closed without Save.
    await dialog.locator('input.filepond--browser').setInputFiles({ name: 'red.png', mimeType: 'image/png', buffer: solidPng([200, 30, 30]) });
    await expect(dialog.locator('.filepond--item')).toHaveAttribute('data-filepond-item-state', /idle|complete/, { timeout: 10_000 });
    await expect(dialog.locator('.filepond--item')).not.toContainText(/Upload complete|tap to undo|bytes/);
});

test('BW-07: Sign-in activity does not name "EchoLedger" as who signed in', async ({ page, language }) => {
    await page.goto('/app/settings/security/activity');
    await settle(page);
    // Columns: When, Event, What, By, IP address. The person signed in; "By" must not name the server.
    const rows = page.locator('.fi-ta-row').filter({ has: page.locator('td:nth-child(2)').getByText(say(language, 'Signed in'), { exact: true }) });
    await expect(rows.first()).toBeVisible();
    const by = await rows.locator('td:nth-child(4)').allInnerTexts();
    expect(by.map((cell) => cell.trim())).not.toContain('EchoLedger');
});

test('BW-08: Projects page text has enough contrast', async ({ page }) => {
    await page.goto('/app/clients');
    await settle(page);
    const axe = await new AxeBuilder({ page }).withRules(['color-contrast']).analyze();
    expect(axe.violations.flatMap((v) => v.nodes.map((n) => n.target.join(' ')))).toEqual([]);
});

test('BW-09: buttons carry their visible words in their names (Devices)', async ({ page }) => {
    await page.goto('/app/devices');
    await settle(page);
    const axe = await new AxeBuilder({ page }).withRules(['label-content-name-mismatch']).analyze();
    expect(axe.violations.flatMap((v) => v.nodes.map((n) => n.target.join(' ')))).toEqual([]);
});

test('BW-11: the connector confirm page does not offer "Sign in" to a signed-in person', async ({ page, request }) => {
    const client = await (await request.post('/oauth/register', { data: { client_name: 'E2E check', redirect_uris: ['http://localhost:8799/callback'] } })).json();
    await page.goto(`/oauth/authorize?${new URLSearchParams({ client_id: client.client_id, response_type: 'code', redirect_uri: 'http://localhost:8799/callback', scope: 'mcp:use', code_challenge: 'x'.repeat(43), code_challenge_method: 'S256' })}`);
    await expect(page.locator('input[name=proof]')).toBeVisible();
    await expect(page.locator('header a[href$="/app/login"], header a[href*="/sign-up"]')).toHaveCount(0);
});

test.describe('upgrade', () => {
    // As Pro asking for Business: the Free account's own upgrade is the plans journey's, running beside this one.
    test('BW-12: the upgrade page promises bank details only when the next page shows them', async ({ page }) => {
        await page.goto('/app/settings/plan/upgrade');
        await settle(page);
        const promises = /bank details|بینک/.test(await page.locator('.fi-main').innerText());
        await page.locator(`button[wire\\:click="choose('business')"]`).click();
        await page.locator('.fi-main button[type=submit], .fi-main button[wire\\:click="submit"]').filter({ hasText: /Business/ }).first().click();
        await expect(page).toHaveURL(/\/pay$/);
        const shows = !/We will email you how to pay|ادائیگی کا طریقہ ای میل/.test(await page.locator('.fi-main').innerText());
        // Leave no open request behind for the plans journey.
        await page.goto(page.url().replace(/\/pay$/, ''));
        await page.locator(`button[wire\\:click="mountAction('cancelRequest')"]`).click().catch(() => {});
        await page.locator('.fi-modal-window:visible .fi-modal-footer-actions button:not([x-on\\:click="close()"])').first().click().catch(() => {});
        expect(!promises || shows).toBe(true);
    });

    // With no bank details saved, Pay shows the server's own "how to pay" sentence: it should be in the console's language.
    test('BW-48: the Pay page says how to pay in Urdu', async ({ page, language }) => {
        test.skip(language !== 'ur', 'Urdu only');
        await page.goto('/app/settings/plan/upgrade');
        await settle(page);
        await page.locator(`button[wire\\:click="choose('business')"]`).click();
        await page.locator('.fi-main button[type=submit], .fi-main button[wire\\:click="submit"]').filter({ hasText: /Business/ }).first().click();
        await expect(page).toHaveURL(/\/pay$/);
        const text = await page.locator('.fi-main').innerText();
        // Leave no open request behind for the plans journey.
        await page.goto(page.url().replace(/\/pay$/, ''));
        await page.locator(`button[wire\\:click="mountAction('cancelRequest')"]`).click().catch(() => {});
        await page.locator('.fi-modal-window:visible .fi-modal-footer-actions button:not([x-on\\:click="close()"])').first().click().catch(() => {});
        expect(text).not.toContain('We will email you how to pay');
    });
});

test.describe('sign-up', () => {
    test.use({ who: 'visitor' });

    test('BW-15: signing up in Urdu opens the console in Urdu', async ({ page, language }, testInfo) => {
        test.skip(language !== 'ur', 'about the Urdu sign-up');
        test.setTimeout(300_000);
        const email = `urdu.${testInfo.project.name}.${Date.now()}@e2e.test`;
        await page.goto('/sign-up?lang=ur');
        await page.locator('input[type=email]').fill(email);
        await expect(page.locator('input[type=hidden][id$="turnstile"], input[name$="turnstile"]').first()).not.toHaveValue('', { timeout: 20_000 });
        const mark = mailMark();
        // A step that meets the page's limit waits a minute (01-sign-up).
        const submit = () => page.locator('form button[type=submit]').first().click();
        const code = page.locator('input[autocomplete="one-time-code"]');
        await step(page, code, submit);
        await code.fill(await mailedCode(email, mark));
        const name = page.locator('input[id="form.name"]');
        await step(page, name, submit);
        await name.fill('زارا نئی');
        await page.locator('input[id="form.accept_terms"]').check();
        await page.locator('input[id="form.adult"]').check();
        await step(page, page.locator('.fi-main').first(), submit);
        await expect(page).toHaveURL(/\/app\/get-the-apps/, { timeout: 30_000 });
        await expect(page.locator('html')).toHaveAttribute('lang', 'ur');
        await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    });
});

test.describe('sign-up tries', () => {
    test.use({ who: 'visitor' });

    // One customer on their own makes six tries: Continue, two mistyped codes, the right one, Create my account without
    // the tick and with it. The page counts them all together, per network address, and allows five a minute on the
    // last step, so the account is refused with "Too many tries". Other projects signing up from the same
    // address at the moment add to the count, so this runs in one project only (it is about the server, not the screen).
    test('BW-36: two mistyped codes and a forgotten tick still end in a new account', async ({ page }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop-light-en', 'one project is enough');
        const email = `tries.${Date.now()}@e2e.test`;
        const submit = () => page.locator('form button[type=submit]').first().click();
        await page.goto('/sign-up?lang=en');
        await page.locator('input[type=email]').fill(email);
        await expect(page.locator('input[type=hidden][id$="turnstile"], input[name$="turnstile"]').first()).not.toHaveValue('', { timeout: 20_000 });
        const mark = mailMark();
        await submit();
        const code = page.locator('input[autocomplete="one-time-code"]');
        await expect(code).toBeVisible();
        const right = await mailedCode(email, mark);
        const error = page.locator('.fi-fo-field-wrp-error-message, [data-validation-error]').first();
        for (const tries of ['4', '3']) {
            await code.fill(right === '000000' ? '111111' : '000000');
            await submit();
            await expect(error).toContainText(tries);
        }
        await code.fill(right);
        await submit();
        const name = page.locator('input[id="form.name"]');
        await expect(name).toBeVisible();
        await name.fill('Tariq Tries');
        await submit();
        await expect(error).toContainText('Terms');
        await page.locator('input[id="form.accept_terms"]').check();
        await page.locator('input[id="form.adult"]').check();
        await submit();
        await expect(page).toHaveURL(/\/app\/get-the-apps/, { timeout: 15_000 });
    });
});

test('BW-16: connecting an AI app speaks the customer\'s language', async ({ page, request, language }) => {
    test.skip(language !== 'ur', 'about Urdu customers');
    const client = await (await request.post('/oauth/register', { data: { client_name: 'E2E check', redirect_uris: ['http://localhost:8799/callback'] } })).json();
    await page.goto(`/oauth/authorize?${new URLSearchParams({ client_id: client.client_id, response_type: 'code', redirect_uri: 'http://localhost:8799/callback', scope: 'mcp:use', code_challenge: 'x'.repeat(43), code_challenge_method: 'S256' })}`);
    await expect(page.locator('html')).toHaveAttribute('lang', 'ur');
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
});

test.describe('Home on Free', () => {
    test.use({ who: 'free' });

    test('BW-17: Home\'s "This month" shows the plan\'s minutes and no server cost', async ({ page, language }) => {
        await page.goto('/app');
        await settle(page);
        const card = page.locator('.fi-wi-stats-overview-stat').filter({ hasText: say(language, 'This month') });
        await expect(card).toBeVisible();
        await expect(card).not.toContainText(say(language, 'No monthly limit'));
        await expect(card).not.toContainText('$');
        await expect(card).toContainText('120');
    });
});

test.describe('Change plan on Free', () => {
    test.use({ who: 'free' });

    // Screen help is off at launch: this runs in the pass that turns it on (E2E_SCREEN_HELP=1, README).
    test('BW-50: with screen help on, Change plan counts its looks like the pricing page', async ({ page }) => {
        test.skip(process.env.E2E_SCREEN_HELP !== '1', 'only with screen help on');
        await page.goto('/app/settings/plan/upgrade');
        await settle(page);
        // Free 5 looks a month, Pro 60 (config/assist.php, the pricing page).
        await expect(page.locator('[data-plan-assistant="chosen"] [data-row="assistant-screen_help"]')).toContainText('60', { timeout: 5_000 });
        await expect(page.locator('[data-plan-assistant="yours"] [data-row="assistant-screen_help"]')).toContainText('5', { timeout: 5_000 });
    });
});

// The Library's row menu is off at launch: E2E_ROW_MENU=1 runs this with it on (README); without, it checks the rows as
// they were.
test('BW-78: with the row menu on, a click at a row\'s start edge opens it and a right-click there opens its menu', async ({ page, language }) => {
    const rowMenu = process.env.E2E_ROW_MENU === '1';
    await page.goto('/app/sessions');
    await settle(page);
    await expect(page.locator('.v2-library.is-row-menu')).toHaveCount(rowMenu ? 1 : 0);
    const row = page.locator('.v2-library .fi-ta-record').nth(1);
    await row.scrollIntoViewIfNeeded();
    const edge = await row.evaluate((el) => {
        const r = el.getBoundingClientRect();
        // 14 px in from the start edge: on the hidden select box, before the source's mark (right in Urdu).
        return { x: getComputedStyle(el).direction === 'rtl' ? r.right - 14 : r.left + 14, y: r.top + r.height / 2 };
    });
    const hit = () => page.evaluate(({ x, y }) => document.elementFromPoint(x, y)?.classList.contains('fi-ta-record-checkbox') ?? false, edge);
    const chosen = page.locator('.fi-ta-record-checkbox:checked');
    await page.mouse.move(edge.x, edge.y);

    if (!rowMenu) {
        // Off, as before: the box shows on hover, so it is seen before a click there chooses the row.
        expect(await hit()).toBe(true);
        await expect(row.locator('> .fi-ta-record-checkbox')).toHaveCSS('opacity', '1');
        await page.mouse.click(edge.x, edge.y);
        await expect(chosen).toHaveCount(1);

        return;
    }
    expect(await hit()).toBe(false);
    await page.mouse.click(edge.x, edge.y, { button: 'right' });
    await expect(page.locator('.v2-ctx').filter({ hasText: say(language, 'Select') })).toBeVisible();
    await page.keyboard.press('Escape');
    await page.mouse.click(edge.x, edge.y);
    // Opened: in the reading pane beside the list when wide, on its own page when narrow; never chosen.
    await expect(page).toHaveURL(/\/app\/sessions(\/[^/?]+|\?(.*&)?selected=)/);
    await expect(chosen).toHaveCount(0);
});

// At phone width a sub-menu wider than the room on either side of its item slid over the item: the tap that opened it
// (pointerover) landed on its first line, and Move to project › No project moved the recording unseen. With E2E_ROW_MENU=1
// the menu comes from the row's arrow; without, from a right-click (the classic menu, which placed sub-menus the same way).
for (const touch of [false, true]) {
    test.describe(touch ? 'by touch' : 'by mouse', () => {
        test.use({ hasTouch: touch });

        test(`BW-79: at phone width the first ${touch ? 'tap' : 'click'} on Move to project only opens its list, never over its item`, async ({ page, language }, testInfo) => {
            test.skip(! testInfo.project.name.startsWith('phone'), 'phone width only');
            const rowMenu = process.env.E2E_ROW_MENU === '1';
            const moves: string[] = [];
            page.on('request', (r) => { if ((r.postData() ?? '').includes('menuAction')) moves.push(r.url()); });
            await page.goto('/app/sessions');
            await settle(page);
            // A long project name in the page's own menu data only (nothing is saved): the Move list is then wider than
            // the room on either side of its item, as with "Northwind Traders Quarterly Review".
            await page.evaluate(() => {
                const el = document.querySelector('[data-v2-menu-data]') as HTMLElement;
                const data = JSON.parse(el.textContent ?? '{}');
                data.projects = [{ value: 'e2e-long', label: 'Northwind Traders Quarterly Review' }, ...(data.projects ?? [])];
                el.textContent = JSON.stringify(data);
            });
            const row = page.locator('.v2-library .fi-ta-record').nth(1);
            await row.scrollIntoViewIfNeeded();
            // The row's arrow with the row menu; a right-click on the row without (its ⋯ shows only on hover).
            if (rowMenu) {
                const more = row.locator('[data-row-more]');
                await (touch ? more.tap() : more.click());
            } else {
                await row.locator('[data-recording]').first().click({ button: 'right' });
            }
            const item = page.locator('.v2-ctx:not(.is-sub) .v2-ctx-item[aria-haspopup="menu"]').filter({ hasText: say(language, 'Move to project') });
            await expect(item).toBeVisible();
            const at = (await item.boundingBox())!;
            if (touch) await page.touchscreen.tap(at.x + at.width / 2, at.y + at.height / 2);
            else await page.mouse.click(at.x + at.width / 2, at.y + at.height / 2);
            const list = page.locator('.v2-ctx.is-sub');
            await expect(list).toBeVisible();
            await expect(list).toContainText('Northwind Traders Quarterly Review');
            const sub = (await list.boundingBox())!;
            const across = sub.x < at.x + at.width - 4 && sub.x + sub.width > at.x + 4;
            const down = sub.y < at.y + at.height && sub.y + sub.height > at.y;
            expect(across && down, 'the list is over its own item').toBe(false);
            await page.waitForTimeout(500);
            expect(moves, 'nothing is moved by the tap that opened the list').toEqual([]);
        });
    });
}

// With the row menu on, a right-click in the bottom few pixels of the last row, at the end of the list, opened the menu
// and closed it at once: the browser sent a scroll event that moved nothing, and any scroll closed the menu. Here that
// event is made by the page itself (up a pixel and back, in one go). E2E_ROW_MENU=1 runs it; classic is as before.
test('BW-85: with the row menu on, a scroll event that moves nothing leaves the row\'s menu open, a real scroll closes it', async ({ page, language }) => {
    test.skip(process.env.E2E_ROW_MENU !== '1', 'with the row menu only (E2E_ROW_MENU=1)');
    await page.goto('/app/sessions');
    await settle(page);
    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
    const box = (await page.locator('.v2-library .fi-ta-record').last().boundingBox())!;
    await page.mouse.click(box.x + box.width / 2, box.y + box.height - 3, { button: 'right' });
    const menu = page.locator('.v2-ctx').filter({ hasText: say(language, 'Select') });
    await expect(menu).toBeVisible();
    const scrolled = await page.evaluate(() => new Promise<{ events: number; moved: number }>((resolve) => {
        let events = 0;
        const y = window.scrollY;
        document.addEventListener('scroll', () => { events++; }, { capture: true });
        window.scrollBy(0, -1);
        window.scrollBy(0, 1);
        requestAnimationFrame(() => requestAnimationFrame(() => resolve({ events, moved: window.scrollY - y })));
    }));
    expect(scrolled, 'one scroll event, and the page where it was').toEqual({ events: 1, moved: 0 });
    await expect(menu).toBeVisible();
    await page.mouse.wheel(0, -200);
    await expect(menu).toHaveCount(0);
});

test.describe('admin', () => {
    test.use({ who: 'admin' });

    test('BW-23: the admin warning boxes are readable in the dark theme', async ({ page }, testInfo) => {
        test.skip(testInfo.project.use.colorScheme !== 'dark', 'about the dark theme');
        await page.goto('/admin');
        await settle(page);
        const axe = await new AxeBuilder({ page }).include('.fi-callout').withRules(['color-contrast']).analyze();
        expect(axe.violations.flatMap((v) => v.nodes.map((n) => n.target.join(' ')))).toEqual([]);
    });

    test('BW-19: the admin tables that scroll sideways can be reached from the keyboard (Overview)', async ({ page }, testInfo) => {
        test.skip(testInfo.project.name.startsWith('desktop'), 'the tables scroll sideways only on a phone');
        await page.goto('/admin');
        await settle(page);
        const axe = await new AxeBuilder({ page }).withRules(['scrollable-region-focusable']).analyze();
        expect(axe.violations.flatMap((v) => v.nodes.map((n) => n.target.join(' ')))).toEqual([]);
    });

    test('BW-25: the admin list tables that scroll sideways can be reached from the keyboard (Staff)', async ({ page }, testInfo) => {
        test.skip(testInfo.project.name.startsWith('desktop'), 'the tables scroll sideways only on a phone');
        await page.goto('/admin/staff');
        await settle(page);
        const axe = await new AxeBuilder({ page }).withRules(['scrollable-region-focusable']).analyze();
        expect(axe.violations.flatMap((v) => v.nodes.map((n) => n.target.join(' ')))).toEqual([]);
    });

    test('BW-24: a customer page\'s table headings have enough contrast', async ({ page }) => {
        await page.goto('/admin/customers');
        await settle(page);
        await page.goto((await page.locator('.fi-main a[href*="/admin/customers/"]').first().getAttribute('href'))!);
        await settle(page);
        const axe = await new AxeBuilder({ page }).include('.fi-main').withRules(['color-contrast']).analyze();
        expect(axe.violations.flatMap((v) => v.nodes.map((n) => n.target.join(' ')))).toEqual([]);
    });

    test('BW-72: on a phone, Storage alerts\' Quiet hours fields are wide enough to read', async ({ page }, testInfo) => {
        test.skip(!testInfo.project.name.startsWith('phone'), 'about a phone-sized window');
        await page.goto('/admin/storage-alerts');
        await settle(page);
        // The time zone picker holds "Asia/Karachi" on one line, as on a desktop, not one letter per line.
        const zone = await page.locator('button.fi-select-input-btn').filter({ hasText: 'Asia/Karachi' }).boundingBox();
        expect(zone!.width).toBeGreaterThan(150);
        expect(zone!.height).toBeLessThan(60);
    });
});
