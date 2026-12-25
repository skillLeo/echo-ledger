// The parts of a whole call as programs on this machine: the server on SQLite, the relay, and the pretend companies. Each
// writes what it says into a file of the run's folder, and none of them knows an address that is not 127.0.0.1. In a run
// with real companies way-out.mjs stands in front of the pretend ones, and is the only one that leaves this machine.

import { execFile, spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { existsSync, mkdirSync, openSync, readFileSync, writeFileSync } from 'node:fs';
import { request as askPlain } from 'node:http';
import { connect, createServer } from 'node:net';
import { join } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { PretendEngines } from '../madad-pretend-engines/server.mjs';
import { answersOf, tapeOf } from './call.mjs';
import { WayOut } from './way-out.mjs';

const HERE = fileURLToPath(new URL('.', import.meta.url));
export const ROOT = join(HERE, '../..');
const RELAY = join(HERE, 'relay');
const RELAY_BUILT = join(process.env.CARGO_TARGET_DIR ?? join(RELAY, 'target'), 'debug/madad-whole-call-relay');
const APP = join(ROOT, 'desktop/src-tauri');
const APP_TEST = 'madad_whole_call';
const CARGO = process.env.CARGO ?? 'cargo';
/** The only engine that hears a line again in a run with AssemblyAI, and how long a line waits for it, as for the others. */
const REAL_EAR2 = 'assemblyai-sync';
const REAL_ROW = `[ears.engines."${REAL_EAR2}"]\npatience_ms = 900\n`;

/** A program that follows this setting reaches nobody but this machine: there is no proxy. */
const NOBODY_ELSE = { HTTPS_PROXY: 'http://127.0.0.1:9', HTTP_PROXY: 'http://127.0.0.1:9', NO_PROXY: '127.0.0.1,localhost' };

const run = promisify(execFile);

/** The rules of the lines read their tables with the first line of a call. Built without this it takes them 0.4 s, and that
 * line is over before its second ear is back. The app that people get is built like this in all its parts. */
const QUICK = ['madad-core', 'madad-record', 'serde_json', 'indexmap', 'hashbrown', 'memchr', 'unicode-normalization'].flatMap((name) => ['--config', `profile.dev.package.${name}.opt-level=3`]);

async function freePort() {
  const server = createServer();
  await new Promise((ready, failed) => server.once('error', failed).listen(0, '127.0.0.1', ready));
  const { port } = server.address();
  await new Promise((closed) => server.close(closed));
  return port;
}

async function until(what, ms, ask) {
  for (const end = Date.now() + ms; Date.now() < end; await sleep(200)) {
    const answer = await ask();
    if (answer) return answer;
  }
  throw new Error(`${what} did not come within ${ms / 1000} s`);
}

const json = async (url) => {
  try {
    const answer = await fetch(url);
    return answer.ok ? await answer.json() : undefined;
  } catch {
    return undefined;
  }
};

/** Builds the two Rust programs, so that their building is not part of a call. Both are tried: each says its own faults. */
export async function build() {
  const programs = [
    ['the relay', RELAY, ['build', '--locked']],
    ["the app's core", APP, ['test', '--locked', ...QUICK, '--no-run', '--test', APP_TEST]],
  ];
  const broken = [];
  for (const [name, cwd, args] of programs) {
    const code = await new Promise((ended, failed) => spawn(CARGO, args, { cwd, stdio: 'inherit' }).once('error', failed).once('exit', ended));
    if (code !== 0) broken.push(name);
  }
  if (broken.length) throw new Error(`${broken.join(' and ')} did not build`);
}

/**
 * A cable between two programs: everything goes through it as it is, until it is pulled. Only the port that the caller
 * names becomes the one it reaches: the pretend companies answer nobody who asks for another address than theirs.
 */
class Cable {
  #server = createServer((from) => this.#join(from));
  #sockets = new Set();
  #pulled = false;

  static async to(port) {
    const cable = new Cable();
    cable.target = port;
    await new Promise((ready, failed) => cable.#server.once('error', failed).listen(0, '127.0.0.1', ready));
    cable.port = cable.#server.address().port;
    return cable;
  }

  #join(from) {
    if (this.#pulled) return from.destroy();
    const on = connect(this.target, '127.0.0.1');
    for (const [socket, other] of [[from, on], [on, from]]) {
      this.#sockets.add(socket);
      socket.setNoDelay(true).on('error', () => {}).on('close', () => { this.#sockets.delete(socket); other.destroy(); });
    }
    on.pipe(from);
    from.once('data', (first) => {
      on.write(Buffer.from(first.toString('latin1').replace(`127.0.0.1:${this.port}`, `127.0.0.1:${this.target}`), 'latin1'));
      from.pipe(on);
    });
  }

  /** Every connection breaks, and no new one comes through until `mend`. */
  pull() {
    this.#pulled = true;
    for (const socket of this.#sockets) socket.destroy();
  }

  mend() {
    this.#pulled = false;
  }

  close() {
    this.pull();
    return new Promise((closed) => this.#server.close(closed));
  }
}

/** The relay's settings with REAL_EAR2 as the only engine for every language. */
function onlyBy(settings) {
  const [before, row, after] = settings.split(/^(\[ears\.row\]\n(?:.+\n)+)/m);
  if (!row || !after) throw new Error('the relay has no row of second ears');
  return before + row.replace(/^("?[a-z+]+"?) = \[.*\]$/gm, `$1 = ["${REAL_EAR2}"]`) + REAL_ROW + after;
}

export class Machine {
  #programs = new Map();
  #cables = [];
  #serverEnv;

  /**
   * `real` lets a run out to real companies: `{ keys, most_usd, practice }`, as WayOut takes them. A practice goes the same
   * way, and pretend companies stand at its end.
   */
  constructor(folder, call, real) {
    this.folder = folder;
    this.call = call;
    this.real = real;
    for (const name of ['logs', 'relay', 'home', 'server/app', 'server/logs', 'server/framework/cache/data', 'server/framework/views', 'server/framework/sessions']) {
      mkdirSync(join(folder, name), { recursive: true });
    }
  }

  log(name) {
    return join(this.folder, 'logs', `${name}.txt`);
  }

  #start(name, command, args, { env, cwd }) {
    const out = openSync(this.log(name), 'a');
    // A group of its own: PHP's server has helpers, and they end with it.
    const program = spawn(command, args, { cwd, env: { PATH: process.env.PATH, ...env }, stdio: ['ignore', out, out], detached: true });
    this.#programs.set(name, { program, ended: new Promise((ended) => program.once('exit', ended).once('error', ended)) });
  }

  async #stop(name) {
    const { program, ended } = this.#programs.get(name) ?? {};
    if (!program) return;
    this.#programs.delete(name);
    try {
      process.kill(-program.pid, 'SIGTERM');
    } catch {
      return; // it is over already
    }
    await Promise.race([ended, sleep(10_000)]);
  }

  async start() {
    const { call, folder } = this;
    // Voices have no answer that is known before: what a pretend company is asked about them, it does not know.
    const answers = call.tapes ? [] : answersOf(call);
    this.companies = await PretendEngines.start({ port: 0, answers: this.real ? [] : answers });
    if (this.real) this.way = await this.#wayOut(answers);
    this.ports = { server: await freePort(), relay: await freePort(), companies: (this.way ?? this.companies).port };
    this.secrets = { relay: `pretend-${randomBytes(24).toString('hex')}` };
    await this.#startServer();
    await this.#startRelay();
    this.toRelay = await Cable.to(this.ports.relay);
    this.toSoniox = await Cable.to(this.ports.companies);
    this.#cables = [this.toRelay, this.toSoniox];
    for (const side of ['me', 'them']) writeFileSync(join(folder, `${side}.pcm`), call.tapes?.[side] ?? tapeOf(call, side));
  }

  async #wayOut(answers) {
    const { keys, most_usd, practice } = this.real;
    if (practice) this.far = await PretendEngines.start({ port: 0, answers });
    const host = `127.0.0.1:${this.far?.port}`;
    const ask = practice && ((options, came) => askPlain({ ...options, agent: false, host: '127.0.0.1', port: this.far.port, headers: { ...options.headers, host } }, came));
    return WayOut.start({ keys, most_usd, pretend: this.companies.port, ...(ask && { ask }) });
  }

  async #startServer() {
    const { folder, ports, call } = this;
    const storage = join(folder, 'server');
    const database = join(folder, 'server.sqlite');
    writeFileSync(database, '');
    this.#serverEnv = {
      MADAD_RUN: folder, RELAY_PORT: ports.relay, PRETEND_COMPANIES: ports.companies,
      APP_ENV: 'production', APP_DEBUG: 'false', APP_URL: `http://127.0.0.1:${ports.server}`, APP_KEY: `base64:${randomBytes(32).toString('base64')}`,
      ...Object.fromEntries(['CONFIG', 'ROUTES', 'EVENTS', 'SERVICES', 'PACKAGES'].map((name) => [`APP_${name}_CACHE`, join(storage, `${name.toLowerCase()}.php`)])),
      LOG_CHANNEL: 'single', LOG_LEVEL: 'debug', DB_CONNECTION: 'sqlite', DB_DATABASE: database, CACHE_STORE: 'file', SESSION_DRIVER: 'array',
      QUEUE_CONNECTION: 'database', MAIL_MAILER: 'log', MADAD_OPEN: 'true', ...(this.real && { MADAD_REAL: '1' }),
    };
    const names = call.names.map(({ forms }) => forms[0]);
    this.paired = await this.#php('make.php', { relay_secret: this.secrets.relay, project: call.project, names, ears: this.real ? [REAL_EAR2] : call.ears, file: call.file ?? null });
    this.secrets.token = this.paired.token;
    // One request after another: two at once that read and then write are refused by SQLite, however long they may wait.
    // The real database lets them wait, which web/tests on MariaDB prove.
    this.#start('server', 'php', ['-S', `127.0.0.1:${ports.server}`, '-t', join(ROOT, 'web/public'), join(HERE, 'server/serve.php')], { env: this.#serverEnv, cwd: folder });
    await until('the server', 60_000, async () => (await fetch(`http://127.0.0.1:${ports.server}/up`).catch(() => undefined))?.ok);
  }

  /** Runs one of server/*.php by itself, with `asked` on its input, and reads its answer. */
  async #php(file, asked) {
    const running = run('php', [join(HERE, 'server', file)], { env: { PATH: process.env.PATH, ...this.#serverEnv }, maxBuffer: 64 * 1024 * 1024 });
    running.child.stdin.end(JSON.stringify(asked ?? null));
    return JSON.parse((await running).stdout);
  }

  /** The server's admin switches the captioned calls off. */
  switchOff() {
    return this.#php('off.php');
  }

  /** What the server has written down. */
  look() {
    return this.#php('look.php');
  }

  async #startRelay() {
    const { folder, ports } = this;
    const config = join(folder, 'relay.toml');
    const [before, calls] = readFileSync(join(ROOT, 'services/assist-relay/config/relay.toml'), 'utf8').split(/(?=^\[calls\]$)/m);
    const settings = before + calls.replace(/^enabled = false$/m, 'enabled = true');
    writeFileSync(config, this.real ? onlyBy(settings) : settings);
    // Everything it could write to is one folder, so what it leaves on a disk is all in there.
    const disk = join(folder, 'relay');
    this.#start('relay', RELAY_BUILT, [], {
      cwd: disk,
      env: {
        HOME: disk, TMPDIR: disk, RELAY_BIND: `127.0.0.1:${ports.relay}`, RELAY_CONFIG: config, RELAY_SECRET: this.secrets.relay, RELAY_PROVIDERS: 'mock',
        RELAY_SERVER_URL: `http://127.0.0.1:${ports.server}`, RELAY_LOG: 'debug', PRETEND_COMPANIES: String(ports.companies), ...NOBODY_ELSE,
      },
    });
    await until('the relay', 30_000, async () => (await json(`http://127.0.0.1:${ports.relay}/healthz`))?.features?.includes('call'));
    await until('the engines of the relay', 30_000, () => /"ears_changed".*"engines":[1-9]/.test(readFileSync(this.log('relay'), 'utf8')));
  }

  /**
   * Plays the call through the app's core (desktop/src-tauri/tests/madad_whole_call.rs) and gives its report. `events` are
   * `[ms of the call, what happens then]`, and `mutes` the times in which our user is muted.
   */
  async play({ events = [], mutes = [] } = {}) {
    const { folder, ports, call, paired } = this;
    const files = { messages: join(folder, 'messages.jsonl'), late: join(folder, 'late.jsonl'), began: join(folder, 'began.txt'), report: join(folder, 'report.json') };
    const plan = join(folder, 'plan.json');
    writeFileSync(plan, JSON.stringify({
      server: `http://127.0.0.1:${ports.server}`, relay: `127.0.0.1:${this.toRelay.port}`, companies: `127.0.0.1:${this.toSoniox.port}`, token: paired.token, project: paired.project, picks: Boolean(call.file),
      name: call.name, title: call.title, sides: call.sides, names: call.names, tapes: { me: join(folder, 'me.pcm'), them: join(folder, 'them.pcm') },
      recording: join(folder, 'recording'), mutes, commands: call.commands, ...files,
    }));
    const out = openSync(this.log('app'), 'a');
    // A group of its own, so that a computer that sleeps stops all of it.
    this.app = spawn(CARGO, ['test', '--locked', ...QUICK, '--test', APP_TEST, '--', '--nocapture'], { cwd: APP, stdio: ['ignore', out, out], detached: true, env: { ...process.env, ...NOBODY_ELSE, CARGO_NET_OFFLINE: 'true', MADAD_WHOLE_CALL: plan } });
    const ended = new Promise((over, failed) => this.app.once('error', failed).once('exit', over));
    const playing = this.#happen(events, files.began, ended);
    const code = await ended;
    await playing;
    this.app = undefined;
    if (code !== 0) throw new Error(`the app's core stopped, its last words:\n${readFileSync(this.log('app'), 'utf8').slice(-3000)}`);
    return { report: JSON.parse(readFileSync(files.report, 'utf8')), messages: readFileSync(files.messages), late: readFileSync(files.late, 'utf8') };
  }

  /** Lets each event happen at its place in the call, counted from the first sample that was said. */
  async #happen(events, file, ended) {
    let over = false;
    ended.then(() => { over = true; }, () => { over = true; });
    if (!events.length) return;
    const began = await until('the first sample', 300_000, () => over || (existsSync(file) && Number(readFileSync(file, 'utf8'))));
    for (const [at_ms, happens] of events) {
      while (!over && Date.now() < began + at_ms) await sleep(Math.min(200, began + at_ms - Date.now()));
      if (over) return;
      await happens(this);
    }
  }

  /** The computer sleeps: the app does nothing at all, and its connections only seem to be there. */
  async sleep(ms) {
    process.kill(-this.app.pid, 'SIGSTOP');
    await sleep(ms);
    process.kill(-this.app.pid, 'SIGCONT');
  }

  stopRelay() {
    return this.#stop('relay');
  }

  /**
   * The client's page of a saved agreement: our user makes its link, somebody else opens it and says yes there. Gives what
   * each of them got.
   */
  async clientPage({ id }) {
    const base = `http://127.0.0.1:${this.ports.server}`;
    const made = await fetch(`${base}/api/madad/agreements/${id}/links`, {
      method: 'POST', headers: { authorization: `Bearer ${this.paired.token}`, accept: 'application/json', 'content-type': 'application/json' }, body: JSON.stringify({ client_ref: 'whole-call-1' }),
    });
    const said = await made.json();
    const url = said.data?.url && new URL(said.data.url).pathname;
    if (!url) return { made: made.status, says: said.error ?? said.message ?? null };
    const page = await fetch(base + url);
    const shown = await page.text();
    const field = (name) => shown.match(new RegExp(`name="${name}"[^>]*value="([^"]*)"`))?.[1] ?? '';
    const cookie = page.headers.getSetCookie().map((one) => one.split(';')[0]).join('; ');
    const answer = await fetch(base + url, { method: 'POST', redirect: 'manual', headers: { cookie }, body: new URLSearchParams({ answer: 'yes', fingerprint: field('fingerprint'), code: field('code') }) });
    const copy = await (await fetch(`${base}${url}/copy`)).text();
    return { made: made.status, page: page.status, shown, copy, answer: answer.status, headers: Object.fromEntries(page.headers) };
  }

  /** Which saved agreement is the one of this call, as the app asks for it when the call is over. */
  async agreementOf(session) {
    const answer = await fetch(`http://127.0.0.1:${this.ports.server}/api/madad/calls/${session}/agreement`, { headers: { authorization: `Bearer ${this.paired.token}`, accept: 'application/json' } });
    return { status: answer.status, ...(await answer.json()).data };
  }

  async stop() {
    try {
      if (this.app) process.kill(-this.app.pid, 'SIGKILL');
    } catch {
      // It is over already.
    }
    await Promise.all([...this.#programs.keys()].map((name) => this.#stop(name)));
    await Promise.all(this.#cables.map((cable) => cable.close()));
    await this.way?.close();
    await Promise.all([this.companies?.close(), this.far?.close()]);
  }
}
