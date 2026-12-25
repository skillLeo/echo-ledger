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

test('BW-98: a font that comes late leaves the open tab in sight, and a bar the person scrolled where it is', async ({ page }) => {
    await openTimed(page, '/app/clients');
    await page.locator('[data-project-card]').filter({ hasText: 'Acme Holdings' }).click();
    await expect(page).toHaveURL(/\/app\/clients\/\d+/);
    await settle(page);
    const project = new URL(page.url()).pathname;
    const bar = page.locator('.el-tabbar[role=tablist]');
    const last = (await bar.locator('[role=tab]').last().getAttribute('id'))!.replace(/^tab-/, '');
    const on = bar.locator('[role=tab][aria-selected=true]');
    const inside = async (): Promise<boolean> => {
        const [b, t] = await Promise.all([bar.boundingBox(), on.boundingBox()]);
        return t!.x >= b!.x - 1 && t!.x + t!.width <= b!.x + b!.width + 1;
    };

    // The fonts wait until they are let go: the Urdu letters are wider than those drawn meanwhile, so the bar grows.
    let hold = Promise.resolve();
    await page.route('**/*.woff2', async (route) => {
        await hold;
        // The page may have moved on by then.
        await route.continue().catch(() => {});
    });
    const openWithLateFonts = async (): Promise<() => Promise<void>> => {
        let letGo = () => {};
        hold = new Promise((resolve) => (letGo = resolve));
        await page.goto(`${project}?tab=${last}`, { waitUntil: 'domcontentloaded' });
        await expect(on).toHaveAttribute('id', `tab-${last}`);
        await expect.poll(inside).toBe(true);

        return async () => {
            letGo();
            await page.waitForLoadState('load');
            // The fonts are there, and two frames have been drawn with them.
            await page.evaluate(async () => {
                await document.fonts.ready;
                await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            });
        };
    };

    let fontsCome = await openWithLateFonts();
    await fontsCome();
    await expect.poll(inside).toBe(true);

    // Back at the first tab by the person's own hand: the bar stays there when the fonts come.
    fontsCome = await openWithLateFonts();
    await bar.evaluate((el) => el.scrollTo({ left: 0 }));
    await fontsCome();
    expect(await bar.evaluate((el) => el.scrollLeft)).toBe(0);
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
