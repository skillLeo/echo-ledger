import AxeBuilder from '@axe-core/playwright';
import type { Page, TestInfo } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { checkScreen, expect, settle, test } from '../support/fixtures';

// Settings › Appearance: every choice changes what it says, on the page and after a reload. Its own account (styler):
// the choices would otherwise change the other journeys' pictures. The last test puts the defaults back.
test.use({ who: 'styler' });
test.describe.configure({ mode: 'serial', timeout: 180_000 });

type Rgb = [number, number, number];

const SETTINGS = '/app/settings/appearance';

/**
 * Picks [value] for the Appearance setting [set] (theme, sidebar, density, clock, library_view) and waits until saved.
 * The theme is kept in the browser (the page says so); the others are saved to the account.
 */
async function pick(page: Page, set: string, value: string): Promise<void> {
    if (!page.url().endsWith(SETTINGS)) {
        await page.goto(SETTINGS);
        await settle(page);
    }
    const saved = set === 'theme'
        ? Promise.resolve()
        : page.waitForResponse((response) => response.url().includes('/livewire') && response.request().method() === 'POST', { timeout: 30_000 });
    await page.locator(`#setting-appearance\\.${set} [x-on\\:click="pick('${value}')"]`).click();
    await saved;
    await expect(page.locator(`#setting-appearance\\.${set} [x-on\\:click="pick('${value}')"]`)).toHaveAttribute('aria-checked', 'true');
}

/** The choice each Appearance setting shows as picked. */
async function picked(page: Page): Promise<Record<string, string>> {
    await page.goto(SETTINGS);
    await settle(page);
    return page.evaluate(() => Object.fromEntries(
        [...document.querySelectorAll('[id^="setting-appearance."]')].map((row) => [
            row.id.replace('setting-appearance.', ''),
            (row.querySelector('[role=radio][aria-checked="true"]')?.getAttribute('x-on:click') ?? '').replace(/^pick\('(.*)'\)$/, '$1'),
        ]),
    ));
}

const colourOf = (page: Page, selector: string): Promise<Rgb> =>
    page.locator(selector).first().evaluate((node) => {
        const [r, g, b] = getComputedStyle(node).backgroundColor.match(/\d+(\.\d+)?/g)!.map(Number);
        return [r, g, b] as Rgb;
    });
const lightness = ([r, g, b]: Rgb) => (0.2126 * r + 0.7152 * g + 0.0722 * b) / 255;
const apart = (a: Rgb, b: Rgb) => Math.max(...a.map((value, i) => Math.abs(value - b[i])));

/** The account's choices before the first test (kept in a file: a failed test starts the next in a new worker). */
let defaults: Record<string, string> = {};
const defaultsFile = (testInfo: TestInfo) => path.resolve(import.meta.dirname, `../.state/appearance-defaults-${testInfo.project.name}.json`);

test.beforeEach(({}, testInfo) => {
    if (Object.keys(defaults).length === 0 && fs.existsSync(defaultsFile(testInfo))) {
        defaults = JSON.parse(fs.readFileSync(defaultsFile(testInfo), 'utf8'));
    }
});

test('Theme: Light and Dark recolour the console, System follows the device, and the choice stays', async ({ page }, testInfo) => {
    defaults = await picked(page);
    fs.mkdirSync(path.dirname(defaultsFile(testInfo)), { recursive: true });
    fs.writeFileSync(defaultsFile(testInfo), JSON.stringify(defaults));
    const device = (testInfo.project.use.colorScheme ?? 'light') as string;

    await pick(page, 'theme', 'light');
    await page.goto('/app/sessions');
    await settle(page);
    await expect(page.locator('html')).not.toHaveClass(/\bdark\b/);
    expect(lightness(await colourOf(page, 'body')), 'Light: a light page').toBeGreaterThan(0.8);

    await pick(page, 'theme', 'dark');
    await page.goto('/app/sessions');
    await settle(page);
    await expect(page.locator('html')).toHaveClass(/\bdark\b/);
    expect(lightness(await colourOf(page, 'body')), 'Dark: a dark page').toBeLessThan(0.25);
    await page.reload();
    await expect(page.locator('html'), 'Dark stays after a reload').toHaveClass(/\bdark\b/);

    await pick(page, 'theme', 'system');
    await page.goto('/app/sessions');
    await settle(page);
    if (device === 'dark') await expect(page.locator('html')).toHaveClass(/\bdark\b/);
    else await expect(page.locator('html')).not.toHaveClass(/\bdark\b/);
});

