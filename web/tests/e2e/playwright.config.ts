import { defineConfig, devices } from '@playwright/test';
import path from 'node:path';

/**
 * End-to-end journeys of the website console and the admin panel, on local data only (database/e2e.sqlite).
 * Every journey runs at 1440 and 390 wide, light and dark, in English and in Urdu (right to left): eight projects,
 * each with its own seeded customers (support/seed.php), so they can run side by side.
 */
const web = path.resolve(import.meta.dirname, '../..');
const port = Number(process.env.E2E_PORT ?? 8765);
export const baseURL = process.env.E2E_BASE_URL ?? `http://localhost:${port}`;

/** The app's settings for the suite: local, the e2e SQLite file, mail to the log, no outside services. */
export const serverEnv: Record<string, string> = {
    APP_ENV: 'local',
    APP_DEBUG: 'false',
    APP_URL: baseURL,
    // The test keys phpunit.xml uses (not real keys).
    APP_KEY: 'base64:nYJMlZH4t0o8Y2b+j7Xj7NJ0vAjx7j19RBuNpPvvSaM=',
    ECHOLEDGER_RECORDINGS_KEY: 'RJy7M2dvgxA4hmts8F0LR6RtT3zXp9Ue/7ut0K8VkiU=',
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: path.join(web, 'database/e2e.sqlite'),
    // SQLite has one writer. Its default (deferred) transactions fail at once with "database is locked" when a
    // read inside a transaction turns into a write while another request writes, which parallel tests hit about
    // once in 70 tests. Taking the write lock at the start and waiting up to 20 s for it removes that. Laravel
    // reads these options from the URL's query string; the file still comes from DB_DATABASE.
    DB_URL: 'sqlite://localhost?transaction_mode=IMMEDIATE&busy_timeout=20000',
    // Sessions in the database, as in production: "Sign out everywhere" and the list of signed-in browsers work only
    // there. The cache (sign-in limits, counters) in files: parallel tests would otherwise queue on SQLite's single
    // writer ("database is locked"). The seed turns on SQLite's write-ahead log for the same reason.
    // The visitor's address from X-Forwarded-For when the request comes from this machine: each test that signs in
    // sends its own (support/fixtures.ts), so the per-address sign-in limits count each test's tries, not everyone's.
    // Only on this local server; config/trustedproxy.php lists no proxy unless this is set.
    TRUSTED_PROXIES: '127.0.0.1,::1',
    SESSION_DRIVER: 'database',
    CACHE_STORE: 'file',
    QUEUE_CONNECTION: 'database',
    MAIL_MAILER: 'log',
    LOG_CHANNEL: 'single',
    // The log mailer writes at this level. A .env made from .env.example says warning, and then no emailed code is found.
    LOG_LEVEL: 'debug',
    BCRYPT_ROUNDS: '4',
    ADMIN_EMAIL: 'owner@echoledger.local',
    ADMIN_PASSWORD: 'e2e-owner-pass-123',
    DEMO_SEED: 'true',
    // Madad is shut, as at customers, whatever a .env here says. E2E_MADAD=1 opens it, and support/seed.php then turns on
    // its page for customers: the sweep walks Madad's pages instead of checking that they are shut.
    MADAD_OPEN: process.env.E2E_MADAD === '1' ? 'true' : 'false',
    PHP_CLI_SERVER_WORKERS: '8',
};

const widths = { desktop: { width: 1440, height: 900 }, phone: { width: 390, height: 844 } } as const;
export const projectNames: string[] = [];
const projects = [];
for (const [form, viewport] of Object.entries(widths)) {
    for (const colorScheme of ['light', 'dark'] as const) {
        for (const language of ['en', 'ur'] as const) {
            const name = `${form}-${colorScheme}-${language}`;
            projectNames.push(name);
            projects.push({
                name,
                use: {
                    ...devices['Desktop Chrome'],
                    viewport,
                    colorScheme,
                    isMobile: form === 'phone',
                    hasTouch: form === 'phone',
                    locale: language === 'ur' ? 'ur-PK' : 'en-GB',
                },
                metadata: { language },
            });
        }
    }
}

export default defineConfig({
    testDir: './journeys',
    outputDir: './test-results',
    snapshotPathTemplate: '{testDir}/__pictures__/{projectName}/{testFilePath}/{arg}{ext}',
    globalSetup: './support/global-setup.ts',
    timeout: 90_000,
    expect: {
        timeout: 10_000,
        toHaveScreenshot: { animations: 'disabled', caret: 'hide', maxDiffPixelRatio: 0.02, scale: 'css' },
    },
    fullyParallel: false,
    workers: process.env.E2E_WORKERS ? Number(process.env.E2E_WORKERS) : 4,
    retries: 0,
    reporter: [['list'], ['html', { outputFolder: './playwright-report', open: 'never' }]],
    use: {
        baseURL,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        channel: 'chromium',
    },
    projects,
    webServer: {
        command: `php artisan config:clear -q && php artisan serve --host=localhost --port=${port} --no-reload`,
        cwd: web,
        // A file the PHP server sends itself, without the app: the app needs the database, which global setup makes
        // only once this answers (on a fresh checkout an app address would answer 500 until the wait times out).
        url: `${baseURL}/favicon.svg`,
        env: serverEnv,
        reuseExistingServer: true,
        timeout: 60_000,
        // `artisan serve` runs its PHP workers in their own process group and stops them only on a signal it can
        // catch. Playwright's default stop (SIGKILL) leaves them running and holding the output, so the run never ends.
        gracefulShutdown: { signal: 'SIGTERM', timeout: 15_000 },
    },
});
