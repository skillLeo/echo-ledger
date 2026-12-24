// Pictures of the person's own sidebar on the console (sidebar_custom, docs/API.md "Customizing the sidebar"), with
// checks of what each one shows. On a local or test database only, the flag on for the account:
//   php artisan serve --port=8765
//   EMAIL=... PASSWORD=... [EMAIL_UR=... PASSWORD_UR=...] node scripts/sidebarCustomize.mjs
// The account's sidebar is changed and put back to the default at the end. Pictures: docs/design/screens/web/sidebar/.
import { createRequire } from 'node:module';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_MODULE ?? 'playwright-core');
let sharp = null;
try {
    sharp = require(process.env.SHARP_MODULE ?? 'sharp');
} catch {
    // Plain PNGs then.
}

const base = (process.env.BASE_URL ?? 'http://127.0.0.1:8765').replace(/\/$/, '');
const out = resolve(process.env.OUT_DIR ?? resolve(here, '../../docs/design/screens/web/sidebar'));
const only = (process.env.ONLY ?? '').split(',').filter(Boolean);
const people = [
    { lang: 'en', email: process.env.EMAIL, password: process.env.PASSWORD },
    { lang: 'ur', email: process.env.EMAIL_UR, password: process.env.PASSWORD_UR },
].filter((p) => p.email && p.password);
if (people.length === 0) throw new Error('Set EMAIL and PASSWORD (and EMAIL_UR, PASSWORD_UR for the Urdu pictures).');
mkdirSync(out, { recursive: true });

const wrong = [];
const settle = (page, ms = 400) => page.waitForTimeout(ms);
const want = (name) => only.length === 0 || only.includes(name);

async function shot(page, name, clip = null) {
    const file = resolve(out, `${name}.png`);
    await page.screenshot({ path: file, ...(clip ? { clip } : {}) });
    if (sharp !== null) {
        const input = readFileSync(file);
        const output = await sharp(input).png({ palette: true, quality: 95, effort: 10, compressionLevel: 9 }).toBuffer();
        if (output.length < input.length) writeFileSync(file, output);
    }
    console.log('  ' + name);
}

function check(ok, what) {
    if (! ok) wrong.push(what);
}

async function signIn(context, person) {
    const page = await context.newPage();
    await page.goto(`${base}/app/login`);
    await page.fill('input[type=email]', person.email);
    await page.locator('form button[type=submit]').first().click();
    await page.locator('input[type=password]').waitFor({ timeout: 30_000 });
    await page.fill('input[type=password]', person.password);
    await page.locator('form button[type=submit]').first().click();
    await page.waitForURL((url) => ! url.pathname.includes('/login'), { timeout: 45_000 });
    return page;
}

/** The Library with the rail drawn and Livewire idle. */
async function library(page) {
    await page.goto(`${base}/app/sessions`, { waitUntil: 'domcontentloaded' });
    await page.locator('nav.v2-rail[data-sidebar-custom]').waitFor({ timeout: 30_000 });
    await settle(page, 800);
}

const rail = (page) => page.locator('nav.v2-rail');
/** The rail and a little of the page beside it: on the left, or on the right in Urdu. */
const railBox = async (page) => {
    const box = await rail(page).boundingBox();
    const width = Math.ceil(box.width + 360);
    const x = page.lang === 'ur' ? Math.max(0, Math.floor(box.x + box.width) - width) : 0;
    return { x, y: 0, width, height: page.viewportSize().height };
};
const order = (page) => page.$$eval('[data-sidebar-item]:not([hidden])', (els) => els.map((el) => el.dataset.sidebarItem));
/** Rail places that overlap one another, or run into the rail's foot. */
const crowded = (page) => page.$$eval('nav.v2-rail [data-sidebar-item]:not([hidden]), nav.v2-rail [data-rail-more], nav.v2-rail .v2-rail-foot', (els) => {
    const boxes = els.filter((el) => el.offsetParent !== null).map((el) => [el.dataset.sidebarItem ?? el.className, el.getBoundingClientRect()]);
    const bad = [];
    for (let i = 1; i < boxes.length; i++) {
        if (boxes[i][1].top < boxes[i - 1][1].bottom - 0.5) bad.push(`${boxes[i - 1][0]} / ${boxes[i][0]}`);
    }
    return bad;
});

async function startCustomize(page) {
    const box = await rail(page).boundingBox();
    await page.mouse.click(box.x + box.width / 2, box.y + box.height - 220, { button: 'right' });
    await page.locator('[data-sidebar-start]').waitFor({ state: 'visible', timeout: 5_000 });
    return page.locator('[data-sidebar-start]');
}

