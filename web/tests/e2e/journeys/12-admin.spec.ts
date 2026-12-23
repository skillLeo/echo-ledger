import { blankList, checkScreen, expect, openTimed, settle, test } from '../support/fixtures';

test.use({ who: 'admin' });

/**
 * The sidebar's counts (upgrade requests waiting): the plans journey of every project adds a request and staff approve
 * it moments later, so the count depends on what runs beside this test.
 */
const COUNTS = '.fi-sidebar-item-badge-ctn';

/** The admin panel is the staff's, in English whatever the project's language. */
const STAFF = 'en';

test('admin: customers list, search, and a customer page', async ({ page, people }, testInfo) => {
    await openTimed(page, '/admin/customers');
    await checkScreen(page, testInfo, 'admin-1-customers', { mask: ['.fi-ta-content-ctn, .fi-ta-content', COUNTS], language: STAFF });
    const search = page.locator('input[wire\\:model\\.live\\.debounce\\.500ms="tableSearch"]').first();
    await search.fill(people.pro.email);
    const row = page.locator('.fi-ta-row, tr').filter({ hasText: people.pro.email });
    await expect(row).toHaveCount(1);
    await row.locator('a[href*="/admin/customers/"]').first().click();
    await expect(page).toHaveURL(/\/admin\/customers\/\d+/);
    await settle(page);
    await expect(page.locator('.fi-main')).toContainText(people.pro.email);
    // The chart's days and the sign-up date move on each day.
    await checkScreen(page, testInfo, 'admin-2-customer', {
        mask: ['.fi-main time, .fi-main [data-relative-time]', '.fi-wi-chart', '.fi-header-subheading', COUNTS],
        language: STAFF,
    });
    // Staff see names and totals, never the recordings themselves.
    await expect(page.locator('.fi-main')).not.toContainText('Hi Farah, thanks for making time today.');
});

test('admin: plans page lists Free, Pro and Business with their prices', async ({ page }, testInfo) => {
    await openTimed(page, '/admin/plans');
    const main = page.locator('.fi-main');
    await expect(main).toContainText('Free');
    await expect(main).toContainText('Pro');
    await expect(main).toContainText('Business');
    await checkScreen(page, testInfo, 'admin-3-plans', { mask: [COUNTS], language: STAFF });
});

test('admin: diagnostics pages open (server usage, device reports, share checks, missed recordings)', async ({ page }, testInfo) => {
    for (const path of ['/admin/server-usage', '/admin/device-reports', '/admin/share-checks', '/admin/missed-recordings', '/admin/activity-log']) {
        await openTimed(page, path);
        // Every test adds lines to the log, and their words change the height of its rows (masked).
        if (path === '/admin/activity-log') await blankList(page, '.fi-ta-content-ctn, .fi-ta-content', 480);
        await checkScreen(page, testInfo, `admin-4${path.replace(/\//g, '-')}`, { mask: ['.fi-ta-content-ctn, .fi-ta-content', '.fi-pagination-overview, .fi-pagination-items', '.fi-wi-chart', COUNTS], language: STAFF });
    }
});

test('a customer cannot open the admin panel', async ({ browser, people }) => {
    const context = await browser.newContext({ storageState: (await import('../support/accounts')).statePath(people.pro) });
    const page = await context.newPage();
    // /admin sends a customer to their own console; the admin pages themselves answer 403.
    await page.goto('/admin');
    await expect(page).toHaveURL(/\/app(\/|$)/);
    for (const path of ['/admin/customers', '/admin/plans', '/admin/upgrade-requests', '/admin/api-credentials']) {
        expect((await page.goto(path))?.status(), path).toBe(403);
    }
    await context.close();
});
