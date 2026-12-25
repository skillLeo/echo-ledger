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

test('the side bar\'s answer may come after its page was left (BW-173)', async ({ page, problems }) => {
    // Opening a notice asks the side bar for its new number and leaves the page at once: on a slow line the answer comes
    // when the next page is already there. Held back here until it is.
    let left = () => {};
    const pageLeft = new Promise<void>((resolve) => { left = resolve; });
    let held = 0;
    await page.route((url) => url.pathname.startsWith('/livewire') && url.pathname.endsWith('/update'), async (route) => {
        if (!(route.request().postData() ?? '').includes('refresh-sidebar')) return route.fallback();
        held += 1;
        const response = await route.fetch();
        await pageLeft;
        await route.fulfill({ response });
    });
    await page.goto('/app/activity');
    const open = page.locator('.fi-main button.el-row-btn[wire\\:click^="open("]').first();
    await expect(open).toBeVisible();
    await page.evaluate(() => {
        const seen = document.documentElement.dataset;
        // Livewire says so on the first page too.
        document.addEventListener('livewire:navigated', () => { if (location.pathname !== '/app/activity') seen.e2eNextPage = 'yes'; });
        (window as unknown as { Livewire: any }).Livewire.interceptMessage(({ message, onFinish }: any) => {
            const { el } = message.component;
            if (el.querySelector('#fi-main-sidebar') !== null) onFinish(() => { if (!el.isConnected) seen.e2eLateAnswer = 'yes'; });
        });
    });
    await open.click();
    const root = page.locator('html');
    await expect(root).toHaveAttribute('data-e2e-next-page', 'yes');
    expect(held, 'the side bar was asked for its new number').toBeGreaterThan(0);
    const before = problems.count();
    left();
    await expect(root).toHaveAttribute('data-e2e-late-answer', 'yes');
    await settle(page);
    expect(problems.since(before), 'what the late answer caused').toEqual([]);
});
