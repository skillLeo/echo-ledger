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
