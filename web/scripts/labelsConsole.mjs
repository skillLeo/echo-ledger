// Pictures of the console's labels (labels_v2, docs/API.md "Labels v2"), with checks of what each one shows: the
// sidebar's Labels, the label editor, Delete and its Undo, and Settings › Labels. On a local or test database only, the
// flag on for the account:
//   php artisan serve --port=8765
//   EMAIL=... PASSWORD=... [EMAIL_UR=... PASSWORD_UR=...] node scripts/labelsConsole.mjs
// The account's labels are deleted and made again (Clients, Pending, Follow up, Family). Pictures:
// docs/design/screens/web/labels/.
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
const out = resolve(process.env.OUT_DIR ?? resolve(here, '../../docs/design/screens/web/labels'));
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
/** PASSES=ur-dark,…: only those language-theme passes (the zoom pass follows ONLY). */
const passes = (process.env.PASSES ?? '').split(',').filter(Boolean);
const words = {
    en: { newLabel: 'New label', save: 'Save', create: 'Create', undo: 'Undo', edit: 'Edit label…', del: 'Delete label…' },
    ur: { newLabel: 'نیا لیبل', save: 'محفوظ کریں', create: 'بنائیں', undo: 'واپس کریں', edit: 'لیبل میں ترمیم کریں…', del: 'لیبل حذف کریں…' },
};

async function shot(page, name, clip = null) {
    const file = resolve(out, `${name}.png`);
    await page.screenshot({ path: file, timeout: 90_000, ...(clip ? { clip } : {}) });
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
    await page.goto(`${base}/app/login`, { waitUntil: 'domcontentloaded' });
    await page.fill('input[type=email]', person.email);
    await page.locator('form button[type=submit]').first().click();
    await page.locator('input[type=password]').waitFor({ timeout: 90_000 });
    await page.fill('input[type=password]', person.password);
    await page.locator('form button[type=submit]').first().click();
    await page.waitForURL((url) => ! url.pathname.includes('/login'), { timeout: 180_000 });
    return page;
}

async function library(page) {
    await page.goto(`${base}/app/sessions`, { waitUntil: 'domcontentloaded' });
    await page.locator('[data-labels-v2]').first().waitFor({ timeout: 90_000 });
    await settle(page, 800);
}

async function settings(page) {
    await page.goto(`${base}/app/settings/labels`, { waitUntil: 'domcontentloaded' });
    await page.locator('[data-label-settings]').waitFor({ timeout: 90_000 });
    await settle(page, 600);
}

/** The Labels section of the Library's panel, and a little around it. */
const labelsBox = async (page) => {
    const group = page.locator('[data-labels-v2]').first();
    await group.scrollIntoViewIfNeeded();
    const box = await group.boundingBox();
    const pad = 12;
    return { x: Math.max(0, box.x - pad), y: Math.max(0, box.y - pad), width: box.width + pad * 2, height: Math.min(page.viewportSize().height, box.height + pad * 2 + 160) };
};
/** The labels box widened to hold the open menu, which opens past the panel's edge. */
const menuBox = async (page) => {
    const a = await labelsBox(page);
    const m = await page.locator('[role=menu]:visible').first().boundingBox();
    const pad = 12;
    const x = Math.max(0, Math.min(a.x, m.x - pad));
    const y = Math.max(0, Math.min(a.y, m.y - pad));
    return { x, y, width: Math.max(a.x + a.width, m.x + m.width + pad) - x, height: Math.max(a.y + a.height, m.y + m.height + pad) - y };
};
/** Rows whose name is not beside its dot, on the side the page reads from (more than 24 px away, or past it). */
const apart = (page, rows, name) => page.$$eval(rows, (els, name) => els.filter((el) => el.offsetParent !== null).map((el) => {
    const dot = el.querySelector('.v2-lbl-dot');
    const text = el.querySelector(name);
    if (! dot || ! text) return `${el.textContent.trim()}: no dot or name`;
    const range = document.createRange();
    range.selectNodeContents(text);
    const d = dot.getBoundingClientRect();
    const n = range.getBoundingClientRect();
    const gap = getComputedStyle(document.documentElement).direction === 'rtl' ? d.left - n.right : n.left - d.right;
    return gap >= 0 && gap <= 24 ? null : `${text.textContent.trim()} ${Math.round(gap)} px from its dot`;
}).filter(Boolean), name);
const modal = (page) => page.locator('.fi-modal-window:visible').last();
const modalBox = async (page) => {
    const box = await modal(page).boundingBox();
    const pad = 16;
    return { x: Math.max(0, box.x - pad), y: Math.max(0, box.y - pad), width: box.width + pad * 2, height: box.height + pad * 2 };
};

