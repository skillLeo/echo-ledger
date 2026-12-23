import { createHash, randomBytes } from 'node:crypto';
import http from 'node:http';
import type { AddressInfo } from 'node:net';
import { appears, checkScreen, expect, test } from '../support/fixtures';
import { signInWithPassword } from '../support/sign-in';
import { words } from '../support/words';

// Its own sign-in: the "Confirm it's you" proof lives in the session, and other journeys sharing the stored Pro session
// would save that session over it from another tab.
test.use({ who: 'visitor' });
test.describe.configure({ timeout: 300_000 });

/**
 * Stands in for the AI app: a local page the consent step sends the browser back to, on a free port (the browser
 * follows that redirect itself, so page.route() would not see it).
 */
async function callbackServer(): Promise<{ url: string; received: () => string; close: () => void }> {
    let received = '';
    const server = http.createServer((req, res) => {
        const url = new URL(req.url ?? '/', 'http://localhost');
        if (url.pathname === '/callback') received = url.href;
        res.end('ok');
    });
    await new Promise<void>((resolve) => server.listen(0, 'localhost', resolve));
    const { port } = server.address() as AddressInfo;

    return { url: `http://localhost:${port}/callback`, received: () => received, close: () => server.close() };
}

test('connects an AI app over OAuth (PKCE), uses the MCP server, then disconnects it in Settings', async ({ page, people, language, request }, testInfo) => {
    await signInWithPassword(page, people.pro);
    const app = await callbackServer();
    const CALLBACK = app.url;
    try {
        // Short enough to stay on one line: a longer one wrapped differently as its digits changed, which moved the
        // consent page under its (masked) name.
        const name = `E2E Assistant ${Date.now().toString(36).slice(-6)}`;
        const registered = await (await request.post('/oauth/register', { data: { client_name: name, redirect_uris: [CALLBACK] } })).json();
        expect(registered.client_id).toBeTruthy();

        const verifier = randomBytes(32).toString('base64url');
        const challenge = createHash('sha256').update(verifier).digest('base64url');

        await page.goto(`/oauth/authorize?${new URLSearchParams({
            client_id: registered.client_id, response_type: 'code', redirect_uri: CALLBACK, scope: 'mcp:use', state: 'e2e-state',
            code_challenge: challenge, code_challenge_method: 'S256',
        })}`);
        // Connecting asks to confirm it is you: the password (accounts made with an email code get a code instead).
        const proof = page.locator('input[name=proof]');
        await expect(proof).toBeVisible();
        await checkScreen(page, testInfo, 'mcp-1-confirm', { language: 'en', mask: [':text("E2E Assistant")'] }); // Urdu: BW-16
        await proof.fill(people.pro.password);
        // English or the customer's language: the page is English for Urdu customers while BW-16 is open.
        const go = new RegExp(`${words('en', 'Continue').source}|${words(language, 'Continue').source}`);
        await page.locator('form button[type=submit]').filter({ hasText: go }).first().click();

        // Then the consent page: approve.
        const approve = page.locator('form[action$="/oauth/authorize"]:not(:has(input[name=_method])) button[type=submit]').first();
        if (await appears(approve, 8_000)) {
            await checkScreen(page, testInfo, 'mcp-2-consent', { language: 'en', mask: [':text("E2E Assistant")'] }); // Urdu: BW-16
            await approve.click();
        }
        await expect.poll(app.received, { timeout: 15_000 }).toContain('code=');
        const back = new URL(app.received());
        expect(back.searchParams.get('state')).toBe('e2e-state');

        // The code works once, only with the right verifier.
        const wrong = await request.post('/oauth/token', { form: { grant_type: 'authorization_code', client_id: registered.client_id, redirect_uri: CALLBACK, code: back.searchParams.get('code')!, code_verifier: randomBytes(32).toString('base64url') } });
        expect(wrong.status()).toBeGreaterThanOrEqual(400);
        const token = await request.post('/oauth/token', { form: { grant_type: 'authorization_code', client_id: registered.client_id, redirect_uri: CALLBACK, code: back.searchParams.get('code')!, code_verifier: verifier } });
        expect(token.ok(), 'the right verifier still gets a token').toBe(true);
        const { access_token: access } = await token.json();
        const mcp = await request.post('/mcp', {
            headers: { authorization: `Bearer ${access}`, accept: 'application/json, text/event-stream' },
            data: { jsonrpc: '2.0', id: 1, method: 'tools/list', params: {} },
        });
        expect(mcp.status()).toBe(200);

        // Settings › Devices lists the app; Disconnect removes it and its token stops working.
        await page.goto('/app/settings/devices');
        const row = page.locator('.el-set-row:not(:has(.el-set-row))').filter({ hasText: name });
        await expect(row).toBeVisible();
        await checkScreen(page, testInfo, 'mcp-3-connected', { mask: ['.el-set-row time'] });
        await row.locator('button.is-danger').click();
        await page.locator('.fi-modal-window:visible').locator('button.fi-color-danger, button[type=submit]').last().click();
        await expect(row).toHaveCount(0);
        const after = await request.post('/mcp', {
            headers: { authorization: `Bearer ${access}`, accept: 'application/json, text/event-stream' },
            data: { jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} },
        });
        expect(after.status()).toBe(401);
    } finally {
        app.close();
    }
});

test('the MCP server refuses calls without a token', async ({ request }) => {
    const answer = await request.post('/mcp', { headers: { accept: 'application/json, text/event-stream' }, data: { jsonrpc: '2.0', id: 1, method: 'tools/list', params: {} } });
    expect(answer.status()).toBe(401);
});
