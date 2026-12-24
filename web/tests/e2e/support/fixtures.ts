import AxeBuilder from '@axe-core/playwright';
import { test as base, expect, type Locator, type Page, type TestInfo } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { serverEnv } from '../playwright.config';
import { type Account, accounts, type ProjectAccounts, statePath } from './accounts';

export type Who = 'pro' | 'free' | 'sweep' | 'styler' | 'uploader' | 'librarian' | 'admin' | 'visitor';

/**
 * The guard on every page a test opens: console errors, uncaught page errors, Content Security Policy violations,
 * failed requests to this site and its answers of 400 or more. A test fails on any of them, unless it says it expects
 * one (allow). Pages a test opens in a context of its own are watched with watch(page).
 */
export class Guard {
    private readonly seen: string[] = [];
    private readonly allowed: RegExp[] = [];

    constructor(private readonly host: string) {}

    /** Problems this test expects (a refusal it checks on purpose), as patterns of the reported line. */
    allow(...patterns: RegExp[]): void {
        this.allowed.push(...patterns);
    }

    async watch(page: Page): Promise<void> {
        // Chrome also prints a CSP refusal to the console; this names the directive and what was blocked.
        await page.addInitScript(() => {
            document.addEventListener('securitypolicyviolation', (event) => {
                const where = event.sourceFile ? ` at ${event.sourceFile.split('/').pop()}:${event.lineNumber}` : '';
                console.error(`CSP violation: ${event.effectiveDirective} blocked ${event.blockedURI || 'inline code'}${where}`);
            });
        });
        const sameSite = (url: string) => {
            try {
                return new URL(url).host === this.host;
            } catch {
                return false;
            }
        };
        const path = (url: string) => {
            const at = new URL(url);
            return at.pathname + (at.search.length > 80 ? at.search.slice(0, 80) + '…' : at.search);
        };
        page.on('console', (message) => {
            if (message.type() === 'error') this.seen.push(`console: ${message.text().slice(0, 300)}`);
        });
        page.on('pageerror', (error) => this.seen.push(`page error: ${String(error).slice(0, 300)}`));
        page.on('response', (response) => {
            const url = response.url();
            if (IGNORED.some((re) => re.test(url))) return;
            if (response.status() >= 500 || (response.status() >= 400 && sameSite(url))) {
                this.seen.push(`HTTP ${response.status()} ${response.request().method()} ${sameSite(url) ? path(url) : url}`);
            }
        });
        page.on('requestfailed', (request) => {
            const why = request.failure()?.errorText ?? '';
            // A request the page itself cancelled (it navigated on, or a player asked for another range) is not a failure.
            if (why.includes('ERR_ABORTED') || IGNORED.some((re) => re.test(request.url())) || !sameSite(request.url())) return;
            this.seen.push(`request failed: ${request.method()} ${path(request.url())} ${why}`);
        });
    }

    problems(): string[] {
        return this.seen.filter((line) => !this.allowed.some((re) => re.test(line)));
    }

    /** How many problems were seen so far: pass it to since() to read what one step caused. */
    count(): number {
        return this.seen.length;
    }

    since(mark: number): string[] {
        return this.seen.slice(mark).filter((line) => !this.allowed.some((re) => re.test(line)));
    }
}

type Fixtures = {
    /** Who the page is signed in as: the project's Pro customer by default. */
    who: Who;
    /** The project's seeded accounts. */
    people: ProjectAccounts & { admin: Account };
    /** The project's language. */
    language: 'en' | 'ur';
    /** The guard on the test's page (see Guard), checked after each test. */
    problems: Guard;
};

const MAIL_LOG = path.resolve(import.meta.dirname, '../../../storage/logs/laravel.log');

/** Requests that may fail without it being the page's fault. */
const IGNORED = [/challenges\.cloudflare\.com/, /\/favicon\.ico$/];

/**
 * The address a test that signs in itself (who: visitor) comes from. The sign-in and sign-up pages limit each address to
 * a few tries a minute, and every test reaches the local server from 127.0.0.1: tests running side by side used up each
 * other's tries. The suite's server believes X-Forwarded-For from 127.0.0.1 (TRUSTED_PROXIES in playwright.config.ts),
 * so each such test sends an address of its own, as each customer has one, made from its name so that it is the same on
 * every run. A test with more tries of its own than the limit still meets it.
 */
function visitorAddress(testInfo: TestInfo): string {
    const hash = createHash('sha256').update(`${testInfo.project.name} ${testInfo.titlePath.join(' ')}`).digest();

    return `10.${hash[0]}.${hash[1]}.${1 + (hash[2] % 254)}`;
}

