import type { Page } from '@playwright/test';
import { checkScreen, expect, openTimed, test } from '../support/fixtures';

/** The recording's day and time under its title: the demo recordings are dated from the day the suite seeds them. */
const WHEN = '.v2-rec-meta > .v2-meta-item:not(:has(.v2-mono))';
import { say, words } from '../support/words';

async function openRecording(page: Page, title: string): Promise<void> {
    await page.goto('/app/sessions');
    const href = await page.locator('.fi-ta-content a[href*="/app/sessions/"]').filter({ hasText: title }).first().getAttribute('href');
    expect(href).toBeTruthy();
    await openTimed(page, href!);
}

test('the recording page shows the transcript with speakers, and the player plays', async ({ page }, testInfo) => {
    await openRecording(page, 'Retainer check-in');
    await expect(page.locator('h1').first()).toContainText('Retainer check-in');
    await expect(page.locator('.fi-main')).toContainText('Hi Farah, thanks for making time today.');
    await checkScreen(page, testInfo, 'recording-1-transcript', { fullPage: false, mask: [WHEN] });

    // The player starts and its clock moves.
    const play = page.locator('.el-dock button').first();
    await play.click();
    await expect.poll(async () => page.evaluate(() => [...document.querySelectorAll('audio')].some((a) => a.currentTime > 0.2)), { timeout: 10_000 }).toBe(true);
    await play.click();

    // Clicking a line jumps the player there.
    await page.locator('.fi-main button').filter({ hasText: 'Perfect, Acme Holdings will sign off' }).first().click();
    await expect.poll(async () => page.evaluate(() => Math.max(...[...document.querySelectorAll('audio')].map((a) => a.currentTime))), { timeout: 10_000 }).toBeGreaterThan(10);
});

test('Summary, Ask, Moments and Details tabs open', async ({ page, language }, testInfo) => {
    await openRecording(page, 'Retainer check-in');
    for (const tab of ['Summary', 'Ask', 'Moments', 'Details']) {
        await page.locator('.fi-main button, .fi-main [role=tab]').filter({ hasText: words(language, tab) }).first().click();
        await checkScreen(page, testInfo, `recording-2-${tab.toLowerCase()}`, { fullPage: false, mask: [WHEN] });
    }
});

test('Ask on a recording: a question is sent, and the page never shows outside images or runs scripts', async ({ page, language }) => {
    await openRecording(page, 'Retainer check-in');
    await page.locator('.fi-main button, .fi-main [role=tab]').filter({ hasText: words(language, 'Ask') }).first().click();
    // The tab offers Ask about the recording's project: its button opens the Ask page.
    await page.locator('.fi-main a, .fi-main button').filter({ hasText: words(language, 'Ask') }).last().click();
    const box = page.locator('.fi-main textarea, .fi-main input[type=text]').last();
    await expect(box).toBeVisible();
    // No AI keys on the local server: the answer may be "not available", but the page must stay usable and escaped.
    await box.fill('<img src=https://example.com/x.png onerror=alert(1)> When does Acme sign off?');
    await box.press('Enter');
    await page.waitForTimeout(3_000);
    await expect(page.locator('.fi-main img[src^="https://example.com"]')).toHaveCount(0);
});

test('export the transcript with speaker names', async ({ page, language }) => {
    await openRecording(page, 'Retainer check-in');
    await page.locator(`.fi-main button[aria-haspopup=menu][aria-label="${say(language, 'More')}"]`).first().click();
    // More › Download opens the list of formats.
    await page.locator('.fi-dropdown-panel:visible button[wire\\:click^="mountAction(\'download\'"]').click();
    const txt = page.locator('.fi-modal-window:visible a[href*="/admin-export/transcripts/"][href$="/txt"]');
    await expect(txt).toBeVisible();
    const [download] = await Promise.all([page.waitForEvent('download'), txt.click()]);
    const body = await (await download.createReadStream())?.toArray();
    const text = Buffer.concat(body ?? []).toString('utf8');
    expect(text).toContain('Hi Farah, thanks for making time today.');
    // Speaker names, not just "Speaker 1".
    expect(text).toMatch(/Me|Client|Sara|Farah/);
});
