import type { Locator, Page, TestInfo } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { serverEnv } from '../playwright.config';
import { accounts } from '../support/accounts';
import { expect, type Guard, seriousAxe, settle, test } from '../support/fixtures';
import { say } from '../support/words';

/**
 * The sweep: every page of the console, and of the admin panel, as the app's routes list them at run time. Each page
 * is opened, checked (it reads in the customer's direction, nothing scrolls or sticks out sideways, no serious
 * accessibility problem) and then each of its buttons and menus is pressed one at a time: what opens is checked and
 * closed again, and a button that does nothing at all is reported. Console errors, Content Security Policy violations
 * and failed requests fail the page through the guard every test has, and are put down to the press that caused them.
 *
 * Pages behind a record (a recording, a project) are found by following the links on the list pages. Buttons that
 * would change something that cannot simply be closed again (delete, sign out, record, plan changes, anything that
 * calls an outside service) are not pressed: the journeys test those on purpose. In the admin panel, whose settings
 * every test shares, only menus, filters and other buttons that stay in the browser are pressed.
 *
 * Findings: each page writes sweep/<project>/<page>.json in the test results (and attaches it), with a picture of
 * every problem it saw. E2E_SWEEP_CLICKS sets the most buttons pressed on one page (default 25; 0 only opens pages).
 */

type Route = { uri: string; name: string };

type Press = {
    what: string;
    result: 'dialog' | 'menu' | 'navigated' | 'request' | 'changed' | 'popup' | 'download' | 'file' | 'alert' | 'dead' | 'unsure' | 'not-clickable';
    detail?: string;
    problems: string[];
    layout: string[];
    ms?: number;
};

type PageReport = {
    url: string;
    landed: string;
    status: number | null;
    loadMs: number;
    direction: string;
    sideways: number;
    sticksOut: string[];
    axe: string[];
    problems: string[];
    presses: Press[];
    pictures: string[];
    /** Buttons not pressed on purpose (they would change something for good). */
    notPressed: string[];
};

const web = path.resolve(import.meta.dirname, '../../..');
const MAX_PRESSES = Number(process.env.E2E_SWEEP_CLICKS ?? 25);

/** The console's and admin panel's page routes, from the app itself. Sign-in, sign-up and email-link pages are left out. */
function pageRoutes(): Route[] {
    const json = execFileSync('php', ['artisan', 'route:list', '--json'], {
        cwd: web,
        env: { ...process.env, ...serverEnv },
        encoding: 'utf8',
        timeout: 120_000,
        maxBuffer: 64 * 1024 * 1024,
    });

    return (JSON.parse(json) as Array<{ uri: string; name: string | null; method: string }>)
        .filter((r) => r.method.split('|').includes('GET'))
        .map((r) => ({ uri: r.uri, name: r.name ?? '' }))
        .filter((r) => /^(app|admin)(\/|$)/.test(r.uri))
        .filter((r) => /^(filament\.|app\.|legacy\.)/.test(r.name))
        // Sign-in pages, links from emails, the old-address redirect and pictures of payment proofs are not pages to sweep.
        .filter((r) => !/\.auth\.(?!profile$)|^legacy\.console$|upgrade-proofs/.test(r.name))
        // Freemius's return page after a card payment is not there (404) while card_payments is off, as it is in
        // support/seed.php; CardPaymentDoneTest covers it with the flag on and off.
        .filter((r) => !/\.upgrade\.card-done$/.test(r.name));
}

const routes = pageRoutes();

/**
 * Pages that answer 403 while their interface flag is off: skipped, with the flag named, until support/seed.php turns
 * it on. SubmissionsConsoleTest covers the page with the flag on and off.
 */
const BEHIND_FLAG: Record<string, string> = { 'app/submissions': 'request_messages' };

/**
 * Madad's pages and the exact answer each gives while Madad is shut (MADAD_OPEN), as at customers. They are opened all the
 * same, as someone who would have them if it were open: any other answer is a finding. To a customer they are addresses
 * that do not exist; an admin is refused. E2E_MADAD=1 opens Madad, and then they are swept like every other page.
 */
const SHUT_WITH_MADAD: Record<string, 403 | 404> = {
    'app/people': 404,
    'app/people/{project}': 404,
    'admin/ai-in-calls': 403,
    'admin/call-checks': 403,
    'admin/call-numbers': 403,
    'admin/engines-for-calls': 403,
    'admin/keys-for-calls': 403,
    'admin/page-numbers': 403,
};
const madadOpen = serverEnv.MADAD_OPEN === 'true';

/** The path pattern of a route: {x} is one segment, {x?} an optional one. */
function pattern(uri: string): RegExp {
    const parts = uri.split('/').map((segment) => {
        if (/^\{[^}]+\?\}$/.test(segment)) return '(?:/[^/]+)?';
        if (/^\{[^}]+\}$/.test(segment)) return '/[^/]+';

        return '/' + segment.replace(/[.*+?^$()|[\]\\-]/g, '\\$&');
    });

    return new RegExp(`^${parts.join('')}$`);
}