export const test = base.extend<Fixtures>({
    who: ['pro', { option: true }],
    people: async ({}, use, testInfo) => {
        const all = accounts();
        await use({ ...all.projects[testInfo.project.name], admin: all.admin });
    },
    language: async ({}, use, testInfo) => {
        await use((testInfo.project.metadata.language as 'en' | 'ur') ?? 'en');
    },
    storageState: async ({ who, people }, use) => {
        await use(who === 'visitor' ? { cookies: [], origins: [] } : statePath(who === 'admin' ? people.admin : people[who]));
    },
    extraHTTPHeaders: async ({ who, extraHTTPHeaders }, use, testInfo) => {
        await use(who === 'visitor' ? { ...extraHTTPHeaders, 'X-Forwarded-For': visitorAddress(testInfo) } : extraHTTPHeaders);
    },
    problems: [
        async ({ page, baseURL }, use, testInfo) => {
            const guard = new Guard(new URL(baseURL ?? 'http://localhost').host);
            await guard.watch(page);
            await use(guard);
            const problems = guard.problems();
            if (problems.length > 0) {
                await testInfo.attach('page-problems', { body: problems.join('\n'), contentType: 'text/plain' });
            }
            expect.soft(problems, 'console errors, CSP violations and failed requests').toEqual([]);
        },
        { auto: true },
    ],
});

export { expect };

/**
 * Accessibility problems already reported (bug ids BW-xx): each has its own test.fail() test (known-bugs.spec.ts,
 * 13-appearance.spec.ts), so screens do not fail on them twice. `where` limits a line to the pages whose path it
 * matches. Remove a line when its bug is fixed.
 */
const KNOWN_AXE: Array<{ bug: string; rule: string; target: RegExp; where?: RegExp }> = [
    { bug: 'BW-21', rule: 'color-contrast', target: /v2-rail-label|data-views-fold|data-labels-fold|v2-sb-empty/ },
    { bug: 'BW-24', rule: 'color-contrast', target: /\bth(:nth-child\(\d+\))?$/, where: /^\/admin\/customers\/\d+/ },
    { bug: 'BW-25', rule: 'scrollable-region-focusable', target: /^\.fi-ta-content-ctn$/, where: /^\/admin\b/ },
];

/** True when [locator] becomes visible within [timeout] ms (isVisible() alone does not wait). */
export async function appears(locator: Locator, timeout = 5_000): Promise<boolean> {
    return locator.waitFor({ state: 'visible', timeout }).then(() => true, () => false);
}

/** Waits until the page has loaded and Livewire has no request on the way (pages that poll never go network-idle). */
export async function settle(page: Page): Promise<void> {
    await page.waitForLoadState('load');
    // Livewire's first round trips (lazy parts, counts) land within a moment of load.
    await page.waitForTimeout(700);
}

/**
 * Empties a list for its picture: one height, none of its rows shown. For lists whose rows change from run to run (how
 * many lines a log has, how the recordings fall into days at this time of day): the journeys check what the rows say,
 * the picture everything around them. Hidden rows also leave no masked times behind. A style rule, not an inline style,
 * which Livewire's next render would take away. Returns what shows the rows again, for a test that goes on with them.
 */
export async function blankList(page: Page, selector: string, px: number): Promise<() => Promise<void>> {
    const lists = selector.split(',').map((one) => one.trim());
    const style = await page.addStyleTag({
        content: `${lists.join(', ')} { height: ${px}px !important; overflow: hidden !important; }\n`
            + `${lists.map((one) => `${one} > *`).join(', ')} { display: none !important; }`,
    });

    return async () => {
        await style.evaluate((tag) => tag.remove());
        await style.dispose();
    };
}

/**
 * The checks every screen gets: it reads right to left in Urdu, has no sideways scroll, has no serious or critical
 * accessibility problem (apart from the known ones above), and matches its picture for this width, scheme and language.
 */
