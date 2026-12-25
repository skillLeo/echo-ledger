import { checkScreen, expect, openTimed, settle, test } from '../support/fixtures';
import { words } from '../support/words';

test('Projects: the list, a project page with its recordings, and a new project', async ({ page, language }, testInfo) => {
    await openTimed(page, '/app/clients');
    const acme = page.locator('[data-project-card]').filter({ hasText: 'Acme Holdings' });
    await expect(acme).toBeVisible();
    await checkScreen(page, testInfo, 'projects-1-list');

    await acme.click();
    await expect(page).toHaveURL(/\/app\/clients\/\d+/);
    await settle(page);
    await expect(page.locator('.fi-main')).toContainText('Retainer check-in');
    await checkScreen(page, testInfo, 'projects-2-acme');

    const name = `Launch project ${testInfo.project.name}`;
    await openTimed(page, '/app/clients/create');
    await checkScreen(page, testInfo, 'projects-3-new');
    await page.locator('input[id$="name"], input[id="data.name"]').first().fill(name);
    await page.locator('.fi-main form button[type=submit]').first().click();
    await expect(page).toHaveURL(/\/app\/clients\/\d+/);
    await expect(page.locator('h1').first()).toContainText(name);

    await page.goto('/app/clients');
    await expect(page.locator('[data-project-card]').filter({ hasText: name })).toBeVisible();
    void words(language, 'Projects');
});

test('a project page opened on its last tab shows that tab, also on a phone', async ({ page }) => {
    await openTimed(page, '/app/clients');
    await page.locator('[data-project-card]').filter({ hasText: 'Acme Holdings' }).click();
    await expect(page).toHaveURL(/\/app\/clients\/\d+/);
    await settle(page);
    const bar = page.locator('.el-tabbar[role=tablist]');
    // The last tab is the furthest along: on a phone the bar scrolls sideways and it starts out of sight.
    const last = (await bar.locator('[role=tab]').last().getAttribute('id'))!.replace(/^tab-/, '');
    await page.goto(`${new URL(page.url()).pathname}?tab=${last}`);
    await settle(page);
    const on = bar.locator('[role=tab][aria-selected=true]');
    await expect(on).toHaveAttribute('id', `tab-${last}`);
    // Inside the bar's own box, in both directions (Urdu scrolls the other way).
    const inside = async (): Promise<boolean> => {
        const [b, t] = await Promise.all([bar.boundingBox(), on.boundingBox()]);
        return t!.x >= b!.x - 1 && t!.x + t!.width <= b!.x + b!.width + 1;
    };
    await expect.poll(inside).toBe(true);

    // A tab only partly in sight comes fully into sight once pressed.
    await page.goto(`${new URL(page.url()).pathname}?tab=overview`);
    await settle(page);
    const partly = await bar.locator('[role=tab]').evaluateAll((tabs) => {
        const b = tabs[0].parentElement!.getBoundingClientRect();
        const tab = tabs.find((t) => { const r = t.getBoundingClientRect(); return r.left < b.right && r.right > b.right || r.right > b.left && r.left < b.left; });
        return tab?.id ?? null;
    });
    // On a wide screen every tab fits and none is cut at an edge.
    if (partly !== null) {
        await bar.locator(`#${partly}`).click();
        await expect(bar.locator(`#${partly}`)).toHaveAttribute('aria-selected', 'true');
        await expect.poll(inside).toBe(true);
    }
});

test('a recording moves into a project from its page', async ({ page, language }) => {
    await page.goto('/app/sessions');
    const href = await page.locator('.fi-ta-content a[href*="/app/sessions/"]').filter({ hasText: 'Weekly sync' }).first().getAttribute('href');
    await page.goto(href!);
    await page.locator('.fi-main button').filter({ hasText: words(language, 'Move') }).first().click();
    const dialog = page.locator('.fi-modal-window:visible');
    await expect(dialog).toBeVisible();
    await dialog.locator('select').selectOption({ label: 'Nova Clinics' });
    await dialog.locator('button[type=submit]').click();
    await expect(dialog).toBeHidden();
    await settle(page);
    await expect(page.locator('.fi-main')).toContainText('Nova Clinics');
});
