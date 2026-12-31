// The parts of a whole call as programs on this machine: the server on SQLite, the relay, and the pretend companies. Each
// writes what it says into a file of the run's folder, and none of them knows an address that is not 127.0.0.1. In a run
// with real companies way-out.mjs stands in front of the pretend ones, and is the only one that leaves this machine.

import { execFile, spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { appendFileSync, existsSync, mkdirSync, openSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { request as askPlain } from 'node:http';
import { connect, createServer } from 'node:net';
import { availableParallelism } from 'node:os';
import { join } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { PretendEngines } from '../madad-pretend-engines/server.mjs';
import { answersOf, EVERY_LINE, looksOf, tapeOf } from './call.mjs';
import { keepDay, readDay } from './groq-day.mjs';
import { OF_A_STAND, SECOND_EARS, WayOut, WITH_TRANSLATORS } from './way-out.mjs';

const HERE = fileURLToPath(new URL('.', import.meta.url));
export const ROOT = join(HERE, '../..');
const RELAY = join(HERE, 'relay');
const RELAY_BUILT = join(process.env.CARGO_TARGET_DIR ?? join(RELAY, 'target'), 'debug/madad-whole-call-relay');
const APP = join(ROOT, 'desktop/src-tauri');
const APP_TEST = 'madad_whole_call';
const CARGO = process.env.CARGO ?? 'cargo';
/** The engine of each real company that hears a line again. No other one hears in its run. */
const REAL_EAR2 = { assemblyai: 'assemblyai-sync', groq: 'groq-whisper' };
/** OpenAI's ear, behind them, only in a machine that stands (`#openaiHears`). */
const THIRD_EAR = 'gpt-transcribe';
/** What `word_marks` of the relay may be in a machine that stands; without a word of the start it is as in the relay's own file. */
const WORD_MARKS = ['off', 'as_today', 'every_line'];

/** What Groq's free plan hears in a day; the pretend one of a practice counts down from it. */
const GROQ_A_DAY = 100;

/** A program that follows this setting reaches nobody but this machine: there is no proxy. */
const NOBODY_ELSE = { HTTPS_PROXY: 'http://127.0.0.1:9', HTTP_PROXY: 'http://127.0.0.1:9', NO_PROXY: '127.0.0.1,localhost' };

const run = promisify(execFile);

/** The rules of the lines read their tables with the first line of a call. Built without this it takes them 0.4 s, and that
 * line is over before its second ear is back. And the sound of both sides is packed while they speak: on a busy computer that took longer
 * than the speaking, so the app threw sound away and the second ear heard nothing. The app that people get is built like this in all its parts. */
const QUICK = ['unsafe-libopus', 'madad-sound', 'madad-ear', 'madad-core', 'madad-record', 'serde_json', 'indexmap', 'hashbrown', 'memchr', 'unicode-normalization'].flatMap((name) => ['--config', `profile.dev.package.${name}.opt-level=3`]);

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
  /** Connections that are not through yet. */
  #waiting = new Set();
  #pulled = false;
  #later = 0;

  static async to(port) {
    const cable = new Cable();
    cable.target = port;
    await new Promise((ready, failed) => cable.#server.once('error', failed).listen(0, '127.0.0.1', ready));
    cable.port = cable.#server.address().port;
    return cable;
  }

  #join(from) {
    if (this.#pulled) return from.destroy();
    if (!this.#later) return this.#through(from);
    this.#waiting.add(from);
    from.on('error', () => {}).on('close', () => this.#waiting.delete(from));
    return setTimeout(() => {
      if (this.#waiting.delete(from)) this.#through(from);
    }, this.#later);
  }

  #through(from) {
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
    this.cut();
    for (const socket of this.#waiting) socket.destroy();
  }

  mend() {
    this.#pulled = false;
  }

  /** Every connection that is through breaks; one that waits, and a new one, still comes through. */
  cut() {
    for (const socket of this.#sockets) socket.destroy();
  }

  /** A new connection comes through only after so long. */
  slow(ms) {
    this.#later = ms;
  }

  close() {
    this.pull();
    return new Promise((closed) => this.#server.close(closed));
  }
}

/** How often one of these texts stands in the files of the folder, whatever kind of file it is. Only the number is said. */
export function timesIn(folder, texts) {
  const files = readdirSync(folder, { recursive: true }).map((name) => join(folder, name)).filter((path) => statSync(path).isFile());
  let times = 0;
  for (const path of files) {
    const bytes = readFileSync(path);
    for (const text of texts) for (let at = bytes.indexOf(text); at >= 0; at = bytes.indexOf(text, at + 1)) times += 1;
  }
  return { times, files: files.length };
}

/** The relay's settings with `ears` as the only engines for every language, the first one first, and how long a line waits for each, as for the others. */
function onlyBy(settings, ears) {
  const [before, row, after] = settings.split(/^(\[ears\.row\]\n(?:.+\n)+)/m);
  if (!row || !after) throw new Error('the relay has no row of second ears');
  const own = ears.filter((ear) => !after.includes(`[ears.engines.${ear}]`)).map((ear) => `[ears.engines."${ear}"]\npatience_ms = 900\n`);
  return before + row.replace(/^("?[a-z+]+"?) = \[.*\]$/gm, `$1 = [${ears.map((ear) => `"${ear}"`).join(', ')}]`) + own.join('') + after;
}

/**
 * What the second ear wrote stands nowhere else when it was the same or came too late, and a test without money can be made of it.
 * Only the words of an invented call: in a machine that stands a person may speak, unless somebody has said that a computer does.
 */
export const keepsHeard = (folder, stands) => {
  const invented = !stands || stands.speaks === 'computer';
  return invented ? (one) => appendFileSync(join(folder, 'ear2.jsonl'), `${JSON.stringify(one)}\n`) : undefined;
};

/** So long a line waits for the models that somebody named for a run with real companies, and the money of the owner's own trial. */
const REAL_WITHIN_MS = 2_500;
const TRIAL_MONEY = { MADAD_TRANSLATES_CENTS: '400', MADAD_CALL_CENTS: '600' };
/** A machine that stays: in each call the look for problems has 6 dollars of its own, and everything else has 10 (web/config/madad.php). */
const STANDS_MONEY = { MADAD_TRANSLATES_CENTS: '400', MADAD_CALL_CENTS: '1000', MADAD_LOOK_CENTS: '600' };
/** What whoever starts such a machine may say otherwise, in the settings of the start. */
const FROM_THE_START = ['MADAD_GROQ_ROOM', 'MADAD_EARS_AS_TODAY', 'MADAD_ALL_ON', 'MADAD_PAPERS', 'MADAD_TRANSLATES', 'MADAD_TRANSLATES_MS', 'MADAD_TRANSLATES_QUESTION', 'MADAD_TRANSLATES_CENTS_AR_UR', 'MADAD_LIBRARY', ...Object.keys(STANDS_MONEY)];

export class Machine {
  #programs = new Map();
  #cables = [];
  #serverEnv;
  #over = false;
  /** Asked after each program that was started, and told the name of one that ended by itself. */
  started = async () => {};
  ended = () => {};

  /**
   * `real` lets a run out to real companies: `{ keys, most_usd, practice, groq_day }`, as WayOut takes them, and the file that
   * keeps what Groq said of its day. A practice goes the same way, and pretend companies stand at its end. `stands` is for a
   * machine that stays (stand.mjs): its `ports`, the `password` of its person, when somebody may sign in, and who
   * `speaks` there. The app gets every address from the server, also that of the live words.
   */
  constructor(folder, call, real, stands) {
    this.folder = folder;
    this.call = call;
    this.real = real;
    this.stands = stands;
    for (const name of ['logs', 'relay', 'home', 'server/app', 'server/logs', 'server/framework/cache/data', 'server/framework/views', 'server/framework/sessions']) {
      mkdirSync(join(folder, name), { recursive: true });
    }
  }

  log(name) {
    return join(this.folder, 'logs', `${name}.txt`);
  }

  /** A program that ended while it was waited for says so at once. */
  #runs(name) {
    if (!this.#programs.has(name)) throw new Error(this.#over ? 'it was stopped' : `the ${name} ended by itself, its last words:\n${readFileSync(this.log(name), 'utf8').slice(-1000)}`);
    return true;
  }

  /** What runs now, each with the number of its group. */
  programs() {
    return [...this.#programs].map(([name, { program }]) => ({ name, pid: program.pid }));
  }

  #start(name, command, args, { env, cwd }) {
    // Somebody stopped the machine while it was still starting: nothing more begins.
    if (this.#over) throw new Error('it was stopped');
    const out = openSync(this.log(name), 'a');
    // A group of its own: PHP's server has helpers, and they end with it.
    const program = spawn(command, args, { cwd, env: { PATH: process.env.PATH, ...env }, stdio: ['ignore', out, out], detached: true });
    this.#programs.set(name, { program, ended: new Promise((ended) => program.once('exit', ended).once('error', ended)) });
    program.once('exit', () => { if (this.#programs.delete(name)) this.ended(name); });
    return this.started();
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
    const { call } = this;
    // Let through, OpenAI translates every line, or the models that somebody named. In a practice they write what the call says of it, or
    // else the live engine's own text.
    if (this.real?.translates || this.real?.keys.openai) {
      call.every_line ??= ({ by_openai, translated }) => by_openai ?? translated;
      call.by = this.real.translates ?? EVERY_LINE;
      if (this.real.translates) call.within_ms = REAL_WITHIN_MS;
    }
    // Voices have no answer that is known before: what a pretend company is asked about them, it does not know.
    const answers = call.tapes ? [] : answersOf(call);
    // Beside real companies the checking model pretends too when it is none of them, and knows what each line of the script is about.
    this.companies = await PretendEngines.start({ port: 0, answers: this.real ? looksOf(call, { voices: true }) : answers });
    if (this.real) this.way = await this.#wayOut(answers);
    this.ports = { server: this.stands?.ports.server ?? await freePort(), relay: this.stands?.ports.relay ?? await freePort(), companies: (this.way ?? this.companies).port };
    this.secrets = { relay: `pretend-${randomBytes(24).toString('hex')}` };
    await this.#startServer();
    await this.#startRelay();
    if (this.stands) return; // an app comes by itself, with its own sound
    this.toRelay = await Cable.to(this.ports.relay);
    this.toSoniox = await Cable.to(this.ports.companies);
    this.#cables = [this.toRelay, this.toSoniox];
    this.#tapes();
  }

  #tapes() {
    for (const side of ['me', 'them']) writeFileSync(join(this.folder, `${side}.pcm`), this.call.tapes?.[side] ?? tapeOf(this.call, side));
  }

  /** In place of `start`: this call is played into a machine that stands already, with what its `standing` gave. */
  joins({ ports, paired, server_env }) {
    Object.assign(this, { ports, paired, toRelay: { port: ports.relay }, toSoniox: { port: ports.companies } });
    this.#serverEnv = server_env;
    this.#tapes();
  }

  /** What `joins` needs. No real key is in it. */
  standing() {
    return { ports: this.ports, paired: this.paired, server_env: this.#serverEnv };
  }

  async #wayOut(answers) {
    const { keys, most_usd, practice, groq_day } = this.real;
    if (practice) this.far = await PretendEngines.start({ port: 0, answers });
    const host = `127.0.0.1:${this.far?.port}`;
    // As its page says it: with each answer Groq tells what is left of the 100 clips of its day.
    let left = GROQ_A_DAY;
    const withDay = ({ headers }) => Object.assign(headers, { 'x-ratelimit-limit-requests': String(GROQ_A_DAY), 'x-ratelimit-remaining-requests': String(left = Math.max(0, left - 1)) });
    const ask = practice && ((options, came) => {
      const out = askPlain({ ...options, agent: false, host: '127.0.0.1', port: this.far.port, headers: { ...options.headers, host } }, came);
      return options.host === 'api.groq.com' ? out.prependOnceListener('response', withDay) : out; // before anybody reads the answer
    });
    // The day of the real account is no business of a practice.
    const file = practice ? join(this.folder, 'groq-today.json') : groq_day;
    return WayOut.start({ keys, most_usd, ...(this.real.translates && { models_part: WITH_TRANSLATORS }), ...(this.stands && { look_part: OF_A_STAND.look_part, models_part: OF_A_STAND.models_part }), heard: keepsHeard(this.folder, this.stands), openai_hears: this.#openaiHears(), pretend: this.companies.port, ...(ask && { ask }), ...(file && { day: readDay(file), told: (day) => keepDay(file, day) }) });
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
      // The readers of finished calls and papers ask by the company's own SDK, past start.php: they go the same way out, and nowhere else.
      ANTHROPIC_BASE_URL: `http://127.0.0.1:${ports.companies}`, ...NOBODY_ELSE,
      LOG_CHANNEL: 'single', LOG_LEVEL: 'debug', DB_CONNECTION: 'sqlite', DB_DATABASE: database, CACHE_STORE: 'file', SESSION_DRIVER: 'array',
      QUEUE_CONNECTION: 'database', MAIL_MAILER: 'log', MADAD_OPEN: 'true', ...(call.grant_s && { MADAD_GRANT_S: String(call.grant_s) }), ...(call.all_of_me && { MADAD_ALL_OF_ME: '1' }), ...(call.every_line && { MADAD_TRANSLATES: call.by, ...(call.within_ms && { MADAD_TRANSLATES_MS: String(call.within_ms) }), ...(call.translator_cents && { MADAD_TRANSLATES_CENTS: String(call.translator_cents), MADAD_TRANSLATES_CENTS_AR_UR: String(call.translator_cents) }) }), ...(this.real?.translates && TRIAL_MONEY), ...(this.real && { MADAD_REAL: Object.keys(this.real.keys).join() }),
      // Only a server that calls itself local gives the app a relay on this machine (CallTicket). It logs what the live one does, and
      // keeps sessions as the live one does: else nobody stays signed in on its website. And it can keep a finished recording, with a
      // key of its own: without one no upload of an app ever comes to its end.
      ...(this.stands && { MADAD_STANDS: '1', APP_ENV: 'local', LOG_LEVEL: 'warning', MAIL_MAILER: 'array', SESSION_DRIVER: 'database', ECHOLEDGER_RECORDINGS_KEY: randomBytes(32).toString('base64') }),
      // Where a machine stands, a person may speak: AssemblyAI hears nothing there unless somebody has said who speaks.
      ...(this.stands?.speaks && this.real?.keys.assemblyai && { MADAD_ASSEMBLYAI_MAY_HEAR: '1' }),
      ...(this.#openaiHears() && { MADAD_OPENAI_MAY_HEAR: '1' }),
      // Only for a trial on this machine: how much of Groq's day its calls may take, or no second ear at all (server/start.php).
      // And who translates every line, and what a call may cost there.
      ...(this.stands && { ...STANDS_MONEY, ...Object.fromEntries(FROM_THE_START.filter((name) => process.env[name]).map((name) => [name, process.env[name]])) }),
    };
    const names = call.names.map(({ forms }) => forms[0]);
    this.paired = await this.#php('make.php', { relay_secret: this.secrets.relay, project: call.project, names, ears: this.real ? this.#ears() : call.ears, file: call.file ?? null, trial: !call.customer, model: Boolean(this.real?.keys.anthropic || call.picks), password: this.stands?.password ?? null });
    this.secrets.token = this.paired.token;
    // One request after another: two at once that read and then write are refused by SQLite, however long they may wait.
    // The real database lets them wait, which web/tests on MariaDB prove.
    await this.#start('server', 'php', ['-S', `127.0.0.1:${ports.server}`, '-t', join(ROOT, 'web/public'), join(HERE, 'server/serve.php')], { env: this.#serverEnv, cwd: folder });
    await until('the server', 60_000, async () => this.#runs('server') && (await fetch(`http://127.0.0.1:${ports.server}/up`).catch(() => undefined))?.ok);
    // The owner's own trial reads finished calls and papers too (server/worker.php).
    if (this.stands && process.env.MADAD_ALL_ON) await this.#start('worker', 'php', [join(HERE, 'server/worker.php')], { env: this.#serverEnv, cwd: folder });
  }

  /** The engines that hear a line again in a run with real companies, the first one first. */
  #ears() {
    const ears = SECOND_EARS.filter((company) => this.real.keys[company]).map((company) => REAL_EAR2[company]);
    return this.#openaiHears() ? [...ears, THIRD_EAR] : ears;
  }

  /** OpenAI gets the sound of a machine that stands only when it is known who speaks there, and the start says that it may. */
  #openaiHears() {
    return Boolean(this.stands?.speaks && this.real?.keys.openai && process.env.MADAD_OPENAI_MAY_HEAR === '1');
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

  /** The quiet marks on words where the ears do not agree, as the start of a machine that stands wants them (MADAD_WORD_MARKS). */
  #marks(settings) {
    const marks = this.stands && process.env.MADAD_WORD_MARKS;
    if (!marks) return settings;
    if (!WORD_MARKS.includes(marks)) throw new Error(`MADAD_WORD_MARKS is ${WORD_MARKS.join(' or ')}`);
    const changed = settings.replace(/^word_marks = ".*"$/m, `word_marks = "${marks}"`);
    if (!changed.includes(`\nword_marks = "${marks}"\n`)) throw new Error('the relay has no word_marks');
    return changed;
  }

  async #startRelay() {
    const { folder, ports } = this;
    const config = join(folder, 'relay.toml');
    const [before, calls] = readFileSync(join(ROOT, 'services/assist-relay/config/relay.toml'), 'utf8').split(/(?=^\[calls\]$)/m);
    const settings = this.#marks(before + calls.replace(/^enabled = false$/m, 'enabled = true'));
    writeFileSync(config, this.real ? onlyBy(settings, this.#ears()) : settings);
    // Everything it could write to is one folder, so what it leaves on a disk is all in there.
    const disk = join(folder, 'relay');
    await this.#start('relay', RELAY_BUILT, [], {
      cwd: disk,
      env: {
        HOME: disk, TMPDIR: disk, RELAY_BIND: `127.0.0.1:${ports.relay}`, RELAY_CONFIG: config, RELAY_SECRET: this.secrets.relay, RELAY_PROVIDERS: 'mock',
        RELAY_SERVER_URL: `http://127.0.0.1:${ports.server}`, RELAY_LOG: this.stands ? 'info' : 'debug', PRETEND_COMPANIES: String(ports.companies), ...NOBODY_ELSE,
      },
    });
    await until('the relay', 30_000, async () => this.#runs('relay') && (await json(`http://127.0.0.1:${ports.relay}/healthz`))?.features?.includes('call'));
    if (this.stands && process.env.MADAD_EARS_AS_TODAY === '1') return; // no engine will come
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
      server: `http://127.0.0.1:${ports.server}`, relay: `127.0.0.1:${this.toRelay.port}`, companies: `127.0.0.1:${this.toSoniox.port}`, token: paired.token, project: paired.project, picks: Boolean(call.file || call.picks),
      name: call.name, title: call.title, sides: call.sides, names: call.names, tapes: { me: join(folder, 'me.pcm'), them: join(folder, 'them.pcm') },
      recording: join(folder, 'recording'), mutes, commands: call.commands, grant_s: call.grant_s ?? null, ...files,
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

  /** As many programs as the computer has cores do nothing but count, until the machine stops. */
  async load() {
    for (let i = 0; i < availableParallelism(); i++) await this.#start(`load ${i + 1}`, process.execPath, ['-e', 'for (;;);'], {});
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
    this.#over = true;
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
