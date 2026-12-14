// AIX-01: pictures of the console's For AI pieces, English and Urdu, light and dark, for
// docs/design/screens/web/aix-01/: the recording's Download panel with its "For AI, with screens" section, and the page
// a long recording's export waits on (being made, and ready). Each picture is the panel or the page alone.
//
//   php artisan serve --port=8799                 (a local database seeded with db:seed and ConsoleTourSeeder)
//   SESSION=<recording id> MAKING=<export id> READY=<export id> node scripts/aiExportShots.mjs
//   (MAKING: a PDF export still being made; READY: a ZIP export that is ready; both of that recording.)
//
// Needs Playwright (`npm i --no-save playwright-core`, or PLAYWRIGHT_MODULE). Fails when the section or a state is missing.
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_MODULE ?? 'playwright-core');

const base = (process.env.BASE_URL ?? 'http://127.0.0.1:8799').replace(/\/$/, '');
const email = process.env.EMAIL ?? 'owner@echoledger.local';
const password = process.env.PASSWORD ?? 'change-me-now-please';
const { SESSION: session, MAKING: making, READY: ready } = process.env;
if (!session || !making || !ready) {
    console.error('Set SESSION, MAKING and READY.');
    process.exit(2);
}
const out = resolve(process.env.OUT_DIR ?? resolve(here, '../../docs/design/screens/web/aix-01'));
mkdirSync(out, { recursive: true });

const browser = await chromium.launch(process.env.CHROMIUM_PATH ? { executablePath: process.env.CHROMIUM_PATH } : {});
const problems = [];
try {
    // One sign-in for the whole run.
    const first = await browser.newContext();
    const page = await first.newPage();
    await page.goto(`${base}/app/login`);
    await page.fill('input[type=email]', email);
    await page.click('button[type=submit]');
    await page.waitForSelector('input[autocomplete=current-password]');
    await page.fill('input[autocomplete=current-password]', password);
    await page.click('button[type=submit]');
    await page.waitForURL((url) => !url.pathname.endsWith('/login'), { waitUntil: 'domcontentloaded' });

    for (const lang of ['en', 'ur']) {
        // The console's language, as a person sets it (Settings › Profile).
        await page.goto(`${base}/app/settings/profile`, { waitUntil: 'domcontentloaded' });
        const radio = page.locator(`[data-setting="profile.language"] [role=radio][lang=${lang}]`);
        if ((await radio.getAttribute('aria-checked')) !== 'true') {
            await Promise.all([page.waitForEvent('domcontentloaded'), radio.click()]);
            await page.waitForTimeout(1200);
        }
        const signedIn = await first.storageState();
        for (const theme of ['light', 'dark']) {
            const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, colorScheme: theme, reducedMotion: 'reduce', storageState: signedIn });
            await context.addInitScript(() => localStorage.setItem('filament:theme:mode', 'system'));
            // The ready page starts its download: nothing is downloaded for the picture.
            await context.route('**/ai-exports/*/download**', (route) => route.abort());
            const shot = await context.newPage();

            await shot.goto(`${base}/app/sessions/${session}`, { waitUntil: 'domcontentloaded' });
            await shot.waitForTimeout(1200);
            // Download sits in the page's menu: the same action, opened as the menu item opens it.
            await shot.locator(`[wire\\:click^="mountAction('download'"]`).first().evaluate((el) => el.click());
            const modal = shot.locator('.fi-modal-window:visible').first();
            await modal.waitFor();
            const section = modal.locator('.el-download-part').filter({ hasText: lang === 'ur' ? '\u200FAI کے لیے، اسکرینز کے ساتھ' : 'For AI, with screens' });
            if ((await section.count()) === 0) {
                problems.push(`${lang}-${theme}: no For AI section in the Download panel`);
            } else {
                await section.scrollIntoViewIfNeeded();
                await shot.waitForTimeout(400);
                await shot.mouse.move(0, 0);
                await modal.screenshot({ path: resolve(out, `download-panel-${lang}-${theme}.png`) });
            }

            for (const [state, id, format, words] of [
                ['making', making, 'pdf', lang === 'ur' ? 'تیار ہو رہا ہے' : 'Preparing the export for AI'],
                ['ready', ready, 'zip', lang === 'ur' ? 'تیار ہے، ڈاؤن لوڈ ہو رہا ہے' : 'Ready, downloading'],
            ]) {
                const wait = await context.newPage();
                await wait.setViewportSize({ width: 720, height: 420 });
                await wait.goto(`${base}/admin-export/sessions/${session}/ai/${format}?export=${id}`, { waitUntil: 'domcontentloaded' });
                const text = await wait.locator('body').innerText();
                if (!text.includes(words)) problems.push(`${lang}-${theme}: the ${state} page does not say "${words}"`);
                const dir = await wait.evaluate(() => document.documentElement.dir);
                if (lang === 'ur' && dir !== 'rtl') problems.push(`${lang}-${theme}: the ${state} page is not right to left`);
                await wait.screenshot({ path: resolve(out, `waiting-${state}-${lang}-${theme}.png`) });
                await wait.close();
            }
            await context.close();
            console.log(`${lang}-${theme}: done`);
        }
    }
    // Back to English for the account.
    await page.goto(`${base}/app/settings/profile`, { waitUntil: 'domcontentloaded' });
    const english = page.locator('[data-setting="profile.language"] [role=radio][lang=en]');
    if ((await english.getAttribute('aria-checked')) !== 'true') await english.click();
    await first.close();
} finally {
    await browser.close();
}
if (problems.length) {
    console.error(problems.join('\n'));
    process.exit(1);
}
