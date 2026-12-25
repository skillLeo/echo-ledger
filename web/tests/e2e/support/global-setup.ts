import { chromium, type FullConfig } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { baseURL, projectNames, serverEnv } from '../playwright.config';
import { type Account, accounts, statePath } from './accounts';
import { signInWithPassword, usedCodesDir } from './sign-in';

const web = path.resolve(import.meta.dirname, '../../..');

/**
 * Rebuilds the local e2e database (unless E2E_KEEP_DATA=1), seeds every project's customers, then signs each account of
 * the projects that run in once through the sign-in page and keeps its cookies, so the journeys start signed in.
 */
export default async function globalSetup(config: FullConfig): Promise<void> {
    const env = { ...process.env, ...serverEnv };
    const keep = process.env.E2E_KEEP_DATA === '1' && fs.existsSync(path.join(import.meta.dirname, '../.state/accounts.json'));
    if (!keep) {
        fs.writeFileSync(path.join(web, 'database/e2e.sqlite'), '');
        execFileSync('php', ['artisan', 'config:clear', '-q'], { cwd: web, env, stdio: 'inherit' });
        // Rate limits and sessions of an earlier run live in the file cache.
        execFileSync('php', ['artisan', 'cache:clear', '-q'], { cwd: web, env, stdio: 'inherit' });
        // The connector's OAuth signing keys (storage/oauth-*.key, ignored by git), made once per checkout.
        if (!fs.existsSync(path.join(web, 'storage/oauth-private.key'))) {
            execFileSync('php', ['artisan', 'passport:keys', '-q'], { cwd: web, env, stdio: 'inherit' });
        }
        execFileSync('php', ['tests/e2e/support/seed.php', 'fresh', ...projectNames], { cwd: web, env, stdio: 'inherit', timeout: 600_000 });
        fs.rmSync(path.join(import.meta.dirname, '../.state/cookies'), { recursive: true, force: true });
    }

    fs.rmSync(usedCodesDir, { recursive: true, force: true });
    const all = accounts();
    const running = config.filteredProjects.map((project) => all.projects[project.name]);
    const people: Account[] = [all.admin, ...running.flatMap((p) => [p.pro, p.free, p.styler, p.sweep, p.uploader, p.librarian])];
    const browser = await chromium.launch({ channel: 'chromium' });
    try {
        for (const person of people) {
            const file = statePath(person);
            if (fs.existsSync(file)) continue;
            const context = await browser.newContext({ baseURL });
            const page = await context.newPage();
            await signInWithPassword(page, person);
            fs.mkdirSync(path.dirname(file), { recursive: true });
            await context.storageState({ path: file });
            await context.close();
        }
    } finally {
        await browser.close();
    }
}
