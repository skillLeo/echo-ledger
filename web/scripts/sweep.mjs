// The whole-UI sweep of the web console (FIX-09): every console page in windows 1024 and 1280 px wide, light and dark,
// in the language the signed-in person has set (run once in English and once in Urdu), at 100 % and at 200 % zoom (the
// page half as wide, drawn twice as big). Each page is photographed (the browser page only, never the screen) and checked
// in the page: the page scrolling sideways, text cut without an ellipsis, words past the window's edge, controls on top
// of each other, text over text, English on an Urdu page, Urdu set left to right, and where Tab goes (the desktop
// sweep's checks, desktop/src/v2/gallery/sweepChecks.mjs). Dark is pictured at 1280 and 100 %, and 1024 and 200 %.
// A local server on a scratch database only (see scripts/screenshots.mjs), never production.
//   BASE_URL=http://127.0.0.1:8792 LANG_NOW=ur IDS="<recording id> <project id>" OUT_DIR=… node scripts/sweep.mjs
import { createRequire } from 'node:module';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { focusWalk, layoutAudit, sweepAudit } from '../../desktop/src/v2/gallery/sweepChecks.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_MODULE ?? 'playwright-core');
const base = (process.env.BASE_URL ?? 'http://127.0.0.1:8792').replace(/\/$/, '');
const email = process.env.EMAIL ?? 'owner@echoledger.local';
const password = process.env.PASSWORD ?? 'change-me-now-please';
const lang = process.env.LANG_NOW ?? 'en';
const out = resolve(process.env.OUT_DIR ?? 'sweep-web');
const only = (process.env.ONLY ?? '').split(',').filter(Boolean);
const [recording, project] = (process.env.IDS ?? '').split(' ');
mkdirSync(out, { recursive: true });

/** [name, path, guest]: the console's pages (scripts/screenshots.mjs), a recording and a project of the sample data. */
const PAGES = [
    ['login', '/app/login', true], ['register', '/app/register', true], ['password-reset', '/app/password-reset/request', true],
    ['home', '/app'], ['library', '/app/sessions'], ['library-calls', '/app/sessions?kind=calls'], ['library-failed', '/app/sessions?tab=failed'],
    ['library-whatsapp', '/app/sessions?folder=whatsapp'], ['library-none', '/app/sessions?search=zzzz-nothing-matches'],
    ['recently-deleted', '/app/recently-deleted'], ['shared-with-me', '/app/shared-with-me'], ['shares', '/app/shares'],
    ['request-links', '/app/request-links'], ['projects', '/app/clients'], ['activity', '/app/activity'], ['activity-needs', '/app/activity?show=needs_you'],
    ['ask', '/app/ask'], ['live', '/app/live'], ['search', '/app/search'], ['upload', '/app/upload'], ['usage', '/app/usage'],
    ['workspace', '/app/workspace'], ['devices', '/app/devices'], ['get-the-apps', '/app/get-the-apps'],
    ['settings', '/app/settings'], ['set-appearance', '/app/settings/appearance'], ['set-devices', '/app/settings/devices'],
    ['set-help', '/app/settings/help'], ['set-language', '/app/settings/language'], ['set-notifications', '/app/settings/notifications'],
    ['set-plan', '/app/settings/plan'], ['set-upgrade', '/app/settings/plan/upgrade'], ['set-privacy', '/app/settings/privacy'],
    ['set-profile', '/app/settings/profile'], ['set-security', '/app/settings/security'], ['set-activity', '/app/settings/security/activity'],
    ['set-shortcuts', '/app/settings/shortcuts'], ['set-storage', '/app/settings/storage'], ['set-key', '/app/settings/transcription-key'],
    ...(recording ? [['recording', `/app/sessions/${recording}`]] : []),
    ...(project ? [['project', `/app/clients/${project}`]] : []),
].filter(([name]) => !only.length || only.includes(name));
/** [width, zoom %, theme]. */
const LOOKS = [[1280, 100, 'light'], [1280, 200, 'light'], [1024, 100, 'light'], [1024, 200, 'light'], [1280, 100, 'dark'], [1024, 200, 'dark']];
const HEIGHT = 800;
/** Words that are people's, never the console's: titles, transcripts, names, snippets, what they typed. */
const PEOPLE = ['.v2-lib-row__title', '.v2-lib-row__snippet', '.el-transcript', '.el-segment', '[data-people]', '.fi-ta-text', '.el-memory-item',
    '.fi-header-heading', 'input', 'textarea', '[contenteditable]', '.el-avatar', '.fi-avatar'];
