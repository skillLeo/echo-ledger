// The parts of a whole call as programs on this machine: the server on SQLite, the relay, and the pretend companies. Each
// writes what it says into a file of the run's folder, and none of them knows an address that is not 127.0.0.1.

import { execFile, spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { mkdirSync, openSync, readFileSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { join } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { PretendEngines } from '../madad-pretend-engines/server.mjs';
import { answersOf, tapeOf } from './call.mjs';

const HERE = fileURLToPath(new URL('.', import.meta.url));
export const ROOT = join(HERE, '../..');
const RELAY = join(HERE, 'relay');
const APP = join(ROOT, 'desktop/src-tauri');
const APP_TEST = 'madad_whole_call';
const CARGO = process.env.CARGO ?? 'cargo';
/** A program that follows this setting reaches nobody but this machine: there is no proxy. */
const NOBODY_ELSE = { HTTPS_PROXY: 'http://127.0.0.1:9', HTTP_PROXY: 'http://127.0.0.1:9', NO_PROXY: '127.0.0.1,localhost' };

const run = promisify(execFile);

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
    ["the app's core", APP, ['test', '--locked', '--no-run', '--test', APP_TEST]],
  ];
  const broken = [];
  for (const [name, cwd, args] of programs) {
    const code = await new Promise((ended, failed) => spawn(CARGO, args, { cwd, stdio: 'inherit' }).once('error', failed).once('exit', ended));
    if (code !== 0) broken.push(name);
  }
  if (broken.length) throw new Error(`${broken.join(' and ')} did not build`);
}

export class Machine {
  #programs = new Map();
  #serverEnv;

  constructor(folder, call) {
    this.folder = folder;
    this.call = call;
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
    this.companies = await PretendEngines.start({ port: 0, answers: answersOf(call), idleMs: 60_000 });
    this.ports = { server: await freePort(), relay: await freePort(), companies: this.companies.port };
    this.secrets = { relay: `pretend-${randomBytes(24).toString('hex')}` };
    await this.#startServer();
    await this.#startRelay();
    for (const side of ['me', 'them']) writeFileSync(join(folder, `${side}.pcm`), tapeOf(call, side));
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
      QUEUE_CONNECTION: 'database', MAIL_MAILER: 'log', MADAD_OPEN: 'true', PHP_CLI_SERVER_WORKERS: '4',
    };
    const names = call.names.map(({ forms }) => forms[0]);
    this.paired = await this.#php('make.php', { relay_secret: this.secrets.relay, project: call.project, names });
    this.secrets.token = this.paired.token;
    this.#start('server', 'php', ['-S', `127.0.0.1:${ports.server}`, '-t', join(ROOT, 'web/public'), join(HERE, 'server/serve.php')], { env: this.#serverEnv, cwd: folder });
    await until('the server', 60_000, async () => (await fetch(`http://127.0.0.1:${ports.server}/up`).catch(() => undefined))?.ok);
  }

  /** Runs one of server/*.php by itself, with `asked` on its input, and reads its answer. */
  async #php(file, asked) {
    const running = run('php', [join(HERE, 'server', file)], { env: { PATH: process.env.PATH, ...this.#serverEnv }, maxBuffer: 64 * 1024 * 1024 });
    running.child.stdin.end(JSON.stringify(asked ?? null));
    return JSON.parse((await running).stdout);
  }

  /** What the server has written down. */
  look() {
    return this.#php('look.php');
  }

  async #startRelay() {
    const { folder, ports } = this;
    const config = join(folder, 'relay.toml');
    const [before, calls] = readFileSync(join(ROOT, 'services/assist-relay/config/relay.toml'), 'utf8').split(/(?=^\[calls\]$)/m);
    writeFileSync(config, before + calls.replace(/^enabled = false$/m, 'enabled = true'));
    // Everything it could write to is one folder, so what it leaves on a disk is all in there.
    const disk = join(folder, 'relay');
    this.#start('relay', join(RELAY, 'target/debug/madad-whole-call-relay'), [], {
      cwd: disk,
      env: {
        HOME: disk, TMPDIR: disk, RELAY_BIND: `127.0.0.1:${ports.relay}`, RELAY_CONFIG: config, RELAY_SECRET: this.secrets.relay, RELAY_PROVIDERS: 'mock',
        RELAY_SERVER_URL: `http://127.0.0.1:${ports.server}`, RELAY_LOG: 'debug', PRETEND_COMPANIES: String(ports.companies), ...NOBODY_ELSE,
      },
    });
    await until('the relay', 30_000, async () => (await json(`http://127.0.0.1:${ports.relay}/healthz`))?.features?.includes('call'));
    await until('the engines of the relay', 30_000, () => /"ears_changed".*"engines":[1-9]/.test(readFileSync(this.log('relay'), 'utf8')));
  }

  /** Plays the call through the app's core (desktop/src-tauri/tests/madad_whole_call.rs) and gives its report. */
  async play() {
    const { folder, ports, call, paired } = this;
    const files = { messages: join(folder, 'messages.jsonl'), report: join(folder, 'report.json') };
    const plan = join(folder, 'plan.json');
    writeFileSync(plan, JSON.stringify({
      server: `http://127.0.0.1:${ports.server}`, relay: `127.0.0.1:${ports.relay}`, companies: `127.0.0.1:${ports.companies}`, token: paired.token, project: paired.project,
      name: call.name, title: call.title, sides: call.sides, names: call.names, tapes: { me: join(folder, 'me.pcm'), them: join(folder, 'them.pcm') },
      recording: join(folder, 'recording'), ...files,
    }));
    const out = openSync(this.log('app'), 'a');
    const code = await new Promise((ended, failed) => {
      spawn(CARGO, ['test', '--locked', '--test', APP_TEST, '--', '--nocapture'], { cwd: APP, stdio: ['ignore', out, out], env: { ...process.env, ...NOBODY_ELSE, CARGO_NET_OFFLINE: 'true', MADAD_WHOLE_CALL: plan } })
        .once('error', failed).once('exit', ended);
    });
    if (code !== 0) throw new Error(`the app's core stopped, its last words:\n${readFileSync(this.log('app'), 'utf8').slice(-3000)}`);
    return { report: JSON.parse(readFileSync(files.report, 'utf8')), messages: readFileSync(files.messages) };
  }

  stopRelay() {
    return this.#stop('relay');
  }

  async stop() {
    await Promise.all([...this.#programs.keys()].map((name) => this.#stop(name)));
    await this.companies?.close();
  }
}
