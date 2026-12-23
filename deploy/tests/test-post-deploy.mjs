// Tests for deploy/smoke/post-deploy.mjs against local fixture servers (HTTPS with a certificate made for the run,
// plus a plain-HTTP one for the redirect): a healthy site passes, and each kind of miss fails with its own line.
//
//   node --test deploy/tests/test-post-deploy.mjs
//
// Needs openssl (to make the certificate). Nothing leaves this machine.

import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import { spawn, execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import http from 'node:http';
import https from 'node:https';

const SCRIPT = new URL('../smoke/post-deploy.mjs', import.meta.url).pathname;
const VERSION = '1.11.0';
const dir = mkdtempSync(join(tmpdir(), 'post-deploy-test-'));
const cert = join(dir, 'cert.pem');
const key = join(dir, 'key.pem');

/** What the fixture site gets wrong, per test. */
let faults = new Set();
/** Every request the fixture servers saw: method, path, and whether it carried a cookie or a credential. */
let seen = [];
let web;
let relay;
let plain;

const SECURE_HEADERS = {
  'Strict-Transport-Security': 'max-age=31536000',
  'Content-Security-Policy': "default-src 'self'; frame-ancestors 'none'",
  'X-Content-Type-Options': 'nosniff',
  'X-Frame-Options': 'DENY',
  'Referrer-Policy': 'same-origin',
};

function webSite(req, res) {
  const path = new URL(req.url, 'https://localhost').pathname;
  const headers = { 'Content-Type': 'text/html; charset=utf-8', ...SECURE_HEADERS };
  if (faults.has('no-hsts')) delete headers['Strict-Transport-Security'];
  if (path === '/healthz') {
    const fail = faults.has('web-health');
    res.writeHead(fail ? 503 : 200, { 'Content-Type': 'application/json' });
    return res.end(JSON.stringify({ status: fail ? 'fail' : 'ok', checks: { database: 'ok', queue: fail ? 'fail' : 'ok' } }));
  }
  if (path === '/downloads/desktop.json') {
    const platforms = {};
    for (const name of ['darwin-aarch64', 'darwin-x86_64', 'windows-x86_64']) {
      platforms[name] = { url: `${web}/downloads/files/${name}.tar.gz`, signature: 'dW50cnVzdGVkIGNvbW1lbnQ=' };
    }
    if (faults.has('unsigned-windows')) platforms['windows-x86_64'].signature = '';
    res.writeHead(200, { 'Content-Type': 'application/json' });
    return res.end(JSON.stringify({ version: VERSION, notes: '', pub_date: '2026-12-23T00:00:00+05:00', platforms }));
  }
  const pages = ['/', '/pricing', '/downloads', '/privacy', '/terms', '/contact', '/app/login'];
  if (pages.includes(path)) {
    if (faults.has('terms-500') && path === '/terms') {
      res.writeHead(500, headers);
      return res.end('Server error');
    }
    res.writeHead(200, headers);
    const shown = faults.has('old-version-shown') ? '1.10.9' : VERSION;
    return res.end(path === '/downloads' ? `<p class="s-meta"><bdi>Version ${shown}</bdi></p>` : '<h1>EchoLedger</h1>');
  }
  res.writeHead(404, headers);
  res.end(faults.has('debug-404')
    ? '<h1>Whoops</h1><pre>Stack trace: #0 /home/app/vendor/laravel/framework/src/Router.php</pre>'
    : '<h1>Not found</h1>');
}

function relaySite(req, res) {
  res.writeHead(200, { 'Content-Type': 'application/json' });
  res.end(JSON.stringify({ status: 'ok', version: '0.1.0' }));
}

function recorded(handler) {
  return (req, res) => {
    seen.push({ method: req.method, path: req.url, credentials: Boolean(req.headers.cookie || req.headers.authorization) });
    handler(req, res);
  };
}

// On `localhost` as the check resolves it (IPv4 or IPv6), never on another interface.
function listen(server) {
  return new Promise((resolve) => server.listen(0, 'localhost', () => resolve(server.address().port)));
}

let servers = [];

before(async () => {
  execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', key, '-out', cert, '-days', '30',
    '-subj', '/CN=localhost', '-addext', 'subjectAltName=DNS:localhost'], { stdio: 'ignore' });
  const tlsOptions = { key: readFileSync(key), cert: readFileSync(cert) };
  const webServer = https.createServer(tlsOptions, recorded(webSite));
  const relayServer = https.createServer(tlsOptions, recorded(relaySite));
  const plainServer = http.createServer(recorded((req, res) => {
    if (faults.has('no-redirect')) {
      res.writeHead(200);
      return res.end('plain');
    }
    res.writeHead(301, { Location: `${web}${req.url}` });
    res.end();
  }));
  servers = [webServer, relayServer, plainServer];
  web = `https://localhost:${await listen(webServer)}`;
  relay = `https://localhost:${await listen(relayServer)}`;
  plain = `http://localhost:${await listen(plainServer)}`;
});