/**
 * Words on buttons the sweep never presses (English, and the console's Urdu for them), each from the start of a word;
 * \b after one means the whole word only ("record" but not "recordings", "pay" but not "display").
 */
const RISKY_WORDS = [
    'sign ?out', 'log ?out', 'logout', 'delete', 'remove', 'disconnect', 'revoke', 'reset', 'clear', 'leave', 'cancel', 'withdraw', 'erase',
    'empty', 'forget', 'destroy', 'record\\b', 'start\\b', 'stop\\b', 'end\\b', 'microphone', 'share screen', 'look at screen', 'upgrade',
    'downgrade', 'pay\\b', 'purchase', 'buy\\b', 'subscribe', 'checkout', 'send\\b', 'invite', 'regenerate', 'rotate', 'turn on', 'turn off',
    'enable', 'disable', 'archive', 'trash', 'deactivate', 'approve', 'reject', 'refund', 'ban\\b', 'suspend', 'impersonate', 'dismiss',
    'hide\\b', 'snooze', 'don.t show', 'summar', 'generate', 'transcribe', 'retry', 'analy', 'translate', 'coach', 'help me now', 'language',
    'theme', 'locale', 'pick\\(', 'setlanguage', 'restore', 'classic', 'switch back', 'new design', 'redesign', 'save\\b', 'submit', 'confirm',
    'apply\\b', 'import', 'sync\\b',
].map((word) => `\\b${word}`);
/**
 * Also never pressed in the admin panel: "Collapse sidebar" is kept for the person, and the admin account is one for every
 * project, so one project's sweep would fold the sidebar in the admin pictures the others take at the same time.
 */
const ADMIN_ONLY_RISKY = '\\bcollapse sidebar';
const RISKY_EN = ['Delete', 'Remove', 'Sign out', 'Cancel', 'Reset', 'Disconnect', 'Revoke', 'Clear', 'Leave', 'Record', 'Send', 'Upgrade', 'Archive', 'Dismiss', 'Start', 'Stop', 'Save', 'Restore'];

function riskyPattern(language: string): string {
    const urdu = language === 'ur' ? RISKY_EN.map((w) => say('ur', w)).filter((w) => !/^[A-Za-z ]+$/.test(w)) : [];
    // Urdu script has no \b: a word counts only with no Urdu letter right before or after it (ریکارڈ, not ریکارڈنگز).
    const whole = (w: string) => `(?<![\\u0600-\\u06FF])${w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(?![\\u0600-\\u06FF])`;

    return [...RISKY_WORDS, ...urdu.map(whole)].join('|');
}

/**
 * Helpers inside the page (added before its scripts run). They find the buttons to press, describe them the same way
 * each time (so one can be found again after the page reloads), and count DOM changes.
 */