for (const theme of ['light', 'dark'] as const) {
    test(`Sidebar style: Light, Dark and Soft grey each colour the sidebar (${theme} theme)`, async ({ page }, testInfo) => {
        await pick(page, 'theme', theme);
        const seen: Record<string, Rgb> = {};
        for (const style of ['light', 'soft', 'dark']) {
            await pick(page, 'sidebar', style);
            // On another page, after it loads again: the choice is saved, not only shown.
            await page.goto('/app/sessions');
            await settle(page);
            seen[style] = await colourOf(page, '.fi-sidebar');
            await checkScreen(page, testInfo, `appearance-sidebar-${theme}-${style}`, { mask: ['.fi-main'] });
        }
        await testInfo.attach(`sidebar colours, ${theme} theme`, { body: JSON.stringify(seen), contentType: 'application/json' });
        expect.soft(apart(seen.light, seen.soft), `${theme} theme: Light and Soft grey differ ${JSON.stringify(seen)}`).toBeGreaterThan(6);
        expect.soft(apart(seen.soft, seen.dark), `${theme} theme: Soft grey and Dark differ ${JSON.stringify(seen)}`).toBeGreaterThan(6);
        expect.soft(apart(seen.light, seen.dark), `${theme} theme: Light and Dark differ ${JSON.stringify(seen)}`).toBeGreaterThan(6);
        expect.soft(lightness(seen.light), `${theme} theme: the Light sidebar is lighter than the Dark one ${JSON.stringify(seen)}`).toBeGreaterThan(lightness(seen.dark));
        await pick(page, 'sidebar', defaults.sidebar || 'soft');
    });
}

/**
 * Words inside `root` that stand out from what is behind them by less than WCAG AA asks (4.5:1, or 3:1 for large
 * words). Axe does the same check but gives up when a layer overlaps the words, as the phone drawer does over the page.
 */
function dimWords(root: Element): string[] {
    const parse = (colour: string): number[] => {
        const values = colour.match(/[\d.]+/g)?.map(Number) ?? [0, 0, 0, 0];
        // A color-mix() comes back as "color(srgb 0.74 0.74 0.74)", its channels from 0 to 1, not 0 to 255.
        const [r, g, b, a] = colour.startsWith('color(') ? [...values.slice(0, 3).map((value) => value * 255), values[3]] : values;
        return [r, g, b, a ?? 1];
    };
    const over = (top: number[], bottom: number[]) => [0, 1, 2].map((i) => top[i] * top[3] + bottom[i] * (1 - top[3])).concat(1);
    const luminance = (colour: number[]) => {
        const channel = (value: number) => (value /= 255) <= 0.03928 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
        return 0.2126 * channel(colour[0]) + 0.7152 * channel(colour[1]) + 0.0722 * channel(colour[2]);
    };
    const behind = (node: Element) => {
        const layers: number[][] = [];
        for (let at: Element | null = node; at; at = at.parentElement) {
            const colour = parse(getComputedStyle(at).backgroundColor);
            if (colour[3] > 0) layers.push(colour);
            if (colour[3] === 1) break;
        }
        return layers.reverse().reduce((under, layer) => over(layer, under), [255, 255, 255, 1]);
    };
    const found: string[] = [];
    for (const node of root.querySelectorAll('*')) {
        const text = [...node.childNodes].filter((child) => child.nodeType === Node.TEXT_NODE).map((child) => child.textContent!.trim()).join(' ').trim();
        const box = node.getBoundingClientRect();
        const style = getComputedStyle(node);
        if (!text || style.visibility !== 'visible' || box.width === 0 || box.right <= 0 || box.left >= innerWidth || box.bottom <= 0 || box.top >= innerHeight) continue;
        if (node.closest('[aria-hidden="true"], [hidden]')) continue;
        const back = behind(node);
        const [light, dark] = [luminance(over(parse(style.color), back)), luminance(back)].sort((a, b) => b - a);
        const ratio = (light + 0.05) / (dark + 0.05);
        const size = parseFloat(style.fontSize);
        if (ratio < (size >= 24 || (size >= 18.66 && Number(style.fontWeight) >= 700) ? 3 : 4.5)) found.push(`${text.slice(0, 40)} ${ratio.toFixed(2)}:1`);
    }
    return found;
}

