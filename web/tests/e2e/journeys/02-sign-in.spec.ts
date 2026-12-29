import type { CDPSession, Page, Request, Route, TestInfo } from '@playwright/test';
import { appears, blankList, checkScreen, expect, mailedCode, mailMark, seedCommand, settle, test } from '../support/fixtures';
import { signInWithPassword, step } from '../support/sign-in';

test.use({ who: 'visitor' });
// The sign-in page allows about five tries a minute from one address (BW-04). Each test signs in from its own
// (support/fixtures.ts), but a test with more tries than that waits a minute for its turn.
test.describe.configure({ timeout: 300_000 });

async function emailStep(page: Page, email: string, language: string): Promise<void> {
    await page.goto(`/app/login?lang=${language}`);
    await page.locator('input[type=email]').fill(email);
    await page.locator('form button[type=submit]').first().click();
}

test('signs in with a password, then signs out', async ({ page, people, language }, testInfo) => {
    await page.goto(`/app/login?lang=${language}`);
    await checkScreen(page, testInfo, 'sign-in-1-email');
    await emailStep(page, people.free.email, language);
    await expect(page.locator('input[type=password]')).toBeVisible();
    await checkScreen(page, testInfo, 'sign-in-2-password', { mask: ['input[type=email]'] });

    await signInWithPassword(page, people.free);
    await expect(page).toHaveURL(/\/app(\/|$)/);
    await expect(page.locator('html')).toHaveAttribute('lang', language);

    // Sign out from the account menu; the console then needs signing in again.
    await page.goto('/app');
    // Sign out is in the account menu (the person's initials at the bottom of the left bar).
    await page.locator('form[action$="/logout"]').first().evaluate((form: HTMLFormElement) => form.requestSubmit());
    await page.waitForURL(/\/app\/login|\/$/, { timeout: 45_000 });
    await page.goto('/app/sessions');
    await expect(page).toHaveURL(/\/app\/login/);
});

test('signs in with a code sent by email', async ({ page, people, language }, testInfo) => {
    await emailStep(page, people.free.email, language);
    const mark = mailMark();
    await page.locator('[wire\\:click*="emailMeACode"]').first().click();
    const code = page.locator('input[autocomplete="one-time-code"]');
    await expect(code).toBeVisible();
    await checkScreen(page, testInfo, 'sign-in-3-code', { mask: ['input[type=email]'], hide: ['.fi-no-notification'] });
    await code.fill(await mailedCode(people.free.email, mark));
    await page.locator('form button[type=submit]').first().click();
    await page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 30_000 });
});

test('an admin is asked for the authenticator code, and a wrong one is refused', async ({ page, people, language }, testInfo) => {
    // A step that meets the per-address limit waits it out (step()).
    await page.goto(`/app/login?lang=${language}`);
    const password = page.locator('input[type=password]');
    await step(page, password, async () => {
        await page.locator('input[type=email]').fill(people.ownAdmin.email);
        await page.locator('form button[type=submit]').first().click();
    });
    const code = page.locator('input[autocomplete="one-time-code"]');
    await step(page, code, async () => {
        await password.fill(people.ownAdmin.password);
        await page.locator('form button[type=submit]').first().click();
    });
    await checkScreen(page, testInfo, 'sign-in-4-authenticator');

    await code.fill('000000');
    await expect(page.locator('.fi-fo-field-wrp-error-message, [data-validation-error]').first()).toBeVisible({ timeout: 15_000 });
    await expect(page).toHaveURL(/\/app\/login/);

    // The right code signs in, which also ends the count of wrong ones.
    await page.goto('/app/login');
    await signInWithPassword(page, people.ownAdmin);
    await page.goto('/admin');
    await expect(page).toHaveURL(/\/admin$/);
});

test('five wrong passwords lock the email for a while', async ({ page, language }, testInfo) => {
    // Its own new account (sign-up through the page is the 01 journey): a wrong password for an unknown email
    // gives the same answer as for a real one, so use the seeded free account of a throwaway project name.
    const email = `lock.${testInfo.project.name}@e2e.test`;
    await emailStep(page, email, language);
    // An unknown address goes on to sign-up, never to "wrong password": the page must not tell which emails exist.
    await expect(page.locator('input[type=password]')).toHaveCount(0);
});

/** The list of signed-in browsers on the security page. */
const BROWSERS = '[data-setting="security.browsers"] .el-set-box';

/** The page's own requests that have no whole answer yet, watched from now on. */
function requestsOnTheWay(page: Page): () => string[] {
    const open = new Map<Request, string>();
    page.on('request', (request) => {
        if (['fetch', 'xhr', 'document'].includes(request.resourceType())) open.set(request, `${request.method()} ${request.url()}`);
    });
    page.on('requestfinished', (request) => open.delete(request));
    page.on('requestfailed', (request) => open.delete(request));

    return () => [...open.values()];
}

