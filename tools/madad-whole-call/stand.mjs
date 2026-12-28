// The server, the relay and the companies of a call stand on this machine until they are stopped, for an app that is started
// by hand (EchoLedger Test) or for calls one after the other. One command starts them and comes back, one stops them and
// looks that nothing is left.
//
// Between the two commands one program runs, the keeper. It holds the real keys, when there are any: they come in on the
// standard input of `start`, go to the keeper on its own standard input, and stand in no file, no argument and no setting.

import { execFile, spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { closeSync, existsSync, mkdirSync, openSync, readFileSync, renameSync, writeFileSync } from 'node:fs';
import { connect } from 'node:net';
import { join, resolve } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { readCall, TEST_CALL } from './call.mjs';
import { everywhere, table, timesOf } from './checks.mjs';
import { groqSays, NOT_PLAYED } from './groq-day.mjs';
import { Machine, timesIn } from './machine.mjs';
import { seenOf, seenTable } from './seen.mjs';
import { OF_A_STAND, translatesOf } from './way-out.mjs';

const CLI = fileURLToPath(new URL('cli.mjs', import.meta.url));
/** The app remembers the address of its server, so it is the same after every start. */
export const PORTS = { server: 8790, relay: 8791 };
/** What tells a program to end: `stop`, Ctrl-C, and a window that is closed. */
const ENDS = ['SIGTERM', 'SIGINT', 'SIGHUP'];
const STANDS_WITHIN_MS = 120_000;
const ENDS_WITHIN_MS = 25_000;
/** Who may get what an app sends. AssemblyAI only when somebody has said who speaks (`whoSpeaks`). */
const FOR_AN_APP = ['soniox', 'groq', 'anthropic', 'openai'];
/** `computer`: nobody signs in, and only `play` speaks. `person`: whoever speaks has said yes to AssemblyAI. */
const SPEAKS = ['computer', 'person'];
/** So often the keeper writes down what has gone out to real companies. */
const COUNTS_EVERY_MS = 5_000;

const run = promisify(execFile);
const stateOf = (folder) => join(folder, 'stand.json');

/** What stands in this folder; undefined when nothing does. */
export function read(folder) {
  try {
    return JSON.parse(readFileSync(stateOf(folder), 'utf8'));
  } catch {
    return undefined;
  }
}

/** Nobody ever reads half a file. */
function write(folder, state) {
  const [path, next] = [stateOf(folder), `${stateOf(folder)}.${process.pid}`];
  writeFileSync(next, JSON.stringify(state, null, 1), { mode: 0o600 });
  renameSync(next, path);
}

/** When the program with this number began; undefined when there is none. A number is given again to another program. */
async function beganAt(pid) {
  try {
    return (await run('ps', ['-o', 'lstart=', '-p', String(pid)], { env: { PATH: process.env.PATH, LC_ALL: 'C' } })).stdout.trim() || undefined;
  } catch {
    return undefined;
  }
}

/** A program as `stand.json` names it. */
const known = async (name, pid) => ({ name, pid, began: await beganAt(pid) });
const runs = async ({ pid, began }) => began !== undefined && (await beganAt(pid)) === began;

function answers(port) {
  return new Promise((done) => {
    const socket = connect(port, '127.0.0.1');
    const say = (is) => { socket.destroy(); done(is); };
    socket.once('connect', () => say(true)).once('error', () => say(false));
  });
}

async function until(ms, ask) {
  for (const end = Date.now() + ms; Date.now() < end; await sleep(100)) if (await ask()) return true;
  return Boolean(await ask());
}

async function all(stream) {
  const parts = [];
  for await (const part of stream) parts.push(part);
  return Buffer.concat(parts).toString('utf8');
}

/** `company=key`, one in a line, for exactly these companies. What is wrong is said without a word of the input. */
export function keysIn(text, companies) {
  const keys = {};
  for (const [i, line] of text.split('\n').entries()) {
    if (!line.trim()) continue;
    const at = line.indexOf('=');
    const name = companies.find((one) => at > 0 && one === line.slice(0, at).trim());
    if (!name || keys[name]) throw new Error(`line ${i + 1} of the keys is none of ${companies.map((one) => `${one}=<key>`).join(', ')}`);
    keys[name] = line.slice(at + 1).trim();
  }
  const without = companies.filter((name) => !keys[name]);
  if (without.length) throw new Error(`no key for ${without.join(' and ')} came in (one line each: ${companies.map((one) => `${one}=<key>`).join(', ')})`);
  return keys;
}

/** Who speaks into the machine, by the two flags of `start`; undefined when neither is there. Then AssemblyAI hears nothing. */
export function whoSpeaks({ companies, voices, may_hear_me }) {
  if (voices !== undefined && voices !== 'computer') throw new Error('for "start" it is --voices computer: only "play" speaks there');
  if (voices && may_hear_me) throw new Error('--voices computer or --assemblyai-may-hear-me: one of the two');
  if (may_hear_me && !companies?.includes('assemblyai')) throw new Error('--assemblyai-may-hear-me, but AssemblyAI is not among the companies of --real');
  return voices ?? (may_hear_me ? 'person' : undefined);
}

/**
 * Starts all of it, and comes back when it can be used. `companies` are those that are really asked: with `practice` they are
 * pretend ones too, and no key is read. `speaks` is what `whoSpeaks` says, and `groq_day` the file with Groq's last word on its day.
 */
export async function start({ folder, companies, most_usd, practice, speaks, groq_day, ports = PORTS, input = process.stdin }) {
  const not_here = companies?.filter((name) => !FOR_AN_APP.includes(name) && !(name === 'assemblyai' && SPEAKS.includes(speaks))) ?? [];
  if (not_here.length) throw new Error(`${not_here.join(' and ')}: not for a machine that an app comes to, where a person may speak; it is --real ${FOR_AN_APP.join()}, or say who speaks: --voices computer, or --assemblyai-may-hear-me`);
  // A pretended translation in a trial with real companies would look like a real one.
  const { MADAD_TRANSLATES: translates = 'soniox' } = process.env;
  if (companies && !practice && translates !== 'soniox') translatesOf(translates, companies, 'MADAD_TRANSLATES');
  const root = resolve(folder);
  mkdirSync(root, { recursive: true, mode: 0o700 });
  const place = join(root, new Date().toISOString().replace(/[:.]/g, '-'));
  // The file is made only when there is none, so of two starts in the same moment one goes on.
  try {
    closeSync(openSync(stateOf(root), 'wx', 0o600));
  } catch (error) {
    if (error.code !== 'EEXIST') throw error;
    const other = read(root);
    throw new Error(other?.keeper && await runs(other.keeper) ? `it stands already, since ${other.since}: ${addresses(other)}` : 'a start before this one is still on its way, or never came to its end: stop it first');
  }
  const mine = { state: 'starts', since: new Date().toISOString(), place, ports, companies: companies && (practice ? [] : companies) };
  write(root, { ...mine, keeper: await known('the start', process.pid) });
  // Ctrl-C, or a window that is closed, ends the keeper too: it is a program of its own and would go on, with the keys.
  const quit = new AbortController();
  const break_off = () => quit.abort();
  const broken_off = new Promise((done) => { quit.signal.onabort = done; });
  for (const signal of ENDS) process.on(signal, break_off);
  const go_on = () => { if (quit.signal.aborted) throw new Error('it was stopped before it stood'); };
  let keeper;
  try {
    for (const [name, port] of Object.entries(ports)) if (await answers(port)) throw new Error(`somebody else has port ${port}, where the ${name} would stand`);
    const keys = companies && (practice ? Object.fromEntries(companies.map((name) => [name, `test-key-of-a-practice-${name}`])) : keysIn(input.isTTY ? '' : await Promise.race([all(input), broken_off.then(go_on)]), companies));
    go_on();
    mkdirSync(place, { mode: 0o700 });
    const out = openSync(join(place, 'keeper.txt'), 'a', 0o600);
    keeper = spawn(process.execPath, [CLI, 'keep', '--folder', root], { stdio: ['pipe', out, out], detached: true, env: withoutKeys(process.env) });
    closeSync(out);
    let over = false;
    keeper.once('exit', () => { over = true; }).once('error', () => { over = true; });
    keeper.stdin.on('error', () => {});
    write(root, { ...mine, keeper: await known('the keeper', keeper.pid) });
    go_on();
    // Where only a computer speaks there is no password, so no app can come in and bring a person's voice.
    const password = speaks === 'computer' ? undefined : randomBytes(9).toString('base64url');
    keeper.stdin.end(JSON.stringify({ ...mine, keys, most_usd, practice, speaks, groq_day: resolve(groq_day ?? join(root, 'groq-today.json')), password }));
    await until(STANDS_WITHIN_MS, () => quit.signal.aborted || over || read(root)?.state === 'stands');
    go_on();
    const now = read(root);
    if (now?.state !== 'stands') throw new Error(`it did not come to stand:\n${readFileSync(join(place, 'keeper.txt'), 'utf8').trim().split('\n').slice(-12).join('\n')}`);
    keeper.unref();
    return now;
  } catch (error) {
    const { left } = await stop({ folder: root });
    if (!quit.signal.aborted) throw error;
    input.destroy(); // nobody waits for the keys any more
    throw Object.assign(new Error(`it was stopped before it stood, and ${left.length ? `this is LEFT: ${left.join(', ')}` : 'nothing is left of it'}`), { exit_code: 130 });
  } finally {
    for (const signal of ENDS) process.off(signal, break_off);
  }
}

/**
 * What the person is told before the money of a trial ends anything, each once: `[part, words]` for each part that is reached and not
 * in `told` yet.
 */
export function warnings({ usd, most_usd }, told = []) {
  const [first, last] = OF_A_STAND.warn;
  const dollars = (value) => `US$${value.toFixed(2)}`;
  const words = {
    [first]: `${dollars(usd)} of ${dollars(most_usd)} are used. At ${dollars(most_usd * OF_A_STAND.look_part)} the look for problems ends. Captions, the second ear and the translation go on.`,
    [last]: `${dollars(usd)} of ${dollars(most_usd)} are used. At ${dollars(most_usd * OF_A_STAND.models_part)} the translation ends, and at ${dollars(most_usd)} the captions too. The recording goes on.`,
  };
  return OF_A_STAND.warn.filter((part) => usd >= most_usd * part && !told.includes(part)).map((part) => [part, words[part]]);
}

/** On the screen of this Mac, without a sound. Where that is not possible it stands in stand.json alone. */
function showOnTheMac(words) {
  if (process.platform !== 'darwin') return;
  execFile('osascript', ['-e', `display notification ${JSON.stringify(words)} with title "EchoLedger, your trial"`], () => {});
}

/** The settings of this program without those that `el-secret --env` made. */
const withoutKeys = (env) => Object.fromEntries(Object.entries(env).filter(([name]) => !/_TEST_KEY$/.test(name)));

/** What `start` started: it holds the machine until somebody stops it. */
export async function keep({ folder }) {
  const { keys, most_usd, practice, password, speaks, groq_day, ...mine } = JSON.parse(await all(process.stdin));
  const machine = new Machine(mine.place, readCall(TEST_CALL), keys && { keys, most_usd, practice, groq_day }, { ports: mine.ports, password, speaks });
  const me = await known('the keeper', process.pid);
  const programs = () => Promise.all(machine.programs().map(({ name, pid }) => known(name, pid)));
  const cost = () => machine.way && { usd: Number(machine.way.usd().toFixed(4)), most_usd, requests: machine.way.asked.length, groq: machine.way.groq() };
  let [state, counting, ending] = [{ ...mine, keeper: me }, undefined, undefined];
  const say = (more) => { state = { ...state, ...more }; write(folder, state); };
  const count = () => {
    const now = cost();
    const before = state.warned ?? [];
    const news = warnings(now, before.map(({ part }) => part));
    say({ cost: now, ...(news.length && { warned: [...before, ...news.map(([part, words]) => ({ part, words, at: new Date().toISOString() }))] }) });
    if (!practice) for (const [, words] of news) showOnTheMac(words);
  };
  const end = (code) => {
    ending ??= (async () => {
      clearInterval(counting);
      await machine.stop();
      const { times, files } = timesIn(mine.place, machine.way?.secrets() ?? []);
      if (machine.way) writeFileSync(join(mine.place, 'asked.json'), JSON.stringify(machine.way.asked));
      say({ state: 'ended', cost: cost(), ...(machine.way && { keys_in_files: times }), files });
      process.exit(code);
    })();
    return ending;
  };
  for (const signal of ENDS) process.on(signal, () => end(0));
  machine.started = async () => { if (!ending) say({ programs: await programs() }); };
  // One of them that ends by itself takes nobody with it: the app goes on with what is left, and `stop` says so.
  machine.ended = (name) => { if (!ending) say({ gone: [...(state.gone ?? []), name] }); };
  try {
    await machine.start();
  } catch (error) {
    console.error(error.message);
    return end(1);
  }
  if (ending) return ending;
  say({ state: 'stands', programs: await programs(), ...(password && { sign_in: { email: machine.paired.email, password } }), cost: cost(), ...machine.standing(), relay_secret: machine.secrets.relay });
  if (machine.way) counting = setInterval(count, COUNTS_EVERY_MS);
  return new Promise(() => {});
}

const send = (pid, signal) => {
  // A group of its own each: PHP's server has helpers. The start itself has none.
  for (const whom of [-pid, pid]) {
    try {
      process.kill(whom, signal);
      return;
    } catch {
      // It is no group, or it is over.
    }
  }
};

/** Ends what stands in this folder, and says what is left of it: `{ was, left, rows }`. Asked again it finds nothing. */
export async function stop({ folder }) {
  const root = resolve(folder);
  const was = read(root);
  if (!was) {
    // An empty file is a start that ended before it could write a word.
    if (existsSync(stateOf(root))) renameSync(stateOf(root), join(root, `stand-${Date.now()}.json`));
    return { left: [], rows: [['ok', 'nothing stood here']] };
  }
  const mine = was.keeper?.pid === process.pid;
  if (!mine && was.keeper && await runs(was.keeper)) {
    send(was.keeper.pid, 'SIGTERM');
    await until(ENDS_WITHIN_MS, async () => !(await runs(was.keeper)));
  }
  const now = read(root) ?? was;
  // The keeper ends all of them itself. This is for one that was killed, or that did not come to its end.
  const all_of_it = [...(mine ? [] : [was.keeper]), ...(was.programs ?? []), ...(now.programs ?? [])].filter(Boolean);
  for (const signal of ['SIGTERM', 'SIGKILL']) {
    const still = [];
    for (const one of all_of_it) if (await runs(one)) still.push(one);
    for (const { pid } of still) send(pid, signal);
    if (still.length) await until(5_000, async () => !(await Promise.all(still.map(runs))).some(Boolean));
  }
  const rows = [];
  const left = [];
  const add = (is_left, what, says) => { rows.push([is_left ? 'left' : 'ok', what, says]); if (is_left) left.push(what); };
  for (const { name, pid } of new Map(all_of_it.map((one) => [one.pid, one])).values()) add(await runs(all_of_it.find((one) => one.pid === pid)), name, `program ${pid}`);
  if (now.programs) for (const [name, port] of Object.entries(was.ports)) add(await answers(port), `port ${port}`, `of the ${name}`);
  if (now.gone?.length) rows.push(['note', now.gone.join(' and '), 'ended by itself before this']);
  if (now.keys_in_files !== undefined) add(now.keys_in_files > 0, 'a real key in a file of the run', `${now.keys_in_files} times in ${now.files} files`);
  else if (was.cost) rows.push(['note', 'real keys in the files of the run', 'not counted: the keeper did not come to its end']);
  if (now.cost) rows.push(['note', 'gone out to companies', `at most $${now.cost.usd}, ${now.cost.requests} requests`]);
  if (now.cost?.groq) rows.push(['note', 'asked at Groq', groqSays(now.cost.groq)]);
  if (!left.length) renameSync(stateOf(root), existsSync(was.place) ? join(was.place, 'stand.json') : join(root, `stand-${Date.now()}.json`));
  return { was, left, rows };
}

/** What the models were asked since the start, by the server's own count: how fast they were, and why some gave no answer. */
export function modelsIn({ madad_numbers }) {
  const of = Object.groupBy(madad_numbers.filter(({ engine }) => engine.startsWith('claude-')), ({ engine, job }) => `${engine} ${job}`);
  return Object.values(of).map((rows) => {
    const sum = (field) => rows.reduce((all, row) => all + Number(row[field] ?? 0), 0);
    const why = Object.keys(rows[0]).filter((field) => field.startsWith('no_') && sum(field)).map((field) => `${sum(field)} ${field.slice(3)}`);
    return [rows[0].engine, rows[0].job, `${sum('tries')} asked`, `${sum('within_1200')} within 1.2 s, ${sum('within_2500')} within 2.5 s`, why.length ? `no answer: ${why.join(', ')}` : '', `$${(sum('cost_micro_usd') / 1_000_000).toFixed(4)}`];
  });
}

/** What the way out says of Groq; undefined when Groq is not asked. With `play` it hears that a play begins. */
async function groqOf({ ports, cost }, play) {
  if (!cost?.groq) return undefined;
  const at = `http://127.0.0.1:${ports.companies}/way-out`;
  const answer = await (play ? fetch(`${at}/plays`, { method: 'POST', body: JSON.stringify(play) }) : fetch(`${at}/groq`));
  const said = await answer.json();
  if (!answer.ok) throw Object.assign(new Error(`not played: ${said.error.replace('the way out: ', '')}`), { exit_code: NOT_PLAYED });
  return said;
}

/**
 * Plays one call into what stands here, through the app's core and without a window, and says what of it must be seen.
 * Nothing starts anew, so the second one finds the server and the relay as the first one left them. `groq_left` is what
 * somebody has just seen at Groq, when its last word here is older.
 */
export async function play({ folder, call, groq_left }) {
  const now = read(resolve(folder));
  if (now?.state !== 'stands') throw new Error(`nothing stands in ${folder}: start it first`);
  const before = await groqOf(now, { lines: call.lines.length, left: groq_left });
  const place = join(now.place, 'calls', `${call.name}-${new Date().toISOString().replace(/[:.]/g, '-')}`);
  mkdirSync(place, { recursive: true, mode: 0o700 });
  const machine = new Machine(place, call);
  machine.joins(now);
  const { report, messages: bytes } = await machine.play();
  const server = await machine.look();
  const rows = seenOf({ call, bytes });
  const models = modelsIn(server);
  const after = await groqOf(now);
  const groq = after && { ...after, asked: after.asked - before.asked, held_back: after.held_back - before.held_back };
  const heard = [...new Set(timesOf(call, bytes).rows.flatMap(({ line }) => [line?.shown?.text, line?.translation?.text]).filter((text) => text?.includes(' ')))];
  const { checks } = everywhere({ call, bytes, report, server, folder: now.place, own: [place], secrets: { relay: now.relay_secret, token: now.paired.token }, heard });
  writeFileSync(join(place, 'seen.json'), JSON.stringify({ call: call.name, companies: now.companies ?? [], rows, models, groq, checks: checks.map(({ name, state }) => ({ name, state })) }, null, 1));
  const text = `${seenTable(rows)}\n\n${models.length ? `The models since the start:\n${table(models)}\n\n` : ''}${groq ? `Asked at Groq in this play: ${groqSays(groq)}\n\n` : ''}${table([['', 'what', 'says'], ...checks.map((check) => [check.state, check.name, check.says])])}`;
  return { place, rows, checks, text, ok: rows.every(({ came }) => came !== false) && checks.every(({ state }) => state !== 'wrong') };
}

/** Where the app finds it. The name and not the number: that is what the app's own page shows as an example. */
export const addresses = ({ ports }) => `server http://localhost:${ports.server}, relay ws://127.0.0.1:${ports.relay}`;