test('BW-21: the Dark sidebar\'s words are readable in the light theme', async ({ page }, testInfo) => {
    await pick(page, 'theme', 'light');
    await pick(page, 'sidebar', 'dark');
    await page.goto('/app/sessions');
    await settle(page);
    // On a phone the sidebar is a drawer behind the top bar's menu button: open it and let it slide fully in.
    if (testInfo.project.name.startsWith('phone')) {
        await page.locator('.v2-tb-menu').click();
        await expect(page.locator('.fi-sidebar')).toBeInViewport({ ratio: 0.95 });
        await page.waitForTimeout(600);
    }
    const dim = await page.locator('.fi-sidebar').first().evaluate(dimWords);
    await testInfo.attach('dim words', { body: JSON.stringify(dim, null, 1), contentType: 'application/json' });
    await pick(page, 'sidebar', defaults.sidebar || 'soft');
    expect(dim).toEqual([]);
});

test('Density: Compact puts the Library rows closer together than Comfortable', async ({ page }) => {
    const height = async () => {
        await page.goto('/app/sessions');
        await settle(page);
        return page.locator('.fi-ta-content').first().evaluate((node) => node.getBoundingClientRect().height);
    };
    await pick(page, 'density', 'comfortable');
    const comfortable = await height();
    await expect(page.locator('html')).toHaveAttribute('data-density', 'comfortable');
    await pick(page, 'density', 'compact');
    const compact = await height();
    await expect(page.locator('html')).toHaveAttribute('data-density', 'compact');
    expect(compact, `Library height: compact ${compact}px, comfortable ${comfortable}px`).toBeLessThan(comfortable - 4);
    await pick(page, 'density', defaults.density || 'comfortable');
});

test('Times: 12-hour shows am/pm, 24-hour shows 13:00–23:59 times', async ({ page, language }) => {
    // The Library table's Date column always shows the time (the list shows it only for today's recordings).
    await pick(page, 'library_view', 'table');
    const times = async () => {
        await page.goto('/app/sessions');
        await settle(page);
        // The outer table box: in table view the rows sit in a real table, outside .fi-ta-content.
        return page.locator('.fi-main .fi-ta-ctn').first().innerText();
    };
    await pick(page, 'clock', '12h');
    const twelve = await times();
    await pick(page, 'clock', '24h');
    const twentyFour = await times();
    await pick(page, 'library_view', defaults.library_view || 'list');
    expect(twelve, 'the times change').not.toBe(twentyFour);
    if (language === 'en') {
        expect(twelve).toMatch(/\b\d{1,2}:\d{2}\s?(am|pm)\b/i);
        expect(twentyFour).not.toMatch(/\b\d{1,2}:\d{2}\s?(am|pm)\b/i);
    }
    await pick(page, 'clock', defaults.clock || '12h');
});

test('Library view: Table shows a table with headings, List does not', async ({ page }) => {
    const tables = async () => {
        await page.goto('/app/sessions');
        await settle(page);
        return page.locator('.fi-main table th').count();
    };
    await pick(page, 'library_view', 'table');
    expect(await tables(), 'Table: column headings').toBeGreaterThan(2);
    await pick(page, 'library_view', 'list');
    expect(await tables(), 'List: no table').toBe(0);
});

test('BW-22: in the Library table every row link has a name', async ({ page }) => {
    await pick(page, 'library_view', 'table');
    await page.goto('/app/sessions');
    await settle(page);
    const axe = await new AxeBuilder({ page }).include('.fi-main').withRules(['link-name']).analyze();
    await pick(page, 'library_view', defaults.library_view || 'list');
    expect(axe.violations.flatMap((v) => v.nodes.map((n) => n.target.join(' ')))).toEqual([]);
});

test('Reset to defaults puts every choice back', async ({ page }) => {
    for (const [set, value] of [['theme', 'dark'], ['sidebar', 'dark'], ['density', 'compact'], ['clock', '24h'], ['library_view', 'table']]) {
        if (defaults[set] !== value) await pick(page, set, value);
    }
    await page.locator('.fi-main [wire\\:click="mountAction(\'resetPage\')"]').click();
    const dialog = page.locator('.fi-modal-window:visible');
    await dialog.locator('.fi-modal-footer-actions button:not([x-on\\:click="close()"])').first().click();
    await expect(dialog).toBeHidden();
    expect(await picked(page)).toEqual(defaults);
    await expect(page.locator('html')).toHaveAttribute('data-density', defaults.density || 'comfortable');
});