function pageHelpers(): void {
    const w = window as unknown as Record<string, unknown>;
    w.__sweepChanges = 0;
    new MutationObserver((records) => {
        (w.__sweepChanges as number) += records.length;
    }).observe(document, { subtree: true, childList: true, attributes: true, characterData: true });

    const RISKY_CODE = /classic|design|delete|destroy|remove|logout|signout|revoke|disconnect|locale|language|reset|upgrade|downgrade|archive|trash|approve|reject|invite|forget|leave|cancel|dismiss|restore|purchase|checkout|transcribe|summar|generate|retry|translate|coach|startrecord|stoprecord/i;
    const norm = (text: string | null) => (text ?? '').replace(/\d+/g, '#').replace(/\s+/g, ' ').trim();
    const region = (el: Element) =>
        el.closest('.fi-modal-window, [role=dialog], dialog')
            ? 'dialog'
            : el.closest('.fi-dropdown-panel, [role=menu]')
              ? 'menu'
              : el.closest('.fi-sidebar')
                ? 'sidebar'
                : el.closest('.fi-topbar, .fi-topbar-ctn, .fi-layout-sidebar-toggle-btn-ctn')
                  ? 'topbar'
                  : el.closest('.v2-bn')
                    ? 'bottom bar'
                    : el.closest('.fi-main')
                      ? 'page'
                      : 'other';
    const words = (el: Element) => norm((el as HTMLElement).innerText || el.getAttribute('aria-label') || el.getAttribute('title') || '').slice(0, 50);
    const key = (el: Element) => {
        const wire = el.getAttribute('wire:click');
        const alpine = el.getAttribute('x-on:click') ?? el.getAttribute('@click');

        // Row actions differ only by their record's id, and a row's cells all open the same record: one press stands
        // for all of them.
        const row = el.closest('tr, .fi-ta-row');
        if (row && !el.matches('[aria-haspopup], .fi-dropdown-trigger *')) {
            return [region(el), 'row', wire ? norm(wire) : '', alpine ? norm(alpine).slice(0, 80) : '', el.closest('.fi-ta-actions') ? words(el) : ''].join('|');
        }

        return [region(el), el.tagName, wire ? norm(wire) : '', alpine ? norm(alpine).slice(0, 80) : '', wire ? '' : words(el), norm(el.getAttribute('aria-label'))].join('|');
    };
    const SELECTOR = [
        'button', '[role=button]', '[aria-haspopup]:not(input):not(select)', 'summary', 'a[href="#"]', 'a[href=""]',
        'a:not([href])[x-on\\:click]', '[wire\\:click]:not(input):not(select):not(textarea)',
        '[x-on\\:click]:not(input):not(select):not(textarea):not(label):not(form)',
    ].join(',');
    const NEVER = [
        '[disabled]', '[aria-disabled=true]', '[type=submit]', '[role=switch]', '[role=radio]', '[role=checkbox]', '[role=option]',
        'button[lang]', '.fi-theme-switcher *', '.fi-skip-link', '.fi-modal-close-overlay', '.fi-sidebar-close-overlay',
    ].join(',');
    const shown = (el: Element) => {
        const rect = el.getBoundingClientRect();

        return rect.width > 0 && rect.height > 0 && el.checkVisibility({ opacityProperty: true, visibilityProperty: true });
    };
    // Shown and on the screen: a closed drawer's items (moved off the side) are not buttons to press.
    const visible = (el: Element) => {
        const rect = el.getBoundingClientRect();

        return shown(el) && rect.right > 0 && rect.left < window.innerWidth;
    };

    // Its words and what it calls (not its classes, whose names say where it sits, like "align-start"), or a danger colour:
    // the word that makes it risky, or null.
    const riskWord = (el: Element, risky: RegExp): string | null => {
        const about = [
            (el as HTMLElement).innerText, el.getAttribute('aria-label'), el.getAttribute('title'), el.getAttribute('wire:click'),
            el.getAttribute('x-on:click'), el.getAttribute('href'), el.getAttribute('name'), el.id,
        ].join(' ');

        // What it calls, in any language of the page: method names run words together (switchBackToClassic).
        const code = `${el.getAttribute('wire:click') ?? ''} ${el.getAttribute('x-on:click') ?? ''}`;

        return risky.exec(about)?.[0]
            ?? RISKY_CODE.exec(code)?.[0]
            ?? (el.matches('.fi-color-danger, .fi-color-danger *') ? 'danger colour' : null);
    };

    w.__sweep = {
        /** The buttons left alone on purpose (see RISKY_WORDS), for the report. */
        held(options: { regions: string[]; risky: string }) {
            const risky = new RegExp(options.risky, 'i');
            const out = new Set<string>();
            for (const el of document.querySelectorAll(SELECTOR)) {
                const word = visible(el) && !el.matches(NEVER) && options.regions.includes(region(el)) ? riskWord(el, risky) : null;
                if (word) out.add(`${region(el)}: ${words(el) || el.tagName.toLowerCase()} [${word.trim()}]`);
            }

            return [...out].slice(0, 30);
        },
        /** The buttons to press: [regions] only, without risky ones, one per key, at most [max]. */
        candidates(options: { regions: string[]; risky: string; serverActions: boolean; max: number; skip: string[] }) {
            const risky = new RegExp(options.risky, 'i');
            const seen = new Set(options.skip);
            const found: Array<{ key: string; what: string }> = [];
            for (const el of document.querySelectorAll(SELECTOR)) {
                if (found.length >= options.max) break;
                if (!visible(el) || el.matches(NEVER) || !options.regions.includes(region(el))) continue;
                // A <div> with a click handler is a button only if it looks like one; otherwise it is a wrapper that
                // passes clicks on its links along.
                if (!el.matches('button, a, summary, [role=button], [aria-haspopup]') && getComputedStyle(el).cursor !== 'pointer') continue;
                // A button inside another button or link is pressed through the outer one.
                if (el.parentElement?.closest('button, [role=button], a[href], summary')) continue;
                const wire = el.getAttribute('wire:click') ?? '';
                if (!options.serverActions && wire !== '' && !/^\$(set|toggle)\(|^(?:setActiveTab|toggleTable)/.test(wire)) continue;
                // Opening a menu changes nothing: its items are checked one by one.
                const opener = el.matches('[aria-haspopup]:not([aria-haspopup=false]), .fi-dropdown-trigger, .fi-dropdown-trigger *');
                if (!opener && riskWord(el, risky)) continue;
                const k = key(el);
                if (seen.has(k)) continue;
                seen.add(k);
                found.push({ key: k, what: `${region(el)}: ${words(el) || el.tagName.toLowerCase()}` });
            }

            return found;
        },
        /** Marks the visible element with [k] as the next to press. */
        mark(k: string): boolean {
            for (const el of document.querySelectorAll('[data-sweep-target]')) el.removeAttribute('data-sweep-target');
            for (const el of document.querySelectorAll(SELECTOR)) {
                if (visible(el) && key(el) === k) {
                    el.setAttribute('data-sweep-target', '');

                    return true;
                }
            }

            return false;
        },
        /** Things that reach past the left or right edge of the screen (inside [root]) where nothing clips them. */
        sticksOut(root: string): string[] {
            const out: string[] = [];
            const width = document.documentElement.clientWidth;
            const inside = root.split(',').map((part) => `${part.trim()} *`).join(', ');
            for (const el of document.querySelectorAll(inside)) {
                if (out.length >= 8) break;
                if (el.closest('svg') && el.tagName.toLowerCase() !== 'svg') continue;
                const control = /^(BUTTON|A|INPUT|IMG|SELECT|TEXTAREA|svg)$/.test(el.tagName);
                const ownText = [...el.childNodes].some((n) => n.nodeType === Node.TEXT_NODE && n.textContent!.trim() !== '');
                if (!control && !ownText) continue;
                if (!shown(el)) continue;
                const rect = el.getBoundingClientRect();
                let left = rect.left;
                let right = rect.right;
                for (let parent = el.parentElement; parent && parent !== document.body; parent = parent.parentElement) {
                    if (getComputedStyle(parent).overflowX !== 'visible') {
                        const clip = parent.getBoundingClientRect();
                        left = Math.max(left, clip.left);
                        right = Math.min(right, clip.right);
                    }
                }
                if (right - left < 1) continue;
                if (right > width + 2 || left < -2) {
                    out.push(`${el.tagName.toLowerCase()}${el.classList[0] ? '.' + el.classList[0] : ''} "${words(el).slice(0, 30)}" spans ${Math.round(left)} to ${Math.round(right)} of ${width}`);
                }
            }

            return out;
        },
    };
}

const DIALOG = '.fi-modal-window:visible, [role=dialog]:visible, dialog[open]';
const MENU = '.fi-dropdown-panel:visible, [role=menu]:visible, [role=listbox]:visible';

/** What the page did that a press may have caused, counted once per page (see watch). */
type Activity = { requests: number; popup: number; download: number; file: number; alert: number };

function watch(page: Page, host: string): Activity {
    const activity: Activity = { requests: 0, popup: 0, download: 0, file: 0, alert: 0 };
    page.on('request', (request) => {
        const at = new URL(request.url());
        if (at.host === host && !/\.(js|css|png|svg|woff2?|ico|jpg|webp)$/.test(at.pathname)) activity.requests++;
    });
    page.on('popup', (popup) => {
        activity.popup++;
        void popup.close().catch(() => {});
    });
    page.on('download', () => activity.download++);
    page.on('filechooser', () => activity.file++);
    page.on('dialog', (dialog) => {
        activity.alert++;
        void dialog.dismiss().catch(() => {});
    });

    return activity;
}

class Sweep {
    readonly report: PageReport;
    private pictures = 0;

    constructor(
        private readonly page: Page,
        private readonly guard: Guard,
        private readonly testInfo: TestInfo,
        private readonly activity: Activity,
        private readonly options: { language: string; regions: string[]; serverActions: boolean; risky: string },
        url: string,
    ) {
        this.report = { url, landed: url, status: null, loadMs: 0, direction: '', sideways: 0, sticksOut: [], axe: [], problems: [], presses: [], pictures: [], notPressed: [] };
    }

    /** Opens the page and runs the page checks. */
    async open(): Promise<void> {
        const mark = this.guard.count();
        const started = Date.now();
        const response = await this.page.goto(this.report.url, { waitUntil: 'load' });
        this.report.loadMs = Date.now() - started;
        this.report.status = response?.status() ?? null;
        await settle(this.page);
        this.report.landed = new URL(this.page.url()).pathname;
        this.report.direction = await this.page.evaluate(() => getComputedStyle(document.body).direction);
        this.report.sideways = await this.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        this.report.sticksOut = await this.call<string[]>('sticksOut', '.fi-main, .fi-topbar').catch(() => []);
        this.report.axe = await seriousAxe(this.page).catch((error) => [`axe could not run: ${String(error).slice(0, 80)}`]);
        this.report.problems = this.guard.since(mark);
        if (this.report.sideways > 1 || this.report.sticksOut.length > 0) await this.picture('layout');
        this.save();
    }

    /** Presses each button of the page in turn. */
    async pressAll(skip: Set<string>): Promise<void> {
        if (MAX_PRESSES <= 0 || (this.report.status ?? 500) >= 400) return;
        const list = await this.candidates(MAX_PRESSES, [...skip]);
        this.report.notPressed = await this.call<string[]>('held', { regions: this.options.regions, risky: this.options.risky }).catch(() => []);
        for (const candidate of list) {
            // Menu items count too: one page gets at most MAX_PRESSES presses.
            if (this.report.presses.length >= MAX_PRESSES) break;
            skip.add(candidate.key);
            await this.back();
            const press = await this.press(candidate);
            if (!press) continue;
            this.report.presses.push(press);
            this.save();
            if (press.result === 'menu') await this.pressMenu(candidate, skip);
            await this.closeWhatOpened(press);
        }
    }

    /** The page's findings so far, kept after every press (a page that runs out of time keeps what it found). */
    save(): string {
        const name = (this.report.url.replace(/^\//, '').replace(/[^a-z0-9]+/gi, '-') || 'home').slice(0, 80);
        const file = path.join(this.testInfo.project.outputDir, 'sweep', this.testInfo.project.name, `${name}.json`);
        fs.mkdirSync(path.dirname(file), { recursive: true });
        fs.writeFileSync(file, JSON.stringify(this.report, null, 1));

        return file;
    }

    /** Writes the page's findings and checks them. */
    async finish(): Promise<void> {
        await this.testInfo.attach('sweep.json', { path: this.save(), contentType: 'application/json' });

        const r = this.report;
        const where = `${r.url}`;
        expect.soft(r.status ?? 0, `${where} opens`).toBeLessThan(400);
        if (this.options.language === 'ur' && !r.url.startsWith('/admin')) {
            expect.soft(r.direction, `${where} reads right to left`).toBe('rtl');
        }
        expect.soft(r.sideways, `${where} does not scroll sideways`).toBeLessThanOrEqual(1);
        expect.soft(r.sticksOut, `${where}: nothing sticks out of the screen`).toEqual([]);
        expect.soft(r.axe, `${where}: serious or critical accessibility problems`).toEqual([]);
        const dead = r.presses.filter((p) => p.result === 'dead').map((p) => p.what);
        expect.soft(dead, `${where}: buttons that do nothing`).toEqual([]);
        const layout = r.presses.filter((p) => p.layout.length > 0).map((p) => `${p.what}: ${p.layout.join('; ')}`);
        expect.soft(layout, `${where}: what opens fits the screen and closes`).toEqual([]);
        const blocked = r.presses.filter((p) => p.result === 'not-clickable').map((p) => `${p.what}: ${p.detail}`);
        expect.soft(blocked, `${where}: buttons something else covers`).toEqual([]);
    }

    /** Calls one of the page helpers (adding them first to a page that changed without a full load). */
    private async call<T>(method: 'sticksOut' | 'mark' | 'candidates' | 'held', argument: unknown): Promise<T> {
        type Helpers = { __sweep?: Record<string, (a: unknown) => unknown> };
        const ready = await this.page.evaluate(() => Boolean((window as unknown as Helpers).__sweep)).catch(() => false);
        if (!ready) await this.page.evaluate(pageHelpers);

        return this.page.evaluate(([m, a]) => (window as unknown as Helpers).__sweep![m as string](a), [method, argument] as const) as Promise<T>;
    }

    private candidates(max: number, skip: string[], regions = this.options.regions): Promise<Array<{ key: string; what: string }>> {
        return this.call('candidates', { regions, risky: this.options.risky, serverActions: this.options.serverActions, max, skip });
    }

    private async changes(): Promise<number> {
        return this.page.evaluate(() => (window as unknown as { __sweepChanges?: number }).__sweepChanges ?? 0).catch(() => -1);
    }

    /** Back on the page, with nothing open (or only a menu, with keepMenu). */
    private async back(keepMenu = false): Promise<void> {
        const reload = async () => {
            await this.page.goto(this.report.url, { waitUntil: 'load', timeout: 30_000 }).catch(() => {});
            await settle(this.page);
        };
        if (new URL(this.page.url()).pathname !== this.report.landed) return reload();
        if (await this.page.locator(DIALOG).count()) {
            await this.page.keyboard.press('Escape').catch(() => {});
            await this.page.waitForTimeout(300);
            if (await this.page.locator(DIALOG).count()) return reload();
        }
        // A phone's sidebar drawer that a press opened covers the page: close it.
        const drawer = this.page.locator('.fi-sidebar-close-overlay:visible');
        if (await drawer.count()) {
            await drawer.first().click({ timeout: 3_000 }).catch(() => this.page.keyboard.press('Escape'));
            await this.page.waitForTimeout(300);
        }
        if (!keepMenu && (await this.page.locator(MENU).count())) {
            await this.page.keyboard.press('Escape').catch(() => {});
            await this.page.waitForTimeout(200);
            if (await this.page.locator(MENU).count()) await this.page.mouse.click(2, 2).catch(() => {});
        }
    }

    private async target(key: string): Promise<Locator | null> {
        const marked = await this.call<boolean>('mark', key).catch(() => false);

        return marked ? this.page.locator('[data-sweep-target]').first() : null;
    }

    /** Presses one button and says what it did. */
    private async press(candidate: { key: string; what: string }): Promise<Press | null> {
        const button = await this.target(candidate.key);
        if (!button) return null;
        const mark = this.guard.count();
        const startUrl = this.page.url();
        const started = Date.now();
        await button.scrollIntoViewIfNeeded({ timeout: 3_000 }).catch(() => {});
        await button.hover({ timeout: 2_000 }).catch(() => {});
        // A tooltip from the hover settles first; a page that changes by itself while nothing is pressed is "unsure".
        await this.page.waitForTimeout(300);
        const quiet = { changes: await this.changes(), requests: this.activity.requests };
        await this.page.waitForTimeout(300);
        const noisy = (await this.changes()) !== quiet.changes || this.activity.requests !== quiet.requests;
        const before = { changes: await this.changes(), ...this.activity };
        // A menu item is pressed with its menu open: only a dialog or menu more than before counts as one opening.
        const shown = { dialogs: await this.page.locator(DIALOG).count(), menus: await this.page.locator(MENU).count() };

        const press: Press = { what: candidate.what, result: 'dead', problems: [], layout: [] };
        try {
            await button.click({ timeout: 4_000 });
        } catch (error) {
            press.result = 'not-clickable';
            press.detail = String(error).split('\n').find((line) => /intercepts pointer events|outside of the viewport|not visible/.test(line))?.trim().slice(0, 160) ?? String(error).split('\n')[0].slice(0, 160);
            if (/intercepts|outside/.test(press.detail)) await this.picture(`covered ${candidate.what}`);
            else press.result = 'unsure';

            return press;
        }

        let signal: Press['result'] | null = null;
        for (let i = 0; i < 20 && !signal; i++) {
            await this.page.waitForTimeout(100);
            if (this.page.url() !== startUrl) signal = 'navigated';
            else if ((await this.page.locator(DIALOG).count()) > shown.dialogs) signal = 'dialog';
            else if ((await this.page.locator(MENU).count()) > shown.menus) signal = 'menu';
            else if (this.activity.popup !== before.popup) signal = 'popup';
            else if (this.activity.download !== before.download) signal = 'download';
            else if (this.activity.file !== before.file) signal = 'file';
            else if (this.activity.alert !== before.alert) signal = 'alert';
            else if (this.activity.requests !== before.requests) signal = 'request';
            else if ((await this.changes()) !== before.changes) signal = 'changed';
        }
        if (!signal) {
            // A busy server answers late, and a press waits behind the page's request still on its way (closing the last
            // dialog): wait for the page to go quiet before calling the button dead.
            await this.page.waitForLoadState('networkidle', { timeout: 6_000 }).catch(() => {});
            if (this.page.url() !== startUrl) signal = 'navigated';
            else if ((await this.page.locator(DIALOG).count()) > shown.dialogs) signal = 'dialog';
            else if ((await this.page.locator(MENU).count()) > shown.menus) signal = 'menu';
            else if (this.activity.requests !== before.requests) signal = 'request';
            else if ((await this.changes()) !== before.changes) signal = 'changed';
        }
        if (signal === 'request' || signal === 'changed') {
            // A server answer may still open a dialog or move to another page.
            await this.page.waitForTimeout(900);
            if (this.page.url() !== startUrl) signal = 'navigated';
            else if ((await this.page.locator(DIALOG).count()) > shown.dialogs) signal = 'dialog';
            else if ((await this.page.locator(MENU).count()) > shown.menus) signal = 'menu';
        }
        if (signal === 'navigated') {
            await this.page.waitForLoadState('load').catch(() => {});
            press.detail = new URL(this.page.url()).pathname;
        }
        press.result = signal ?? (noisy ? 'unsure' : 'dead');
        if (press.result === 'dialog') press.layout = await this.checkOpened(DIALOG, 'dialog');
        if (press.result === 'menu') press.layout = await this.checkOpened(MENU, 'menu');
        press.problems = this.guard.since(mark);
        press.ms = Date.now() - started;
        if (press.result === 'dead') await this.picture(`dead ${candidate.what}`);
        if (press.layout.length > 0 || press.problems.length > 0) await this.picture(`${press.result} ${candidate.what}`);

        return press;
    }

    /** A dialog or menu that opened: it fits the screen and does not scroll sideways. */
    private async checkOpened(selector: string, kind: string): Promise<string[]> {
        await this.page.waitForTimeout(300);
        const box = this.page.locator(selector).last();
        const result = await box
            .evaluate((el, k) => {
                const out: string[] = [];
                const rect = el.getBoundingClientRect();
                const width = document.documentElement.clientWidth;
                if (rect.left < -1 || rect.right > width + 1) out.push(`the ${k} spans ${Math.round(rect.left)} to ${Math.round(rect.right)} of ${width}`);
                if (el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).overflowX !== 'visible') out.push(`the ${k} scrolls sideways (${el.scrollWidth} in ${el.clientWidth})`);
                if (rect.height < 8 || rect.width < 8) out.push(`the ${k} is empty (${Math.round(rect.width)}x${Math.round(rect.height)})`);

                return out;
            }, kind)
            .catch(() => [] as string[]);
        const sticking = await this.call<string[]>('sticksOut', '.fi-modal-window, [role=dialog], dialog[open], .fi-dropdown-panel, [role=menu]').catch(() => []);

        return [...result, ...sticking.slice(0, 3)];
    }

    /** Presses each item of the menu [opener] opened (opening it again before each). */
    private async pressMenu(opener: { key: string; what: string }, skip: Set<string>): Promise<void> {
        const items = await this.candidates(5, [...skip], ['menu']).catch(() => [] as Array<{ key: string; what: string }>);
        for (const item of items) {
            if (this.report.presses.length >= MAX_PRESSES) return;
            skip.add(item.key);
            await this.back(true);
            if ((await this.page.locator(MENU).count()) === 0) {
                const trigger = await this.target(opener.key);
                if (!trigger) continue;
                await trigger.click({ timeout: 4_000 }).catch(() => {});
                await this.page.waitForTimeout(300);
            }
            const press = await this.press({ key: item.key, what: `${opener.what} › ${item.what}` });
            if (!press) continue;
            this.report.presses.push(press);
            this.save();
            await this.closeWhatOpened(press);
        }
    }

    /** Closes a dialog or menu with Escape, then its close or cancel button; one that will not close is a finding. */
    private async closeWhatOpened(press: Press): Promise<void> {
        if (press.result !== 'dialog' && press.result !== 'menu') return;
        const selector = press.result === 'dialog' ? DIALOG : MENU;
        await this.page.keyboard.press('Escape').catch(() => {});
        await this.page.waitForTimeout(400);
        if ((await this.page.locator(selector).count()) === 0) return;
        const close = this.page.locator(
            '.fi-modal-window:visible .fi-modal-close-btn, .fi-modal-window:visible button[x-on\\:click="close()"], [role=dialog]:visible [aria-label="Close"], [role=dialog]:visible button[x-on\\:click="close()"]',
        );
        if (await close.count()) {
            await close.first().click({ timeout: 3_000 }).catch(() => {});
            await this.page.waitForTimeout(400);
        } else if (press.result === 'menu') {
            await this.page.mouse.click(2, 2).catch(() => {});
            await this.page.waitForTimeout(300);
        }
        if ((await this.page.locator(selector).count()) > 0) {
            press.layout.push(`the ${press.result} has no way to close it (Escape, close or cancel)`);
            await this.picture(`stuck ${press.what}`);
        }
    }

    private async picture(why: string): Promise<void> {
        if (this.pictures >= 6) return;
        const name = `${++this.pictures}-${why.replace(/[^a-z0-9]+/gi, '-').slice(0, 60)}.png`;
        const file = path.join(this.testInfo.project.outputDir, 'sweep', this.testInfo.project.name, `${this.report.url.replace(/[^a-z0-9]+/gi, '-')}`, name);
        fs.mkdirSync(path.dirname(file), { recursive: true });
        await this.page.screenshot({ path: file }).catch(() => {});
        this.report.pictures.push(path.relative(this.testInfo.project.outputDir, file));
    }
}

/** Example paths for a route with a record in it, found by following links from the nearest page that has none. */
async function examples(page: Page, route: Route, host: string, all: boolean): Promise<string[]> {
    const segments = route.uri.split('/');
    const target = pattern(route.uri);
    const known = routes.map((r) => pattern(r.uri));
    let start = '';
    for (let n = segments.length - 1; n > 0 && !start; n--) {
        const prefix = '/' + segments.slice(0, n).join('/');
        if (!prefix.includes('{') && known.some((re) => re.test(prefix))) start = prefix;
    }
    if (!start) return [];
    // Pages one step closer to the route (a project on the way to its edit page) are followed too.
    const steps = segments.map((_, n) => pattern(segments.slice(0, n + 1).join('/')));
    const queue = [start];
    const found = new Set<string>();
    if (target.test(start)) found.add(start);
    for (let i = 0; i < queue.length && i < 4; i++) {
        await page.goto(queue[i], { waitUntil: 'load' });
        await settle(page);
        const hrefs = await page.locator('a[href]').evaluateAll((links) => links.map((a) => (a as HTMLAnchorElement).href));
        for (const href of hrefs) {
            const at = new URL(href);
            if (at.host !== host) continue;
            if (target.test(at.pathname)) found.add(at.pathname);
            else if (steps.some((re) => re.test(at.pathname)) && !queue.includes(at.pathname) && at.pathname.length > start.length) queue.push(at.pathname);
        }
        if (found.size > 0 && !all) break;
    }

    return [...found].slice(0, all ? 30 : 1);
}

async function sweepPages(
    page: Page,
    problems: Guard,
    testInfo: TestInfo,
    urls: string[],
    options: { language: string; host: string; shell: boolean; admin: boolean },
): Promise<void> {
    const regions = options.shell ? ['page', 'topbar', 'sidebar', 'bottom bar', 'other'] : ['page', 'other'];
    const skip = new Set<string>();
    const risky = riskyPattern(options.language) + (options.admin ? `|${ADMIN_ONLY_RISKY}` : '');
    const activity = watch(page, options.host);
    // The helpers are in place before the page's own scripts on every full load.
    await page.addInitScript(pageHelpers);
    for (const url of urls) {
        await test.step(url, async () => {
            const sweep = new Sweep(page, problems, testInfo, activity, { language: options.language, regions, serverActions: !options.admin, risky }, url);
            await sweep.open();
            await sweep.pressAll(skip);
            await sweep.finish();
        });
    }
}

/** The address of one of this account's own projects on People & projects: shut, it must not open for its owner either. */
async function ownPersonPage(page: Page): Promise<string> {
    await page.goto('/app/clients', { waitUntil: 'load' });
    await settle(page);
    const paths = await page.locator('a[href]').evaluateAll((links) => links.map((a) => new URL((a as HTMLAnchorElement).href).pathname));
    const project = paths.map((at) => /^\/app\/clients\/([0-9a-z]{26})$/i.exec(at)?.[1]).find((id) => id !== undefined);
    expect(project, 'this account has a project of its own').toBeDefined();

    return `/app/people/${project}`;
}

/** Opens a page that is shut on purpose and checks that it gives exactly this answer, at its own address, and nothing else. */
async function checkShut(page: Page, problems: Guard, url: string, status: 403 | 404): Promise<void> {
    const mark = problems.count();
    const response = await page.goto(url, { waitUntil: 'load' });
    await settle(page);
    expect(response?.status(), `${url} is shut`).toBe(status);
    expect(new URL(page.url()).pathname, `${url} sends nobody elsewhere`).toBe(url);
    // The answer itself, and Chrome's own line about it, once each.
    const refused = `HTTP ${status} GET ${url}`;
    const chrome = `console: Failed to load resource: the server responded with a status of ${status} (${status === 403 ? 'Forbidden' : 'Not Found'})`;
    expect(problems.since(mark).sort(), `${url} has no other problem`).toEqual([refused, chrome].sort());
    const exactly = (line: string) => new RegExp(`^${line.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}$`);
    problems.allow(exactly(refused), exactly(chrome));
}

const consoleRoutes = routes.filter((r) => r.uri === 'app' || r.uri.startsWith('app/'));
const adminRoutes = routes.filter((r) => r.uri === 'admin' || r.uri.startsWith('admin/'));

test('every page on the list of Madad\'s shut pages is a page of the app', () => {
    expect(Object.keys(SHUT_WITH_MADAD).filter((uri) => !routes.some((route) => route.uri === uri))).toEqual([]);
});

for (const [panel, list] of [['console', consoleRoutes], ['admin', adminRoutes]] as const) {
    test.describe(`${panel} sweep`, () => {
        test.use({ who: panel === 'admin' ? 'admin' : 'sweep', permissions: ['clipboard-read', 'clipboard-write'] });
        // E2E_SWEEP_PARALLEL=1: its pages side by side, for a machine that runs one project only (GitHub). They share one
        // signed-in account, as a person's tabs do; by itself a sweep takes one worker and leaves the rest to the others.
        test.describe.configure({ timeout: 300_000, mode: process.env.E2E_SWEEP_PARALLEL === '1' ? 'parallel' : 'default' });

        for (const route of list) {
            const hasRecord = route.uri.includes('{');
            test(`${panel} sweep: /${route.uri}`, async ({ page, problems, language, baseURL }, testInfo) => {
                // The admin panel is the staff's, in English: swept once per width and theme.
                test.skip(panel === 'admin' && language !== 'en', 'the admin panel is English');
                const flag = BEHIND_FLAG[route.uri];
                test.skip(flag !== undefined && !(accounts().flags ?? []).includes(flag), `/${route.uri} is behind ${flag}, which is off at launch`);
                const host = new URL(baseURL!).host;
                const shut = madadOpen ? undefined : SHUT_WITH_MADAD[route.uri];
                if (shut !== undefined) {
                    await checkShut(page, problems, hasRecord ? await ownPersonPage(page) : `/${route.uri}`, shut);

                    return;
                }
                const urls = hasRecord ? await examples(page, route, host, route.uri.includes('?}')) : [`/${route.uri}`];
                test.skip(urls.length === 0, `no record to open for /${route.uri} on this account`);
                test.setTimeout(120_000 + urls.length * 240_000);
                // The shell (sidebar, top bar, bottom bar) is the same on every page: its buttons are pressed on Home.
                const shell = route.uri === (panel === 'admin' ? 'admin' : 'app');
                await sweepPages(page, problems, testInfo, urls, { language: panel === 'admin' ? 'en' : language, host, shell, admin: panel === 'admin' });
            });
        }
    });
}