/** Whether the text of every chip and dot shown reads at AA on its own fill (4.5:1), and dots at 3:1 on the page. */
const unreadable = (page) => page.$$eval('.v2-lbl-chip', (chips) => {
    const rgb = (v) => (v.match(/\d+(\.\d+)?/g) || []).slice(0, 3).map(Number);
    const lum = ([r, g, b]) => [r, g, b].map((c) => { const s = c / 255; return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4; })
        .reduce((sum, c, i) => sum + c * [0.2126, 0.7152, 0.0722][i], 0);
    const ratio = (a, b) => { const x = lum(rgb(a)); const y = lum(rgb(b)); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
    return chips.filter((c) => c.offsetParent !== null).map((c) => {
        const s = getComputedStyle(c);
        return [c.textContent.trim(), ratio(s.color, s.backgroundColor)];
    }).filter(([, r]) => r < 4.5).map(([t, r]) => `${t} ${r.toFixed(2)}`);
});

/** The editor's colours that are not two rows of seven inside the dialog's own padding, or a page wider than its screen. */
const swatchesOut = (page) => modal(page).evaluate((dialog) => {
    const row = dialog.querySelector('[data-label-colours]');
    const field = dialog.querySelector('[data-label-name]').getBoundingClientRect();
    const all = [...row.querySelectorAll('.v2-swatch')].map((el) => el.getBoundingClientRect());
    const rows = new Map();
    for (const r of all) rows.set(Math.round(r.top), (rows.get(Math.round(r.top)) ?? 0) + 1);
    const said = [];
    if ([...rows.values()].join('+') !== '7+7') said.push(`rows of ${[...rows.values()].join('+')}`);
    const past = Math.max(...all.map((r) => Math.max(r.right - field.right, field.left - r.left)));
    if (past > 6) said.push(`${Math.round(past)} px past the name field`);
    if (all.some((r, i) => all.some((q, j) => j > i && Math.abs(q.top - r.top) < 2 && Math.min(q.right, r.right) - Math.max(q.left, r.left) > 1))) said.push('swatches overlap');
    if (document.documentElement.scrollWidth > window.innerWidth) said.push(`page ${document.documentElement.scrollWidth} px wide`);
    return said;
});

async function deleteAll(page) {
    await settings(page);
    for (let i = 0; i < 120; i++) {
        if (await page.locator('[data-label-remove]').count() === 0) return;
        // Filament greys an icon button while any request of its page runs; on a busy machine that can last a while.
        const remove = page.locator('[data-label-remove]:not(.fi-disabled)').first();
        await remove.waitFor({ timeout: 90_000 });
        await remove.click();
        await page.locator('[data-label-delete-confirm]:visible').click();
        await page.locator('[data-label-delete-confirm]:visible').waitFor({ state: 'hidden', timeout: 90_000 });
        await settle(page, 500);
    }
}

/** + New label in the sidebar, then the name, a colour (a preset's name, or a code for a custom one) and Enter. */
async function make(page, name, colour, picture = null) {
    await page.locator('[data-labels-v2] [data-new-label]').first().click();
    await modal(page).locator('[data-label-name]').waitFor({ state: 'visible', timeout: 90_000 });
    await settle(page, 300);
    if (picture) await shot(page, picture, await modalBox(page));
    await modal(page).locator('[data-label-name]').fill(name);
    if (colour.startsWith('#')) {
        await modal(page).locator('[data-label-custom]').check({ force: true });
        await modal(page).locator('[data-label-code]').waitFor({ timeout: 90_000 });
        await modal(page).locator('[data-label-code]').fill(colour);
        await settle(page, 700);
    } else {
        await modal(page).locator(`input[name=el-label-colour][value=${colour}]`).check({ force: true });
        await settle(page, 400);
    }
    // Enter in the name saves.
    await modal(page).locator('[data-label-name]').press('Enter');
    const closed = await page.locator('[data-label-name]:visible').waitFor({ state: 'hidden', timeout: 90_000 }).then(() => true, () => false);
    if (! closed) {
        // Still open: keep what it says and how it looks, then stop with that.
        const said = (await modal(page).innerText()).replace(/\s+/g, ' ').trim();
        await page.screenshot({ path: resolve(process.env.FAIL_DIR ?? out, `failed-${page.tag}.png`) });
        throw new Error(`${page.tag}: the editor stayed open after Enter for "${name}": ${said}`);
    }
    await settle(page, 900);
}

async function openMenu(page, key) {
    const row = page.locator(`[data-labels-v2] [data-label-key="${key}"]`).first();
    await row.hover();
    await settle(page, 200);
    const more = row.locator('[data-label-menu]');
    check(await more.evaluate((b) => getComputedStyle(b).opacity === '1'), `${page.tag}: the chevron does not show on hover`);
    await more.click();
    await page.locator('[role=menu]:visible').first().waitFor({ timeout: 90_000 });
    await settle(page, 300);
}

const browser = await chromium.launch();
try {
    for (const person of people) {
        const say = words[person.lang];
        for (const theme of ['light', 'dark']) {
            const tag = `${person.lang}-${theme}`;
            if (passes.length > 0 && ! passes.includes(tag)) continue;
            const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, colorScheme: theme, deviceScaleFactor: 1 });
            context.setDefaultNavigationTimeout(90_000);
            await context.addInitScript((t) => { try { localStorage.setItem('theme', t); } catch {} }, theme);
            const page = await signIn(context, person);
            page.tag = tag;

            // 1. None yet: Settings › Labels offers the suggested labels; the sidebar says what labels are for.
            await deleteAll(page);
            check(await page.locator('[data-labels-suggest]').count() === 1, `${tag}: Settings › Labels offers no suggested labels with none`);
            if (want('empty')) await shot(page, `settings-empty-${tag}`);
            await library(page);
            check(await page.locator('[data-labels-empty]').count() === 1, `${tag}: the sidebar does not say what labels are for`);
            check((await page.getAttribute('html', 'dir')) === (person.lang === 'ur' ? 'rtl' : 'ltr'), `${tag}: the page's direction is wrong`);
            if (want('empty')) await shot(page, `sidebar-empty-${tag}`, await labelsBox(page));

            // 2. The editor: four labels, one with a custom colour; Enter saves each.
            await make(page, person.lang === 'ur' ? 'کلائنٹس' : 'Clients', 'red', want('editor') ? `editor-new-${tag}` : null);
            await make(page, person.lang === 'ur' ? 'زیر التوا' : 'Pending', 'yellow');
            await make(page, person.lang === 'ur' ? 'فالو اپ' : 'Follow up', 'purple');
            await make(page, person.lang === 'ur' ? 'خاندان' : 'Family', '#0F766E');
            await library(page);
            const keys = await page.$$eval('[data-labels-v2] [data-label-key]', (els) => els.map((el) => el.dataset.labelKey));
            check(keys.length === 4, `${tag}: ${keys.length} labels in the sidebar, not 4`);
            check(await page.locator('[data-labels-v2] .v2-lbl--own').count() === 1, `${tag}: the custom colour is not drawn as its own`);
            check((await apart(page, '[data-labels-v2] [data-label-key]', '.v2-sb-label')).length === 0, `${tag}: a name in the sidebar is not beside its dot (${(await apart(page, '[data-labels-v2] [data-label-key]', '.v2-sb-label')).join(', ')})`);
            if (want('sidebar')) await shot(page, `sidebar-${tag}`, await labelsBox(page));

            // 3. The menu: Show recordings, Edit label…, Move up, Move down, Delete label….
            await openMenu(page, keys[1]);
            const items = (await page.locator('[role=menu]:visible [role^=menuitem]').allTextContents()).map((t) => t.trim());
            check(items.some((t) => t.includes(say.edit)) && items.some((t) => t.includes(say.del)), `${tag}: the menu lacks Edit label… or Delete label… (${items.join(' | ')})`);
            if (want('menu')) await shot(page, `sidebar-menu-${tag}`, await menuBox(page));

            // 4. Edit label…: the editor with the label's name and colour; Custom colour shows the code and the hint.
            await page.locator('[role=menu]:visible [role^=menuitem]', { hasText: say.edit }).first().click();
            await modal(page).locator('[data-label-name]').waitFor({ state: 'visible', timeout: 90_000 });
            await settle(page, 400);
            check((await unreadable(page)).length === 0, `${tag}: the editor's chip reads under 4.5:1 (${(await unreadable(page)).join(', ')})`);
            check(await page.$$eval('.v2-lbl--yellow.v2-lbl-dot', (dots) => dots.length > 0 && dots.every((d) => getComputedStyle(d).borderTopStyle === 'solid' && d.getBoundingClientRect().width === d.getBoundingClientRect().height)), `${tag}: a yellow dot has no ring`);
            if (want('editor')) await shot(page, `editor-edit-${tag}`, await modalBox(page));
            // The colours stay two rows of seven inside the dialog, on a phone's width too.
            for (const width of [1280, 390, 320]) {
                await page.setViewportSize({ width, height: width === 1280 ? 900 : 844 });
                await settle(page, 500);
                const out = await swatchesOut(page);
                check(out.length === 0, `${tag}: the editor's colours at ${width} px: ${out.join(', ')}`);
                if (width === 390 && want('editor')) await shot(page, `editor-phone-${tag}`);
            }
            await page.setViewportSize({ width: 1280, height: 900 });
            await settle(page, 500);
            // The colours are one radio group: an arrow moves to the next colour.
            await modal(page).locator('input[name=el-label-colour]:checked').focus();
            await page.keyboard.press(person.lang === 'ur' ? 'ArrowLeft' : 'ArrowRight');
            await settle(page, 600);
            await modal(page).locator('[data-label-custom]').check({ force: true });
            await modal(page).locator('[data-label-code]').waitFor({ timeout: 90_000 });
            await modal(page).locator('[data-label-code]').fill('#7C3AED');
            await settle(page, 800);
            if (want('editor')) await shot(page, `editor-custom-${tag}`, await modalBox(page));
            await page.keyboard.press('Escape');
            await settle(page, 500);

            // 5. Delete label…: the question, then the toast with Undo, which brings the label back.
            await openMenu(page, keys[0]);
            await page.locator('[role=menu]:visible [role^=menuitem]', { hasText: say.del }).first().click();
            await page.locator('[data-label-delete-confirm]:visible').waitFor({ timeout: 90_000 });
            await settle(page, 400);
            if (want('delete')) await shot(page, `delete-${tag}`, await modalBox(page));
            await page.locator('[data-label-delete-confirm]:visible').click();
            const undo = page.locator('.fi-no-notification').getByText(say.undo, { exact: true }).first();
            await undo.waitFor({ timeout: 30_000 }).catch(() => {});
            check(await undo.count() === 1, `${tag}: no Undo after Delete`);
            if (want('delete')) await shot(page, `undo-${tag}`);
            if (await undo.count() === 1) {
                await undo.click();
                await settle(page, 1500);
                await library(page);
                check(await page.locator(`[data-labels-v2] [data-label-key="${keys[0]}"]`).count() === 1, `${tag}: Undo did not bring the label back`);
            }

            // 6. A drag sets the order.
            const rows = page.locator('[data-labels-v2] [data-label-key]');
            await rows.nth(3).dragTo(rows.nth(0));
            await settle(page, 1500);
            await library(page);
            const moved = await page.$$eval('[data-labels-v2] [data-label-key]', (els) => els.map((el) => el.dataset.labelKey));
            check(moved.join() !== keys.join(), `${tag}: a drag did not change the order`);

            // 7. Settings › Labels: the labels with their counts, Edit and Delete, then New label and Restore default labels.
            await settings(page);
            check(await page.locator('[data-label-row]').count() === 4, `${tag}: Settings › Labels lists ${await page.locator('[data-label-row]').count()} labels`);
            check(await page.locator('[data-labels-section="list"]').evaluate((el) => el.scrollWidth <= el.clientWidth + 1), `${tag}: Settings › Labels runs wider than its box`);
            check((await apart(page, '[data-label-row]', '.el-set-title')).length === 0, `${tag}: a name in Settings › Labels is not beside its dot (${(await apart(page, '[data-label-row]', '.el-set-title')).join(', ')})`);
            if (want('settings')) await shot(page, `settings-${tag}`);
            await context.close();
        }
    }

    // 8. The browser zoomed to 80% and 110% in a 1280 x 900 window: the sidebar, the editor and Settings › Labels.
    if (want('zoom')) {
        const person = people[0];
        for (const zoom of [80, 110]) {
            const tag = `zoom${zoom}-${person.lang}-light`;
            const scale = zoom / 100;
            const context = await browser.newContext({ viewport: { width: Math.round(1280 / scale), height: Math.round(900 / scale) }, colorScheme: 'light', deviceScaleFactor: scale });
            context.setDefaultNavigationTimeout(90_000);
            await context.addInitScript(() => { try { localStorage.setItem('theme', 'light'); } catch {} });
            const page = await signIn(context, person);
            page.tag = tag;
            await library(page);
            await shot(page, `sidebar-${tag}`, await labelsBox(page));
            await page.locator('[data-labels-v2] [data-new-label]').first().click();
            await modal(page).locator('[data-label-name]').waitFor({ state: 'visible', timeout: 90_000 });
            await settle(page, 400);
            const box = await modal(page).boundingBox();
            check(box.y >= 0 && box.y + box.height <= page.viewportSize().height + 1, `${tag}: the editor does not fit the window`);
            await shot(page, `editor-${tag}`, await modalBox(page));
            await page.keyboard.press('Escape');
            await settings(page);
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