async function waitSaved(page) {
    await page.getByText(page.lang === 'ur' ? 'سائیڈ بار محفوظ ہو گئی' : 'Sidebar saved').first().waitFor({ timeout: 15_000 }).catch(() => {});
    await settle(page, 900);
}

/** Puts the sidebar back to the default through Settings' Reset (it asks first). */
async function reset(page) {
    await page.goto(`${base}/app/settings/appearance`, { waitUntil: 'domcontentloaded' });
    const button = page.locator('[data-sidebar-reset-all]');
    await button.waitFor({ timeout: 30_000 });
    if (await button.isDisabled()) return;
    await button.click();
    await page.locator('.fi-modal-window').getByRole('button', { name: page.lang === 'ur' ? 'ری سیٹ کریں' : 'Reset', exact: true }).click();
    await settle(page, 1200);
}

const browser = await chromium.launch();
try {
    for (const person of people) {
        for (const theme of ['light', 'dark']) {
            const tag = `${person.lang}-${theme}`;
            const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, colorScheme: theme, deviceScaleFactor: 1 });
            await context.addInitScript((t) => { try { localStorage.setItem('theme', t); } catch {} }, theme);
            const page = await signIn(context, person);
            page.lang = person.lang;
            await reset(page);

            // 1. The rail as it comes: the person's order with Help among the items, names under the icons.
            await library(page);
            const first = await order(page);
            check(first.includes('help'), `${tag}: Help is not among the rail's items (${first.join(', ')})`);
            check(await page.locator('.v2-rail-foot [data-rail="help"]').count() === 0, `${tag}: Help is still at the rail's foot`);
            if (want('rail')) await shot(page, `rail-${tag}`, await railBox(page));
            // A place new to the person has a dot (ONLY=new, after the account's seen list leaves one out).
            if (want('new') && only.includes('new')) {
                check(await page.locator('[data-rail-new]').count() > 0, `${tag}: no New dot on the rail`);
                await shot(page, `new-${tag}`, await railBox(page));
                await context.close();
                continue;
            }

            // 2. The rail's menu: Customize sidebar….
            const start = await startCustomize(page);
            const menuBox = await page.locator('[data-sidebar-menu]').boundingBox();
            check(menuBox.x >= 0 && menuBox.x + menuBox.width <= 1280 && menuBox.y + menuBox.height <= 900, `${tag}: the rail's menu is not inside the window`);
            if (want('menu') && theme === 'light') await shot(page, `menu-${tag}`, await railBox(page));
            await start.click();
            await page.locator('nav.v2-rail.is-customizing').waitFor({ timeout: 5_000 });
            check(await page.locator('[data-sidebar-bar]').waitFor({ state: 'visible', timeout: 5_000 }).then(() => true, () => false), `${tag}: no Customize bar`);
            check(await page.locator('.v2-rail-rec .v2-sb-lock, .v2-rail-record .v2-sb-lock').first().isVisible(), `${tag}: Record has no lock in Customize mode`);

            // 3. Dragging Ask up two places, held for the picture.
            const ask = page.locator('[data-sidebar-item="ask"] .v2-rail-item');
            const a = await ask.boundingBox();
            await page.mouse.move(a.x + a.width / 2, a.y + a.height / 2);
            await page.mouse.down();
            // Between Library and Projects: Projects has made room, the line shows where Ask goes.
            const step = (await page.locator('[data-sidebar-item="projects"]').boundingBox()).y - (await page.locator('[data-sidebar-item="library"]').boundingBox()).y;
            for (let dy = 0; dy <= 1.4 * step; dy += 6) await page.mouse.move(a.x + a.width / 2, a.y + a.height / 2 - dy);
            await settle(page, 300);
            check(await page.locator('[data-sidebar-drop]').isVisible(), `${tag}: no drop line while dragging`);
            if (want('drag')) await shot(page, `drag-${tag}`);
            await page.mouse.up();
            await settle(page, 300);
            const moved = await order(page);
            check(moved.indexOf('ask') < first.indexOf('ask'), `${tag}: Ask did not move up (${moved.join(', ')})`);

            // 4. Live and Activity hidden with their eyes, then Done: one save, "Sidebar saved" with Undo.
            for (const id of ['live', 'activity']) {
                await page.locator(`[data-sidebar-item="${id}"] .v2-rail-item`).hover();
                await page.locator(`[data-sidebar-eye="${id}"]`).click();
            }
            check(await page.locator('[data-sidebar-item="live"].is-off').count() === 1, `${tag}: Live is not marked hidden`);
            if (want('hidden') && theme === 'light') await shot(page, `hidden-${tag}`, await railBox(page));
            await page.locator('[data-sidebar-done]').click();
            await waitSaved(page);
            check(await page.locator('nav.v2-rail.is-customizing').count() === 0, `${tag}: still in Customize mode after Done`);
            if (want('saved') && theme === 'light') await shot(page, `saved-${tag}`);

            // 5. The hidden ones in More, which carries Activity's count.
            await library(page);
            const after = await order(page);
            check(! after.includes('live') && ! after.includes('activity'), `${tag}: hidden items still on the rail (${after.join(', ')})`);
            const more = page.locator('[data-rail-more]');
            check(await more.isVisible(), `${tag}: no More on the rail`);
            await more.click();
            await page.locator('[data-more-item]').first().waitFor({ state: 'visible', timeout: 5_000 });
            await settle(page, 600);
            check(await page.locator('[data-more-item]:visible').count() === 2, `${tag}: More does not list the two hidden items`);
            if (want('more')) await shot(page, `more-${tag}`, await railBox(page));
            await page.keyboard.press('Escape');

            // 6. Settings › Appearance › Sidebar.
            await page.goto(`${base}/app/settings/appearance`, { waitUntil: 'domcontentloaded' });
            await page.locator('[data-sidebar-list]').waitFor({ timeout: 30_000 });
            await page.locator('[data-sidebar-list]').scrollIntoViewIfNeeded();
            await settle(page, 600);
            check(await page.locator('[data-sidebar-row]').count() >= 5, `${tag}: Settings lists too few sidebar items`);
            if (want('settings')) {
                await page.locator('[data-sidebar-list]').evaluate((el) => el.closest('section, .el-section, [data-setting]')?.scrollIntoView({ block: 'start' }));
                await settle(page, 400);
                await shot(page, `settings-${tag}`);
            }

            // 7. Icons only (names off), from Settings.
            if (want('icons') && theme === 'light') {
                await page.locator('[data-sidebar-names]').click();
                await settle(page, 1500);
                await library(page);
                check(await page.locator('[data-compact-rail]').count() === 1, `${tag}: names off did not draw icons only`);
                await shot(page, `icons-${tag}`, await railBox(page));
            }

            await reset(page);
            await library(page);
            check((await order(page)).join() === first.join(), `${tag}: Reset did not put the order back`);
            await context.close();
        }
    }

    // 8. The browser zoomed to 80% and 110% in a 1280 x 900 window: the rail, the rail while customizing, and Settings.
    if (want('zoom')) {
        const person = people[0];
        for (const zoom of [80, 110]) {
            const tag = `zoom${zoom}-${person.lang}-light`;
            const scale = zoom / 100;
            const context = await browser.newContext({ viewport: { width: Math.round(1280 / scale), height: Math.round(900 / scale) }, colorScheme: 'light', deviceScaleFactor: scale });
            await context.addInitScript(() => { try { localStorage.setItem('theme', 'light'); } catch {} });
            const page = await signIn(context, person);
            page.lang = person.lang;
            await reset(page);
            await library(page);
            check((await crowded(page)).length === 0, `${tag}: rail places overlap (${(await crowded(page)).join(', ')})`);
            await shot(page, `rail-${tag}`, await railBox(page));
            await (await startCustomize(page)).click();
            await page.locator('nav.v2-rail.is-customizing').waitFor({ timeout: 5_000 });
            await settle(page, 400);
            check((await crowded(page)).length === 0, `${tag}: rail places overlap while customizing (${(await crowded(page)).join(', ')})`);
            await shot(page, `custom-${tag}`, await railBox(page));
            await page.keyboard.press('Escape');
            await page.goto(`${base}/app/settings/appearance`, { waitUntil: 'domcontentloaded' });
            await page.locator('[data-sidebar-list]').waitFor({ timeout: 30_000 });
            await page.locator('[data-sidebar-list]').evaluate((el) => el.closest('section, .el-section, [data-setting]')?.scrollIntoView({ block: 'start' }));
            await settle(page, 600);
            check(await page.locator('[data-sidebar-list]').evaluate((el) => el.scrollWidth <= el.clientWidth + 1), `${tag}: Settings' sidebar list runs wider than its box`);
            await shot(page, `settings-${tag}`);
            await context.close();
        }
    }
} finally {
    await browser.close();
}

if (wrong.length > 0) {
    console.error('Wrong:\n- ' + wrong.join('\n- '));
    process.exit(1);
}
console.log('All checks passed.');
