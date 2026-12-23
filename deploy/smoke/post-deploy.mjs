#!/usr/bin/env node
// The check after every deploy and on launch day (docs/runbooks/LAUNCH_DAY.md). Read-only: GET requests without a
// sign-in, cookie or token, at most 30 of them, plus one TLS handshake per host. One line per check; exit 0 when all
// pass, 1 on any miss, 2 on wrong arguments.
//
//   node deploy/smoke/post-deploy.mjs --web https://<server> --relay https://<relay host>
//
// Options: --web-http URL (the plain-HTTP address that must send people to HTTPS; default: the web address with
// http:), --min-cert-days N (14). No host is written in this file: the addresses come in as arguments.

import tls from 'node:tls';

const MAX_REQUESTS = 30;
const TIMEOUT_MS = 15000;
const PAGES = [
  ['home', '/'],
  ['pricing', '/pricing'],
  ['downloads', '/downloads'],
  ['privacy', '/privacy'],
  ['terms', '/terms'],
  ['contact', '/contact'],
  ['sign-in', '/app/login'],
];
const PLATFORMS = ['darwin-aarch64', 'darwin-x86_64', 'windows-x86_64'];
// What a debug page or an uncaught error shows; none of it may reach a visitor.
const LEAKS = [/Whoops/i, /Stack trace/i, /Illuminate\\/, /Symfony\\Component/, /vendor\/laravel/, /ignition/i,
  /SQLSTATE/, /APP_KEY/, /DB_PASSWORD/, /phpdebugbar/i, /#\d+ \/[a-z]/, / on line \d+/];

function parseArgs(argv) {
  const args = { minCertDays: 14 };
  for (let i = 0; i < argv.length; i += 2) {
    const [name, value] = [argv[i], argv[i + 1]];
    if (value === undefined) throw new Error(`${name} needs a value`);
    if (name === '--web') args.web = value;
    else if (name === '--relay') args.relay = value;
    else if (name === '--web-http') args.webHttp = value;
    else if (name === '--min-cert-days') args.minCertDays = Number(value);
    else throw new Error(`unknown option ${name}`);
  }
  if (!args.web) throw new Error('--web https://<server> is required');
  for (const key of ['web', 'relay']) {
    if (args[key] === undefined) continue;
    const url = new URL(args[key]);
    if (url.protocol !== 'https:') throw new Error(`--${key} must be an https:// address`);
    args[key] = url.origin;
  }
  args.webHttp = args.webHttp ? new URL(args.webHttp).origin : args.web.replace(/^https:/, 'http:').replace(/:\d+$/, '');
  if (!Number.isFinite(args.minCertDays) || args.minCertDays < 0) throw new Error('--min-cert-days must be a number');
  return args;
}

let requests = 0;
let misses = 0;

function report(ok, name, detail) {
  if (!ok) misses += 1;
  console.log(`${ok ? 'ok  ' : 'MISS'}  ${name}${detail ? `: ${detail}` : ''}`);
}

async function get(url) {
  requests += 1;
  if (requests > MAX_REQUESTS) throw new Error(`more than ${MAX_REQUESTS} requests`);
  const response = await fetch(url, {
    method: 'GET',
    redirect: 'manual',
    headers: { 'User-Agent': 'EchoLedger post-deploy check', 'Accept-Language': 'en' },
    signal: AbortSignal.timeout(TIMEOUT_MS),
  });
  return { status: response.status, headers: response.headers, body: await response.text() };
}

/** Runs one check; a network error or a thrown reason is a miss with that reason. */
async function check(name, fn) {
  try {
    const [ok, detail] = await fn();
    report(ok, name, detail);
  } catch (error) {
    report(false, name, error.cause?.code ?? error.message);
  }
}

function json(body) {
  try {
    return JSON.parse(body);
  } catch {
    return null;
  }
}

async function health(name, base, failing) {
  await check(`${name} /healthz`, async () => {
    const { status, body } = await get(`${base}/healthz`);
    const data = json(body);
    if (status !== 200 || data?.status !== 'ok') return [false, `${status} ${failing(data) || 'not ok'}`];
    return [true, 'status ok'];
  });
}

function headerChecks(headers) {
  const missing = [];
  const hsts = /max-age=(\d+)/i.exec(headers.get('strict-transport-security') ?? '');
  if (!hsts || Number(hsts[1]) < 15552000) missing.push('HSTS (max-age 180 days or more)');
  const csp = headers.get('content-security-policy') ?? '';
  if (!csp) missing.push('Content-Security-Policy');
  if ((headers.get('x-content-type-options') ?? '').toLowerCase() !== 'nosniff') missing.push('nosniff');
  const frame = (headers.get('x-frame-options') ?? '').toUpperCase();
  if (!['DENY', 'SAMEORIGIN'].includes(frame) && !/frame-ancestors/i.test(csp)) missing.push('framing');
  const referrer = (headers.get('referrer-policy') ?? '').toLowerCase();
  if (!referrer || /unsafe-url|no-referrer-when-downgrade/.test(referrer)) missing.push('Referrer-Policy');
  return missing;
}

function certificateDaysLeft(base) {
  const { hostname, port } = new URL(base);
  return new Promise((resolve, reject) => {
    const socket = tls.connect({ host: hostname, port: Number(port || 443), servername: hostname }, () => {
      const validTo = socket.getPeerCertificate().valid_to;
      socket.end();
      resolve((new Date(validTo).getTime() - Date.now()) / 86400000);
    });
    socket.setTimeout(TIMEOUT_MS, () => socket.destroy(new Error('TLS timeout')));
    socket.on('error', reject);
  });
}

async function main() {
  let args;
  try {
    args = parseArgs(process.argv.slice(2));
  } catch (error) {
    console.error(`post-deploy: ${error.message}`);
    console.error('usage: node deploy/smoke/post-deploy.mjs --web https://<server> --relay https://<relay host>');
    process.exit(2);
  }
  const { web, relay } = args;

  await health('web', web, (data) => Object.entries(data?.checks ?? {})
    .filter(([, value]) => value !== 'ok').map(([key]) => key).join(', '));
  if (relay) await health('relay', relay, () => '');
  else report(true, 'relay /healthz', 'skipped (no --relay given)');

  let downloadsPage = '';
  for (const [name, path] of PAGES) {
    await check(`page ${name} (${path})`, async () => {
      const { status, headers, body } = await get(`${web}${path}`);
      if (path === '/downloads') downloadsPage = body;
      if (status !== 200) return [false, `answered ${status}${headers.get('location') ? ` → ${headers.get('location')}` : ''}`];
      const missing = headerChecks(headers);
      return missing.length ? [false, `200, headers missing: ${missing.join(', ')}`] : [true, '200, security headers'];
    });
  }

  await check('HTTP goes to HTTPS', async () => {
    const { status, headers } = await get(`${args.webHttp}/`);
    const location = headers.get('location') ?? '';
    const ok = [301, 302, 307, 308].includes(status) && location.startsWith(`${web}/`);
    return [ok, `${status}${location ? ` → ${location}` : ''}`];
  });

  await check('a missing page shows no debug details', async () => {
    const { status, body } = await get(`${web}/post-deploy-check-${Date.now().toString(36)}`);
    const leak = LEAKS.find((pattern) => pattern.test(body));
    if (status !== 404) return [false, `answered ${status}, not 404`];
    return leak ? [false, `404 page shows ${leak}`] : [true, '404, plain page'];
  });

  for (const [name, base] of [['web', web], ['relay', relay]]) {
    if (!base) continue;
    await check(`${name} TLS certificate`, async () => {
      const days = await certificateDaysLeft(base);
      return [days >= args.minCertDays, `valid, ${Math.floor(days)} days left (${args.minCertDays} needed)`];
    });
  }

  await check('desktop updates (/downloads/desktop.json)', async () => {
    const { status, body } = await get(`${web}/downloads/desktop.json`);
    const data = json(body);
    if (status === 404 && data?.code === 'not_found') return [false, '404: no signed desktop update is published yet'];
    if (status !== 200 || !data) return [false, `answered ${status}${data ? '' : ', not JSON'}`];
    const problems = [];
    for (const platform of PLATFORMS) {
      const entry = data.platforms?.[platform];
      if (!entry) problems.push(`${platform} missing`);
      else if (!String(entry.signature ?? '').trim()) problems.push(`${platform} has no signature`);
      else if (!String(entry.url ?? '').startsWith(`${web}/`)) problems.push(`${platform} file is not on ${web}`);
    }
    const version = String(data.version ?? '');
    if (!/^\d+\.\d+\.\d+/.test(version)) problems.push(`version "${version}"`);
    else if (!downloadsPage.includes(`Version ${version}`)) problems.push(`the downloads page does not show Version ${version}`);
    return problems.length ? [false, problems.join('; ')] : [true, `${version}, ${PLATFORMS.length} platforms signed`];
  });

  console.log(`${misses === 0 ? 'ALL CHECKS PASSED' : `${misses} CHECK(S) MISSED`} (${requests} requests)`);
  process.exit(misses === 0 ? 0 : 1);
}

main().catch((error) => {
  console.error(`post-deploy: ${error.message}`);
  process.exit(1);
});