after(() => {
  for (const server of servers) server.close();
  rmSync(dir, { recursive: true, force: true });
});

/** Runs the check against the fixtures (trusting the run's certificate) with `extra` arguments. */
function run(...extra) {
  seen = [];
  return new Promise((resolve) => {
    const child = spawn(process.execPath, [SCRIPT, '--web', web, '--relay', relay, '--web-http', plain, ...extra], {
      env: { ...process.env, NODE_EXTRA_CA_CERTS: cert },
    });
    let out = '';
    child.stdout.on('data', (chunk) => { out += chunk; });
    child.stderr.on('data', (chunk) => { out += chunk; });
    child.on('close', (code) => resolve({ code, out, misses: out.split('\n').filter((line) => line.startsWith('MISS')) }));
  });
}

async function missesWith(fault, ...extra) {
  faults = new Set(fault ? [fault] : []);
  return run(...extra);
}

test('a healthy site passes with GET only, no credentials, and at most 30 requests', async () => {
  const { code, out, misses } = await missesWith(null);
  assert.equal(code, 0, out);
  assert.deepEqual(misses, []);
  assert.match(out, /ALL CHECKS PASSED/);
  assert.ok(seen.length > 0 && seen.length <= 30, `${seen.length} requests`);
  assert.ok(seen.every((request) => request.method === 'GET' && !request.credentials), JSON.stringify(seen));
});

const CASES = [
  ['web-health', [], /web \/healthz: 503 queue/],
  ['no-hsts', [], /page home .*headers missing: HSTS/],
  ['terms-500', [], /page terms .*answered 500/],
  ['no-redirect', [], /HTTP goes to HTTPS: 200/],
  ['debug-404', [], /missing page shows no debug details: 404 page shows/],
  ['unsigned-windows', [], /windows-x86_64 has no signature/],
  ['old-version-shown', [], /downloads page does not show Version 1\.11\.0/],
  [null, ['--min-cert-days', '400'], /web TLS certificate: valid, \d+ days left \(400 needed\)/],
];

for (const [fault, extra, line] of CASES) {
  test(`a miss exits 1 and says so: ${fault ?? extra.join(' ')}`, async () => {
    const { code, out, misses } = await missesWith(fault, ...extra);
    assert.equal(code, 1, out);
    assert.ok(misses.some((miss) => line.test(miss)), out);
  });
}

test('a plain-HTTP address, a missing --web or an unknown option is refused (exit 2)', async () => {
  for (const args of [['--web', 'http://localhost:1'], ['--relay', 'https://localhost:1'], ['--web', 'https://a', '--x', '1']]) {
    const code = await new Promise((resolve) => spawn(process.execPath, [SCRIPT, ...args]).on('close', resolve));
    assert.equal(code, 2, args.join(' '));
  }
});
