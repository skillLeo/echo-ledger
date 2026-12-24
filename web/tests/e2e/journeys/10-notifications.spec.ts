import { checkScreen, expect, openTimed, settle, test } from '../support/fixtures';

test('Activity lists the notices; opening one marks it read and goes where it is about', async ({ page }, testInfo) => {
    await page.goto('/app');
    // The left bar's Activity shows how many notices wait.
    const badge = page.locator('a[href$="/app/activity"] .el-badge, a[href$="/app/activity"] [class*="badge"]').first();
    const before = Number((await badge.innerText().catch(() => '0')).replace(/\D/g, '') || '0');

    await openTimed(page, '/app/activity');
    // Which notices are Today's and which Earlier depends on the time of day the seed ran: the picture keeps Needs action
    // and leaves out the groups after it.
    await checkScreen(page, testInfo, 'notifications-1-activity', {
        mask: ['.fi-main time'],
        hide: ['.el-activity > h2 ~ h2', '.el-activity > h2 ~ h2 ~ *'],
    });
    const open = page.locator('.fi-main button.el-row-btn[wire\\:click^="open("]').first();
    await expect(open).toBeVisible();
    await open.click();
    await settle(page);
    await expect(page).not.toHaveURL(/\/notices\//);

    await page.goto('/app');
    const after = Number((await badge.innerText().catch(() => '0')).replace(/\D/g, '') || '0');
    expect(after).toBeLessThanOrEqual(Math.max(0, before - 1));
});

test('the bell in the header opens the notices panel and Esc closes it', async ({ page }, testInfo) => {
    await page.goto('/app');
    const bell = page.locator('button[aria-label*="otification"], button[aria-label*="ctivity"], [data-bell] button').first();
    test.skip((await bell.count()) === 0, 'Activity is in the left bar in this design (no header bell)');
    await bell.click();
    const panel = page.locator('.fi-modal-window, [role=dialog]').last();
    await expect(panel).toBeVisible();
    await checkScreen(page, testInfo, 'notifications-2-panel');
    await page.keyboard.press('Escape');
    await expect(panel).toBeHidden();
});