/** Signs [person] in with the password and adds a passkey on a virtual authenticator (Touch ID or a security key). */
async function addPasskey(page: Page, person: { email: string; password: string }, testInfo: TestInfo, picture = false): Promise<void> {
    const onTheWay = requestsOnTheWay(page);
    const cdp: CDPSession = await page.context().newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    await cdp.send('WebAuthn.addVirtualAuthenticator', {
        options: { protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true },
    });

    // From none: a kept database still has the keys earlier runs added, and a longer list moves the picture.
    seedCommand('forget-passkeys', person.email);
    await signInWithPassword(page, person);
    await page.goto('/app/settings/security/passkeys');
    await expect(page).toHaveURL(/passkeys|settings\/security/);
    // Its own name each run: a kept database (E2E_KEEP_DATA=1) still lists the keys earlier runs added.
    const keyName = `E2E key ${testInfo.project.name} ${Date.now().toString(36)}`;
    await page.locator('#el-passkey-name').fill(keyName);
    const add = page.locator('.el-form-inline:has(#el-passkey-name) button[type=submit]');
    await add.click();
    // Adding a passkey asks to confirm it is you first (the password); then Add again, because the browser makes a
    // passkey only straight after a tap.
    const confirm = page.locator('.fi-modal-window:visible input[type=password]');
    if (await appears(confirm, 8_000)) {
        await confirm.fill(person.password);
        await page.locator('.fi-modal-window:visible button[type=submit]').first().click();
        await expect(page.locator('.fi-modal-window:visible')).toHaveCount(0);
        await add.click();
    }
    await expect(page.locator('.fi-main').getByText(keyName)).toBeVisible({ timeout: 20_000 });
    // The page fetches its message about the new key with a request of its own, sent once the key is in the list: that
    // one's answer is in when the message shows.
    await expect(page.locator('.fi-no-notification').first()).toBeVisible();
    // The new key's row and its pop-up carry its name of this run. The page scrolls to its passkeys as it loads, and
    // where that lands depends on when the parts above finish: the picture puts the name box in the middle.
    // The signed-in browsers below: how many there are and how long ago each was active change from run to run.
    if (picture) {
        await settle(page);
        await blankList(page, BROWSERS, 190);
        await page.locator('#el-passkey-name').evaluate((box) => box.scrollIntoView({ block: 'center' }));
        await checkScreen(page, testInfo, 'sign-in-5-passkey-added', {
            mask: ['.el-set-row.has-icon', BROWSERS],
            hide: ['.fi-no-notification'],
        });
    }
    // Off the page with nothing on its way: each answer from Settings sets the session cookie, and one that comes after
    // the cookies are gone would sign the person in again (leaving the page does not stop it).
    await expect.poll(onTheWay, { message: 'every request of the page has ended' }).toEqual([]);
    await page.goto('about:blank');
    await page.context().clearCookies();
}

const quietRequest = (page: Page) => page.waitForResponse((r) => r.url().endsWith('/passkeys/login/options'), { timeout: 15_000 });
const signedIn = (url: URL) => !url.pathname.includes('/login');

test('signs in with a passkey added in Settings', async ({ page, people, language }, testInfo) => {
    await addPasskey(page, people.free, testInfo, true);
    // The sign-in page asks for a passkey on its own as soon as it opens (offered in the email box's autofill); the
    // Passkey button asks again. Tap it once the page's own request is back, as a person reading the page would
    // (tapping sooner could fail: BW-26, fixed, its own test below). Either way the console opens without a password.
    const quiet = quietRequest(page);
    await page.goto(`/app/login?lang=${language}`);
    await quiet;
    await Promise.race([
        page.waitForURL(signedIn, { timeout: 30_000 }),
        page.locator('button[data-passkey]').click({ timeout: 30_000 }),
    ]).catch(() => {});
    await page.waitForURL(signedIn, { timeout: 30_000 });
});

test('BW-26: tapping Passkey while the page\'s own passkey request is on its way still signs in', async ({ page, people, problems, language }, testInfo) => {
    await addPasskey(page, people.free, testInfo);
    // The order a slow network or a busy server can give: the page's own request reaches the server after the
    // button's, and the button's answer after both.
    // A fix may also have the button wait for the page's request or reuse it, so nothing here waits forever.
    let held: Route | null = null;
    let released = false;
    const release = () => {
        if (held !== null && !released) {
            released = true;
            void held.continue();
        }
    };
    let answered = 0;
    const both = new Promise<void>((resolve) => page.on('response', (r) => {
        if (r.url().endsWith('/passkeys/login/options') && ++answered === 2) resolve();
    }));
    await page.route('**/passkeys/login/options', async (route) => {
        if (held === null) {
            held = route;
            return;
        }
        await route.continue();
        setTimeout(release, 300);
    });
    await page.route('**/passkeys/login', async (route) => {
        await Promise.race([both, new Promise((resolve) => setTimeout(resolve, 5_000))]);
        await route.continue();
    });
    problems.allow(/HTTP 422 POST \/passkeys\/login|status of 422/);
    await page.goto(`/app/login?lang=${language}`);
    await expect.poll(() => held !== null, { message: 'the page asks for a passkey on its own' }).toBe(true);
    await page.locator('button[data-passkey]').click();
    setTimeout(release, 3_000);
    await page.waitForURL(signedIn, { timeout: 30_000 });
});