const ur = JSON.parse(readFileSync(join(here, '..', 'lang', 'ur.json'), 'utf8'));
const KEYS = Object.entries(ur).filter(([en, u]) => /[A-Za-z]{2}/.test(en) && String(u).trim() !== en.trim() && !/:[a-z_]+/i.test(en)).map(([en]) => en);

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
const report = [];
/** A signed-in browser state for each theme, made once. */
const states = {};
async function signedIn(theme) {
    if (states[theme]) return states[theme];
    const context = await browser.newContext({ viewport: { width: 1280, height: HEIGHT }, colorScheme: theme });
    const page = await context.newPage();
    page.setDefaultTimeout(90_000);
    await page.goto(`${base}/app/login`);
    await page.fill('input[type=email]', email);
    await page.click('button[type=submit]');
    await page.waitForSelector('input[autocomplete=current-password]');
    await page.fill('input[autocomplete=current-password]', password);
    await page.click('button[type=submit]');
    await page.waitForURL((url) => !url.pathname.endsWith('/login'), { timeout: 60_000 });
    states[theme] = await context.storageState();
    await context.close();
    return states[theme];
}

try {
    for (const [name, path, guest] of PAGES) {
        for (const [width, zoom, theme] of LOOKS) {
            const scale = zoom / 100;
            const context = await browser.newContext({
                viewport: { width: Math.round(width / scale), height: Math.round(HEIGHT / scale) }, deviceScaleFactor: scale, colorScheme: theme,
                reducedMotion: 'reduce', ...(guest ? {} : { storageState: await signedIn(theme) }),
            });
            await context.addInitScript(() => localStorage.setItem('filament:theme:mode', 'system'));
            const page = await context.newPage();
            page.setDefaultTimeout(60_000);
            const errors = [];
            page.on('pageerror', (e) => errors.push(e.message));
            const file = `${name}-${lang}-${theme}-w${width}-z${zoom}.png`;
            try {
                const url = `${base}${path}${guest && lang === 'ur' ? `${path.includes('?') ? '&' : '?'}lang=ur` : ''}`;
                await page.goto(url, { waitUntil: 'load' });
                await page.waitForTimeout(1200);
                await page.screenshot({ path: join(out, file) });
                const issues = [
                    ...(await page.evaluate(layoutAudit, { scope: 'body', ignore: ['.fi-sidebar-close-overlay', '[x-cloak]'] })),
                    ...(await page.evaluate(sweepAudit, { scope: 'body', keys: lang === 'ur' ? KEYS : [], skip: PEOPLE })),
                    ...(theme === 'light' && zoom === 100 ? await focusWalk(page, 25) : []),
                    ...errors.map((e) => `script error: ${e}`),
                ];
                report.push({ file, name, lang, theme, width, zoom, issues });
            } catch (e) {
                report.push({ file, name, lang, theme, width, zoom, issues: [`could not open: ${String(e.message).split('\n')[0]}`] });
            } finally {
                await context.close();
            }
        }
        writeFileSync(join(out, `report-${lang}.json`), JSON.stringify(report, null, 1));
    }
} finally {
    await browser.close();
}
writeFileSync(join(out, `report-${lang}.json`), JSON.stringify(report, null, 1));
console.log(`${report.length} pages, ${report.filter((r) => r.issues.length).length} with findings`);
