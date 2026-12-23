import { expect, type Locator, type Page } from '@playwright/test';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import type { Account } from './accounts';
import { totp } from './totp';

/**
 * The sign-in page limits each network address to about five sign-ins a minute. Each test signs in from an address of
 * its own (support/fixtures.ts), but a second browser a test opens comes from 127.0.0.1 like the others: when it says
 * "too many attempts", wait for the minute to pass and try again.
 */
export async function step(page: Page, next: Locator, submit: () => Promise<void>): Promise<void> {
    let slow = 0;
    for (let attempt = 0; attempt < 5; attempt++) {
        await submit();
        // The local server under parallel tests may take a while to answer.
        const outcome = await Promise.race([
            next.waitFor({ state: 'visible', timeout: 45_000 }).then(() => 'next' as const),
            page.locator('.fi-no-notification.fi-color-danger, .fi-no-notification:has(.fi-color-danger)').first()
                .waitFor({ state: 'visible', timeout: 45_000 }).then(() => 'limited' as const),
        ]).catch(() => 'timeout' as const);
        if (outcome === 'next') return;
        if (outcome === 'limited') {
            await page.waitForTimeout(61_000);
            continue;
        }
        if (++slow > 1) break;
    }
    await expect(next).toBeVisible();
}

/**
 * Codes already typed, shared by all workers: the app accepts each code once, so a worker claims a code by creating its
 * file (global setup empties the folder).
 */
export const usedCodesDir = path.resolve(import.meta.dirname, '../.state/totp');

/**
 * The authenticator code to type now for [secret]. A code near the end of its 30 s may expire on the way, and a code
 * already used is refused (as it should be): then it waits for the next one.
 */
export async function freshCode(page: Page, secret: string): Promise<string> {
    fs.mkdirSync(usedCodesDir, { recursive: true });
    const key = createHash('sha256').update(secret).digest('hex').slice(0, 16);
    for (;;) {
        if (Date.now() % 30_000 <= 25_000) {
            const code = totp(secret);
            try {
                fs.writeFileSync(path.join(usedCodesDir, `${key}-${code}`), '', { flag: 'wx' });

                return code;
            } catch {
                // Another test typed this one: wait for the next.
            }
        }
        await page.waitForTimeout(30_000 - (Date.now() % 30_000) + 500);
    }
}

/**
 * Runs [typing] while no other test types a code for [secret]. The app takes a code only from a newer 30-second step
 * than the last one it took (as it should), so tests signing in to one account side by side (the admin is one account
 * for every project) type their codes one after another, each waiting for the app's answer: otherwise a newer code
 * typed first turns an older one away.
 */
export async function oneAtATime(secret: string, typing: () => Promise<void>): Promise<void> {
    fs.mkdirSync(usedCodesDir, { recursive: true });
    const lock = path.join(usedCodesDir, `${createHash('sha256').update(secret).digest('hex').slice(0, 16)}.lock`);
    for (;;) {
        try {
            fs.mkdirSync(lock);
            break;
        } catch {
            // Left behind by a run that was stopped half way.
            const since = fs.statSync(lock, { throwIfNoEntry: false })?.mtimeMs;
            if (since !== undefined && Date.now() - since > 120_000) fs.rmSync(lock, { recursive: true, force: true });
            await new Promise((resolve) => setTimeout(resolve, 500));
        }
    }
    try {
        await typing();
    } finally {
        fs.rmSync(lock, { recursive: true, force: true });
    }
}

/** Signs in on the console's sign-in page: email, Continue, password, and the authenticator code when it asks. */
export async function signInWithPassword(page: Page, account: Account): Promise<void> {
    await page.goto('/app/login');
    const email = page.locator('input[type=email]');
    const password = page.locator('input[type=password]');
    await step(page, password, async () => {
        await email.fill(account.email);
        await page.locator('form button[type=submit]').first().click();
    });
    // Next comes the authenticator code, or the console itself (Filament's .fi-main; the sign-in page has .fi-simple-main).
    const after = account.totp ? page.locator('input[autocomplete="one-time-code"]') : page.locator('.fi-main').first();
    await step(page, after, async () => {
        await password.fill(account.password);
        await page.locator('form button[type=submit]').first().click();
    });
    const signedIn = () => page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 45_000 });
    const secret = account.totp;
    if (secret) {
        await oneAtATime(secret, async () => {
            await after.fill(await freshCode(page, secret));
            await signedIn();
        });
    } else {
        await signedIn();
    }
}
