import { appears, blankList, checkScreen, expect, openTimed, test } from '../support/fixtures';
import { words } from '../support/words';

// Its own account: it deletes two recordings and restores them, which would pull them from under the recording journey
// running beside it in pro's library.
test.use({ who: 'librarian' });
test.describe.configure({ mode: 'serial' });

/** The list grows with how the recordings fall into days at this time of day: the pictures show it empty (blankList). */
const LIST = '.fi-ta-content-ctn, .fi-ta-content';

test('Library lists the recordings, grouped by day', async ({ page }, testInfo) => {
    await openTimed(page, '/app/sessions');
    await expect(page.locator('.fi-ta-content a[href*="/app/sessions/"]').first()).toBeVisible();
    await blankList(page, LIST, 480);
    await checkScreen(page, testInfo, 'library-1-all', { fullPage: false, mask: [LIST] });
});

test('search finds a recording by its words', async ({ page }) => {
    await page.goto('/app/sessions');
    const search = page.locator('input[wire\\:model\\.live\\.debounce\\.500ms="tableSearch"]').first();
    // On a phone the search may sit behind its button.
    if (!(await search.isVisible())) await page.locator('.fi-main button[aria-label*="earch" i], .fi-main button:has(.fi-icon)').first().click().catch(() => {});
    await search.fill('Telehealth');
    const rows = page.locator('.fi-ta-content a[href*="/app/sessions/"]');
    await expect(rows.filter({ hasText: 'Telehealth rollout' }).first()).toBeVisible();
    await expect(rows.filter({ hasText: 'Weekly sync' })).toHaveCount(0);

    await search.fill('zzzz-nothing-matches');
    await expect(rows).toHaveCount(0);
    await expect(page.locator('.fi-ta-empty-state, .fi-ta-content')).toBeVisible();
});

test('filters by app and by type tab', async ({ page, language }, testInfo) => {
    await page.goto('/app/sessions');
    const rows = page.locator('.fi-ta-content a[href*="/app/sessions/"]');
    await page.locator('.fi-main button').filter({ hasText: words(language, 'Filters') }).first().click();
    const zoom = page.locator('input[name=source][value=zoom]');
    await expect(zoom).toBeVisible();
    // No mask: on a phone the filters cover the list, and a mask is drawn over everything in its place.
    const showRows = await blankList(page, LIST, 480);
    await checkScreen(page, testInfo, 'library-2-filters', { fullPage: false });
    await showRows();
    await zoom.check();
    await page.keyboard.press('Escape');
    await expect(rows.filter({ hasText: 'Telehealth rollout' }).first()).toBeVisible();
    await expect(rows.filter({ hasText: 'Retainer check-in' })).toHaveCount(0);

    await page.goto('/app/sessions');
    await page.locator('.fi-main').getByRole('tab', { name: words(language, 'Meetings') }).or(page.locator('.fi-main button').filter({ hasText: words(language, 'Meetings') })).first().click();
    await expect(rows.filter({ hasText: 'Weekly sync' }).first()).toBeVisible();
    await expect(rows.filter({ hasText: 'Retainer check-in' })).toHaveCount(0);
});

test('bulk: select two, delete, then bring them back from Trash', async ({ page, language }, testInfo) => {
    await page.goto('/app/sessions');
    const boxes = page.locator('.fi-ta-record-checkbox');
    await expect(boxes.first()).toBeAttached();
    await boxes.nth(0).check({ force: true });
    await boxes.nth(1).check({ force: true });
    const bar = page.locator('.fi-main').getByRole('button', { name: words(language, 'Delete') }).first();
    await expect(bar).toBeVisible();
    await checkScreen(page, testInfo, 'library-3-selected', { fullPage: false, mask: ['.fi-ta-content-ctn, .fi-ta-content'] });

    const before = await page.locator('.fi-ta-content a[href*="/app/sessions/"]').count();
    await bar.click();
    const confirm = page.locator('.fi-modal-window:visible');
    if (await appears(confirm, 4_000)) {
        await checkScreen(page, testInfo, 'library-4-delete-confirm', { fullPage: false });
        await confirm.locator('button.fi-color-danger, button[type=submit]').last().click();
    }
    await expect(page.locator('.fi-ta-content a[href*="/app/sessions/"]')).toHaveCount(before - 2, { timeout: 15_000 });

    await page.goto('/app/recently-deleted');
    const restore = page.locator('.fi-main').getByRole('button', { name: words(language, 'Restore') });
    await expect(restore.first()).toBeVisible();
    await checkScreen(page, testInfo, 'library-5-trash', { fullPage: false, mask: ['.fi-ta-content-ctn, .fi-ta-content'] });
    // Restore both (a confirm step, when there is one, is accepted).
    for (let i = 0; i < 2; i++) {
        await restore.first().click();
        const ask = page.locator('.fi-modal-window:visible');
        if (await appears(ask, 3_000)) await ask.locator('button[type=submit], button.fi-color-primary').last().click();
        await expect(page.locator('.fi-modal-window:visible')).toHaveCount(0);
    }
    await page.goto('/app/sessions');
    await expect(page.locator('.fi-ta-content a[href*="/app/sessions/"]')).toHaveCount(before, { timeout: 15_000 });
});