export async function checkScreen(
    page: Page,
    testInfo: TestInfo,
    name: string,
    options: { mask?: string[]; hide?: string[]; fullPage?: boolean; language?: 'en' | 'ur' } = {},
): Promise<void> {
    // language: for a page that is English whatever the person's language (the staff's admin panel), or one that is
    // English for Urdu customers by an open bug with its own known-bugs test.
    const language = options.language ?? (testInfo.project.metadata.language as string);
    await settle(page);
    // The direction the page really reads in (an English page without a dir attribute still reads left to right).
    const direction = await page.evaluate(() => getComputedStyle(document.body).direction);
    expect.soft(direction, 'page direction').toBe(language === 'ur' ? 'rtl' : 'ltr');

    const sideways = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect.soft(sideways, 'no sideways scrolling').toBeLessThanOrEqual(1);

    expect.soft(await seriousAxe(page), 'serious or critical accessibility problems').toEqual([]);

    // hide: left out of the picture (a pop-up whose height changes with its words, a part that changes with the time of
    // day): a mask would show that changing size, and the masked times inside it.
    const hidden = options.hide?.length
        ? await page.addStyleTag({ content: `${options.hide.join(', ')} { display: none !important; }` })
        : null;
    await expect.soft(page).toHaveScreenshot(`${name}.png`, {
        fullPage: options.fullPage ?? false,
        mask: [page.locator('time, [data-relative-time]'), ...(options.mask ?? []).map((s) => page.locator(s))],
    });
    await hidden?.evaluate((tag) => tag.remove());
}

/** The page's serious and critical accessibility problems (WCAG 2.1 A and AA), apart from the known ones above. */
export async function seriousAxe(page: Page): Promise<string[]> {
    const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();

    const where = new URL(page.url()).pathname;

    return axe.violations
        .filter((v) => v.impact === 'serious' || v.impact === 'critical')
        .flatMap((v) => v.nodes.map((n) => ({ rule: v.id, target: n.target.join(' ') })))
        .filter((n) => !KNOWN_AXE.some((k) => k.rule === n.rule && k.target.test(n.target) && (k.where?.test(where) ?? true)))
        .map((n) => `${n.rule}: ${n.target}`);
}

/**
 * Opens [url] and returns how long it took to load. The 2-second budget is checked only in the speed pass
 * (E2E_SPEED=1, one worker), because the local PHP server under parallel tests is slower than production.
 */
export async function openTimed(page: Page, url: string): Promise<number> {
    const started = Date.now();
    const response = await page.goto(url, { waitUntil: 'load' });
    const took = Date.now() - started;
    expect(response?.status(), `${url} status`).toBeLessThan(400);
    test.info().annotations.push({ type: 'load-ms', description: `${url} ${took}` });
    if (process.env.E2E_SPEED === '1') {
        expect.soft(took, `${url} loads within 2 s`).toBeLessThan(2_000);
    }

    return took;
}

/**
 * Call just before asking for an emailed code. Returns where the local mail log ends now: pass it to mailedCode to read
 * only mail sent after this point. Signed-in tests all ask from 127.0.0.1, so the earlier codes' address is forgotten
 * first (the server allows a few codes per address an hour).
 */
export function mailMark(): number {
    seedCommand('forget-code-ips');
    return fs.existsSync(MAIL_LOG) ? fs.statSync(MAIL_LOG).size : 0;
}

/** Runs one of support/seed.php's commands on the local e2e database (it refuses any other). */
export function seedCommand(...args: string[]): void {
    execFileSync('php', [path.join(import.meta.dirname, 'seed.php'), ...args], {
        cwd: path.resolve(import.meta.dirname, '../../..'),
        env: { ...process.env, ...serverEnv },
        timeout: 60_000,
    });
}

/**
 * The six-digit code in the newest mail to [email] since [mark] (mail goes to the local log in the suite). The log keeps
 * the raw mail: Urdu text is quoted-printable, which puts other digits right beside the code in the subject, and the
 * Message-ID may hold six digits in a row. So the mail is decoded first and the code read from its own line.
 */
export async function mailedCode(email: string, mark: number): Promise<string> {
    for (let i = 0; i < 120; i++) {
        const text = fs.existsSync(MAIL_LOG) ? unquote(fs.readFileSync(MAIL_LOG).subarray(mark)) : '';
        const mails = text.split(/\n(?=\[\d{4}-\d{2}-\d{2} )/).filter((entry) => entry.includes(email));
        const code = mails.at(-1)?.match(/^[ \t]*(\d{6})[ \t]*\r?$/m)?.[1];
        if (code) return code;
        await new Promise((resolve) => setTimeout(resolve, 250));
    }
    throw new Error(`No code was mailed to ${email}`);
}

/** Mail as the person reads it: quoted-printable soft line breaks joined and =XX bytes put back, read as UTF-8. */
export function unquote(raw: Buffer): string {
    const bytes = raw.toString('latin1').replace(/=\r?\n/g, '').replace(/=([0-9A-F]{2})/g, (_, hex: string) => String.fromCharCode(parseInt(hex, 16)));

    return Buffer.from(bytes, 'latin1').toString('utf8');
}
