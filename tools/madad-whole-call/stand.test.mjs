// The commands that start a machine and stop it again. Each test has a folder and ports of its own. Where the server and the
// relay are not needed, small programs stand in their place.
//   node --test tools/madad-whole-call/stand.test.mjs

import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { chmodSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Readable } from 'node:stream';
import { after, test } from 'node:test';
import { setTimeout as sleep } from 'node:timers/promises';
import { answersOf, looksOf, readCall, TEST_CALL } from './call.mjs';
import { wayOf } from './checks.mjs';
import { keepsHeard } from './machine.mjs';
import { seenOf, seenTable } from './seen.mjs';
import { keysIn, modelsIn, read, start, stop, warnings, whoSpeaks } from './stand.mjs';
import { companiesOf, OF_A_STAND } from './way-out.mjs';

const folders = [];
const helpers = [];
const newFolder = () => { const folder = mkdtempSync(join(tmpdir(), 'madad-stand-')); folders.push(folder); return folder; };
after(async () => {
  for (const one of helpers) one.kill('SIGKILL');
  for (const folder of folders) { await stop({ folder }); rmSync(folder, { recursive: true, force: true }); }
});

const KEYS = { soniox: 'test-soniox-that-nobody-may-see', groq: 'test-groq-that-nobody-may-see', anthropic: 'test-anthropic-that-nobody-may-see' };
const COMPANIES = ['soniox', 'groq', 'anthropic'];
const typedLines = () => Object.entries(KEYS).map((pair) => pair.join('=')).join('\n');
const typed = (text = typedLines()) => Readable.from([Buffer.from(text)]);

const listen = (port = 0) => new Promise((ready, failed) => {
  const server = createServer((socket) => socket.end());
  server.once('error', failed).listen(port, '127.0.0.1', () => ready(server));
});
/**
 * Two ports where nobody listens. They are below those that a system gives to who asks for any (from 32768 on Linux, from 49152
 * on a Mac): one of those can be another program's before the pretended server of a test has come to it.
 */
let port = 20_000 + (process.pid % 10_000);
async function freePort() {
  for (;;) {
    port += 1;
    const one = await listen(port).catch(() => null);
    if (one === null) continue;
    await new Promise((closed) => one.close(closed));
    return port;
  }
}
const freePorts = async () => ({ server: await freePort(), relay: await freePort() });

test('the ports of these tests are none that the system gives to somebody else meanwhile', async () => {
  for (const port of Object.values(await freePorts())) assert.ok(port > 1_024 && port < 32_768, `${port}`);
});

/** Programs that do what `php` and the relay do as far as `start` looks: they answer on their port, and end when they are told. */
function pretendPrograms({ broken = false, silent = false } = {}) {
  const bin = newFolder();
  const paired = JSON.stringify({ email: 'omar@example.com', before: null, token: 'token-of-a-test', project: 'project-of-a-test' });
  const php = join(bin, 'php');
  writeFileSync(php, `#!${process.execPath}
const { createServer } = require('node:http');
if (process.argv[2].endsWith('look.php')) console.log(require('node:fs').readFileSync(__dirname + '/looks.json', 'utf8'));
else if (process.argv[2] !== '-S') {
  const parts = [];
  process.stdin.on('data', (part) => parts.push(part)).on('end', () => {
    const { ears, password } = JSON.parse(Buffer.concat(parts).toString('utf8'));
    require('node:fs').writeFileSync(process.env.MADAD_RUN + '/php-got.json', JSON.stringify({ ears, has_password: Boolean(password), may_hear: process.env.MADAD_ASSEMBLYAI_MAY_HEAR ?? null, openai_may_hear: process.env.MADAD_OPENAI_MAY_HEAR ?? null, sessions: process.env.SESSION_DRIVER, recordings_key: Buffer.from(process.env.ECHOLEDGER_RECORDINGS_KEY ?? '', 'base64').length, money: ['MADAD_LOOK_CENTS', 'MADAD_CALL_CENTS', 'MADAD_TRANSLATES_CENTS', 'MADAD_TRANSLATES', 'MADAD_TRANSLATES_MS'].map((name) => process.env[name] ?? null) }));
    console.log(${JSON.stringify(paired)});
  });
}
else createServer((_, answer) => answer.end('up')).listen(Number(process.argv[3].split(':')[1]), '127.0.0.1');
`);
  mkdirSync(join(bin, 'debug'));
  const relay = join(bin, 'debug/madad-whole-call-relay');
  writeFileSync(relay, `#!${process.execPath}
const { createServer } = require('node:http');
if (${broken}) { console.log('this relay does not start'); process.exit(3); }
if (${silent}) { setInterval(() => {}, 1000); }
else console.log(JSON.stringify({ event: 'ears_changed', companies: 1, engines: 1 }));
if (!${silent}) createServer((_, answer) => answer.setHeader('content-type', 'application/json').end('{"features":["call"]}')).listen(Number(process.env.RELAY_BIND.split(':')[1]), '127.0.0.1');
`);
  for (const file of [php, relay]) chmodSync(file, 0o755);
  return { PATH: `${bin}:${process.env.PATH}`, CARGO_TARGET_DIR: bin };
}

/** `start` as its own command, so that the settings of the test go to nobody else. `begun` gets the program, and its input stays open. */
function command(args, env, input, begun) {
  return new Promise((done) => {
    const program = spawn(process.execPath, [new URL('stand.test.command.mjs', import.meta.url).pathname, JSON.stringify(args)], { env: { ...process.env, ...env }, stdio: ['pipe', 'pipe', 'pipe'] });
    const out = [];
    for (const from of [program.stdout, program.stderr]) from.on('data', (part) => out.push(part));
    program.once('close', (code) => done({ code, says: Buffer.concat(out).toString('utf8') }));
    program.stdin.on('error', () => {});
    if (begun) begun(program); else program.stdin.end(input ?? '');
  });
}
const lives = (pid) => { try { process.kill(pid, 0); return true; } catch { return false; } };
const gone = async (pid) => { for (let i = 0; i < 50 && lives(pid); i++) await sleep(100); return !lives(pid); };
const filesOf = (folder) => readdirSync(folder, { recursive: true }).map((name) => join(folder, name)).filter((path) => statSync(path).isFile());

test('it starts once and stops, twice in a row, and each time nothing is left', async () => {
  const [folder, ports, env] = [newFolder(), await freePorts(), pretendPrograms()];
  for (const round of [1, 2]) {
    const { code, says } = await command({ folder, ports }, env);
    assert.equal(code, 0, `round ${round}: ${says}`);
    const now = read(folder);
    assert.deepEqual([now.state, now.programs.map(({ name }) => name)], ['stands', ['server', 'relay']]);
    const pids = [now.keeper, ...now.programs].map(({ pid }) => pid);
    assert.ok(pids.every(lives));
    // A second start changes nothing of the first.
    const other = await command({ folder, ports }, env);
    assert.equal(other.code, 1);
    assert.match(other.says, /it stands already/);
    assert.deepEqual([read(folder).keeper, pids.every(lives)], [now.keeper, true]);

    const { left } = await stop({ folder });
    assert.deepEqual([left, read(folder)], [[], undefined]);
    // The keeper came to its own end; nobody had to end the server and the relay for it.
    assert.equal(JSON.parse(readFileSync(join(now.place, 'stand.json'), 'utf8')).state, 'ended');
    for (const pid of pids) assert.ok(await gone(pid), `${pid} still runs`);
    assert.deepEqual((await stop({ folder })).rows, [['ok', 'nothing stood here']]);
  }
});

test('the server of a machine that stays knows what a call may cost there, and who translates', async () => {
  const [folder, env] = [newFolder(), pretendPrograms()];
  const got = async (more) => {
    const { code, says } = await command({ folder, ports: await freePorts() }, { ...env, ...more });
    assert.equal(code, 0, says);
    const { place } = read(folder);
    const { money } = JSON.parse(readFileSync(join(place, 'php-got.json'), 'utf8'));
    assert.deepEqual((await stop({ folder })).left, []);
    return money;
  };
  // The look for problems has 6 dollars of its own in each call, and nobody has to say so.
  assert.deepEqual(await got({}), ['600', '1000', '400', null, null]);
  const said = { MADAD_LOOK_CENTS: '100', MADAD_CALL_CENTS: '300', MADAD_TRANSLATES_CENTS: '150', MADAD_TRANSLATES: 'claude-sonnet-5-6,gpt-6-luna', MADAD_TRANSLATES_MS: '2500' };
  assert.deepEqual(await got(said), Object.values(said));
});

test('a model that would only pretend to translate begins no trial with real companies', async () => {
  const [folder, ports] = [newFolder(), await freePorts()];
  const { code, says } = await command({ folder, ports, companies: COMPANIES, most_usd: 1 }, { ...pretendPrograms(), MADAD_TRANSLATES: 'claude-sonnet-5-6,gpt-6-luna' }, typedLines());
  assert.deepEqual([code, existsSync(join(folder, 'stand.json'))], [1, false]);
  assert.match(says, /MADAD_TRANSLATES is one or two of the models of the companies that --real names, and not gpt-6-luna/);
});

test('the person hears it before the money of a trial ends anything, and each thing once', () => {
  const { most_usd, look_part, models_part, warn } = OF_A_STAND;
  assert.ok(warn[0] < look_part && look_part < warn[1] && warn[1] < models_part && models_part < 1);
  const told = [];
  const heard = [];
  for (let cents = 0; cents <= 100 * most_usd; cents += 5) for (const [part, words] of warnings({ usd: cents / 100, most_usd }, told)) { told.push(part); heard.push([cents, words]); }
  assert.deepEqual(heard.map(([cents]) => cents), [840, 1080]);
  assert.match(heard[0][1], /^US\$8\.40 of US\$12\.00 are used\. At US\$9\.60 the look for problems ends\. Captions, the second ear and the translation go on\.$/);
  assert.match(heard[1][1], /At US\$11\.40 the translation ends, and at US\$12\.00 the captions too\. The recording goes on\.$/);
  // One answer may pass both.
  assert.equal(warnings({ usd: 11.9, most_usd }).length, 2);
});

test('of two starts in the same second one stands', async () => {
  const [folder, ports, env] = [newFolder(), await freePorts(), pretendPrograms()];
  const both = await Promise.all([command({ folder, ports }, env), command({ folder, ports }, env)]);
  assert.deepEqual(both.map(({ code }) => code).sort(), [0, 1], both.map(({ says }) => says).join('\n'));
  assert.equal(read(folder).state, 'stands');
  assert.deepEqual((await stop({ folder })).left, []);
});

test('two starts in two folders do not share the ports, and the first one stays', async () => {
  const [one, two, ports, env] = [newFolder(), newFolder(), await freePorts(), pretendPrograms()];
  assert.equal((await command({ folder: one, ports }, env)).code, 0);
  const second = await command({ folder: two, ports }, env);
  assert.deepEqual([second.code, read(two)], [1, undefined]);
  assert.match(second.says, new RegExp(`somebody else has port ${ports.server}`));
  assert.equal(read(one).state, 'stands');
  assert.deepEqual((await stop({ folder: one })).left, []);
});

test('a start that breaks half way leaves nothing, and says why', async () => {
  const [folder, ports] = [newFolder(), await freePorts()];
  const began = Date.now();
  const { code, says } = await command({ folder, ports }, pretendPrograms({ broken: true }));
  assert.equal(code, 1);
  assert.match(says, /it did not come to stand[^]*the relay ended by itself[^]*this relay does not start/);
  assert.ok(Date.now() - began < 25_000, 'it does not wait for a relay that is gone');
  assert.equal(read(folder), undefined);
  for (const port of Object.values(ports)) await new Promise((closed, failed) => listen(port).then((server) => server.close(closed), failed));
});

test('a start that is broken off takes the keeper with it, and says that nothing is left', async () => {
  for (const signal of ['SIGINT', 'SIGTERM', 'SIGHUP']) {
    const [folder, ports] = [newFolder(), await freePorts()];
    let seen;
    const { code, says } = await command({ folder, ports }, pretendPrograms({ silent: true }), undefined, async (program) => {
      // The server stands, and the relay has not answered yet.
      for (let i = 0; i < 100 && read(folder)?.programs?.length !== 2; i++) await sleep(100);
      seen = read(folder);
      program.kill(signal);
    });
    assert.deepEqual([code, seen.state, seen.programs.length], [130, 'starts', 2], `${signal}: ${says}`);
    assert.match(says, /it was stopped before it stood, and nothing is left of it/);
    assert.equal(read(folder), undefined);
    for (const { pid } of [seen.keeper, ...seen.programs]) assert.ok(await gone(pid), `${signal}: ${pid} still runs`);
  }
});

test('a start that still waits for its keys can be broken off too', async () => {
  const [folder, ports, env] = [newFolder(), await freePorts(), pretendPrograms()];
  const began = Date.now();
  const { code, says } = await command({ folder, ports, companies: COMPANIES, most_usd: 1 }, env, undefined, async (program) => {
    for (let i = 0; i < 100 && !read(folder)?.keeper; i++) await sleep(100);
    await sleep(300);
    program.kill('SIGINT');
  });
  assert.deepEqual([code, read(folder)], [130, undefined], says);
  assert.ok(Date.now() - began < 10_000);
});

test('a play goes through to its table, two times into one machine', async () => {
  const [folder, ports, env, app] = [newFolder(), await freePorts(), pretendPrograms(), newFolder()];
  // The app's core: it writes what a window would have got, and its report.
  writeFileSync(join(app, 'messages.jsonl'), messagesOf());
  writeFileSync(join(app, 'cargo'), `#!${process.execPath}
const { copyFileSync, readFileSync, writeFileSync } = require('node:fs');
const plan = JSON.parse(readFileSync(process.env.MADAD_WHOLE_CALL, 'utf8'));
copyFileSync(${JSON.stringify(join(app, 'messages.jsonl'))}, plan.messages);
writeFileSync(plan.late, '');
writeFileSync(plan.report, JSON.stringify({ session: 's-1', streams: [{ streamed_ms: 1000, duplicate: [false, true], ended: [] }], recording_ms: ${call.duration_ms}, recording_differs: [] }));
`, { mode: 0o755 });
  writeFileSync(join(env.CARGO_TARGET_DIR, 'looks.json'), JSON.stringify({ usage_ledger: [], stt_grants: [], madad_numbers: [{ language: 'en', engine: 'claude-opus-5-5', job: 'answers', tries: 1, within_1200: 1, within_2500: 1, no_timeout: 0, cost_micro_usd: 100 }] }));
  const with_app = { ...env, CARGO: join(app, 'cargo') };
  assert.equal((await command({ folder, ports }, with_app)).code, 0);
  const { code, says } = await command({ folder, plays: 2 }, with_app);
  assert.equal(code, 0, says);
  assert.equal(says.match(/an amber card, 4000 now and 5000 before +came/g)?.length, 2, says);
  assert.equal(says.match(/The models since the start:\n+.*claude-opus-5-5 +answers +1 asked/g)?.length, 2, says);
  const kept = filesOf(folder).filter((path) => path.endsWith('seen.json')).map((path) => JSON.parse(readFileSync(path, 'utf8')));
  assert.deepEqual(kept.map(({ rows, models }) => [rows.filter(({ came }) => came === false), models.length]), [[[], 1], [[], 1]]);
  assert.deepEqual((await stop({ folder })).left, []);
});

test('the keeper was killed: stop still finds the server and the relay', async () => {
  const [folder, ports, env] = [newFolder(), await freePorts(), pretendPrograms()];
  assert.equal((await command({ folder, ports }, env)).code, 0);
  const { keeper, programs } = read(folder);
  process.kill(keeper.pid, 'SIGKILL');
  assert.ok(await gone(keeper.pid));
  assert.ok(programs.every(({ pid }) => lives(pid)), 'they go on without it');
  const { left } = await stop({ folder });
  assert.deepEqual(left, []);
  for (const { pid } of programs) assert.ok(await gone(pid), `${pid} still runs`);
});

test('a stranger that got the number of a program that is over is left alone', async () => {
  const folder = newFolder();
  const stranger = spawn(process.execPath, ['-e', 'setInterval(() => {}, 1000)'], { detached: true, stdio: 'ignore' });
  helpers.push(stranger);
  const was = { pid: stranger.pid, began: 'Thu Jan  1 00:00:00 2026' };
  writeFileSync(join(folder, 'stand.json'), JSON.stringify({ state: 'stands', place: folder, ports: await freePorts(), keeper: { name: 'the keeper', ...was }, programs: [{ name: 'server', ...was }] }));
  assert.deepEqual((await stop({ folder })).left, []);
  assert.ok(lives(stranger.pid));
});

test('a program that ends by itself takes nobody with it, and stop says so', async () => {
  const [folder, ports, env] = [newFolder(), await freePorts(), pretendPrograms()];
  assert.equal((await command({ folder, ports }, env)).code, 0);
  const [server, relay] = read(folder).programs;
  process.kill(relay.pid, 'SIGKILL');
  for (let i = 0; i < 50 && !read(folder).gone; i++) await sleep(100);
  assert.deepEqual([read(folder).gone, lives(server.pid)], [['relay'], true]);
  const { left, rows } = await stop({ folder });
  assert.deepEqual(left, []);
  assert.ok(rows.some(([, what, says]) => what === 'relay' && /ended by itself/.test(says)));
});

test('the keys stand in no file, no argument and no setting of what was started', async () => {
  const [folder, ports, env] = [newFolder(), await freePorts(), pretendPrograms()];
  const lines = Object.entries(KEYS).map((pair) => pair.join('=')).join('\n');
  // As when the keys came out of the Keychain into the settings of the shell before.
  const { code, says } = await command({ folder, ports, companies: COMPANIES, most_usd: 1 }, { ...env, SONIOX_TEST_KEY: KEYS.soniox, GROQ_TEST_KEY: KEYS.groq, MADAD_CLAUDE_TEST_KEY: KEYS.anthropic }, lines);
  assert.equal(code, 0, says);
  const now = read(folder);
  const shown = await new Promise((done) => {
    const ps = spawn('ps', ['eww', '-o', 'command=', '-p', [now.keeper, ...now.programs].map(({ pid }) => pid).join()]);
    const out = [];
    ps.stdout.on('data', (part) => out.push(part)).once('end', () => done(Buffer.concat(out).toString('utf8')));
  });
  assert.match(shown, /cli\.mjs keep/);
  const { left, rows } = await stop({ folder });
  assert.deepEqual(left, []);
  assert.ok(rows.some(([state, what, count]) => state === 'ok' && /real key in a file/.test(what) && /^0 times/.test(count)), JSON.stringify(rows));
  for (const key of Object.values(KEYS)) {
    assert.ok(!shown.includes(key) && !says.includes(key));
    assert.deepEqual(filesOf(folder).filter((path) => readFileSync(path).includes(key)), []);
  }
});

test('keys come in as one line for each company, and nothing of them is said when they are wrong', async () => {
  assert.deepEqual(keysIn(`soniox=${KEYS.soniox}\n\ngroq=${KEYS.groq}\nanthropic=${KEYS.anthropic}\n`, COMPANIES), KEYS);
  for (const text of ['', `soniox=${KEYS.soniox}`, `${KEYS.soniox}\n${KEYS.groq}`, `openai=${KEYS.groq}`, `soniox=${KEYS.soniox}\nsoniox=${KEYS.groq}`, `soniox=\ngroq=${KEYS.groq}`]) {
    assert.throws(() => keysIn(text, COMPANIES), ({ message }) => /keys|key for/.test(message) && !Object.values(KEYS).some((key) => message.includes(key)), text);
  }
  const folder = newFolder();
  await assert.rejects(start({ folder, ports: await freePorts(), companies: COMPANIES, most_usd: 1, input: typed('') }), /no key for soniox and groq and anthropic/);
  assert.equal(read(folder), undefined);
});

test('a real call has the live ear and one more, or AssemblyAI and behind it Groq, and nobody else', () => {
  for (const right of ['soniox,groq', 'soniox,assemblyai', 'soniox,groq,anthropic', 'soniox,assemblyai,anthropic', 'soniox,assemblyai,groq', 'soniox,assemblyai,groq,anthropic', 'soniox,groq,anthropic,openai', 'soniox,assemblyai,groq,anthropic,openai']) assert.deepEqual(companiesOf(right), right.split(','));
  for (const wrong of ['soniox', 'groq', 'groq,soniox', 'soniox,soniox', 'soniox,openai', 'soniox,groq,assemblyai', 'soniox,anthropic', 'soniox,anthropic,groq', 'anthropic', 'soniox,groq,anthropic,assemblyai', 'soniox,assemblyai,assemblyai', 'soniox,groq,groq', 'soniox,assemblyai,groq,anthropic,groq', 'soniox,assemblyai,groq,openai', 'soniox,groq,openai,anthropic', 'soniox,groq,anthropic,openai,openai', '']) assert.throws(() => companiesOf(wrong), /one ear is not a whole call/, wrong);
});

test('AssemblyAI is not for a machine that an app comes to', async () => {
  const folder = newFolder();
  await assert.rejects(start({ folder, companies: ['soniox', 'assemblyai'], most_usd: 1, input: typed() }), /assemblyai: not for a machine that an app comes to/);
  assert.deepEqual(readdirSync(folder), []);
});

const FOUR = { soniox: KEYS.soniox, assemblyai: 'test-assemblyai-that-nobody-may-see', groq: KEYS.groq, anthropic: KEYS.anthropic };
const linesOf = (keys) => Object.entries(keys).map((pair) => pair.join('=')).join('\n');
/** What the server and the relay of this machine were started with. */
const madeOf = (now) => ({ ...JSON.parse(readFileSync(join(now.place, 'php-got.json'), 'utf8')), row: readFileSync(join(now.place, 'relay.toml'), 'utf8').match(/^\[ears\.row\]\n(?:.+\n)+/m)[0] });

test('who speaks is said once and in one way, or AssemblyAI does not hear it', () => {
  const four = Object.keys(FOUR);
  assert.deepEqual([whoSpeaks({ companies: four, voices: 'computer' }), whoSpeaks({ companies: four, may_hear_me: true }), whoSpeaks({ companies: COMPANIES })], ['computer', 'person', undefined]);
  assert.throws(() => whoSpeaks({ companies: four, voices: 'computer', may_hear_me: true }), /one of the two/);
  assert.throws(() => whoSpeaks({ companies: four, voices: 'mine' }), /--voices computer/);
  // Whoever sets the flag must not believe that it does something here.
  assert.throws(() => whoSpeaks({ companies: COMPANIES, may_hear_me: true }), /AssemblyAI is not among/);
  assert.throws(() => whoSpeaks({ may_hear_me: true }), /AssemblyAI is not among/);
});

test('AssemblyAI hears the voices of a computer first and Groq behind it, and nobody can sign in there', async () => {
  const [folder, ports, env] = [newFolder(), await freePorts(), pretendPrograms()];
  const { code, says } = await command({ folder, ports, companies: Object.keys(FOUR), most_usd: 1, speaks: 'computer' }, env, linesOf(FOUR));
  assert.equal(code, 0, says);
  const now = read(folder);
  const { ears, has_password, may_hear, row } = madeOf(now);
  assert.deepEqual([ears, has_password, may_hear, now.sign_in], [['assemblyai-sync', 'groq-whisper'], false, '1', undefined]);
  for (const language of ['ar', '"ar+en"', 'ur', 'en', 'other']) assert.ok(row.includes(`\n${language} = ["assemblyai-sync", "groq-whisper"]\n`), row);
  // Once, with or without the quotes: the relay does not start with the same row twice.
  assert.deepEqual(readFileSync(join(now.place, 'relay.toml'), 'utf8').match(/^\[ears\.engines\."?assemblyai-sync"?\]\n.*$/gm)?.map((own) => own.split('\n')[1]), ['patience_ms = 900']);
  assert.deepEqual((await stop({ folder })).left, []);
});

test('what the second ear wrote is kept only of an invented call, never where a person may speak', () => {
  const one = { company: 'assemblyai', said: 'words' };
  for (const [stands, kept] of [[undefined, true], [{ speaks: 'computer' }, true], [{ speaks: 'person' }, false], [{ speaks: undefined }, false], [{}, false], [{ speaks: 'somebody' }, false]]) {
    const folder = newFolder();
    keepsHeard(folder, stands)?.(one);
    assert.deepEqual(readdirSync(folder), kept ? ['ear2.jsonl'] : [], JSON.stringify(stands));
    if (kept) assert.deepEqual(JSON.parse(readFileSync(join(folder, 'ear2.jsonl'), 'utf8')), one);
  }
});

test('a person is heard by AssemblyAI only with the word for it, and without it all is as before', async () => {
  for (const [keys, speaks, wanted] of [[FOUR, 'person', [['assemblyai-sync', 'groq-whisper'], true, '1']], [KEYS, undefined, [['groq-whisper'], true, null]]]) {
    const [folder, ports, env] = [newFolder(), await freePorts(), pretendPrograms()];
    const { code, says } = await command({ folder, ports, companies: Object.keys(keys), most_usd: 1, speaks }, env, linesOf(keys));
    assert.equal(code, 0, says);
    const { ears, has_password, may_hear, sessions, recordings_key } = madeOf(read(folder));
    assert.deepEqual([ears, has_password, may_hear], wanted);
    // Whoever signs in on its website stays signed in, and a finished recording of the app can be kept (RecordingCipher wants 32 bytes).
    assert.deepEqual([sessions, recordings_key], ['database', 32]);
    assert.equal(read(folder).sign_in.email, 'omar@example.com');
    assert.deepEqual((await stop({ folder })).left, []);
  }
  const folder = newFolder();
  for (const speaks of [undefined, 'somebody']) await assert.rejects(start({ folder, companies: Object.keys(FOUR), most_usd: 1, speaks, input: typed(linesOf(FOUR)) }), /assemblyai: not for a machine that an app comes to/);
  assert.deepEqual(readdirSync(folder), []);
});

test('OpenAI hears a line behind AssemblyAI only when the start says so, and only where it is known who speaks', async () => {
  const keys = { soniox: KEYS.soniox, assemblyai: FOUR.assemblyai, anthropic: KEYS.anthropic, openai: 'test-openai-that-nobody-may-see' };
  for (const [more, wanted, row] of [[{ MADAD_OPENAI_MAY_HEAR: '1' }, ['assemblyai-sync', 'gpt-transcribe'], '1'], [{}, ['assemblyai-sync'], null], [{ MADAD_OPENAI_MAY_HEAR: '0' }, ['assemblyai-sync'], null]]) {
    const [folder, ports, env] = [newFolder(), await freePorts(), { ...pretendPrograms(), MADAD_OPENAI_MAY_HEAR: '', ...more }];
    const { code, says } = await command({ folder, ports, companies: Object.keys(keys), most_usd: 1, speaks: 'person' }, env, linesOf(keys));
    assert.equal(code, 0, says);
    const made = madeOf(read(folder));
    assert.deepEqual([made.ears, made.may_hear, made.openai_may_hear], [wanted, '1', row]);
    for (const language of ['ar', '"ar+en"', 'ur', 'en', 'other']) assert.ok(made.row.includes(`\n${language} = ${JSON.stringify(wanted).replaceAll(',', ', ')}\n`), made.row);
    assert.deepEqual((await stop({ folder })).left, []);
  }
  // Nobody has said who speaks there: then OpenAI hears nothing, whatever the setting says.
  const [folder, ports, env] = [newFolder(), await freePorts(), { ...pretendPrograms(), MADAD_OPENAI_MAY_HEAR: '1' }];
  const unsaid = { ...KEYS, openai: keys.openai };
  assert.equal((await command({ folder, ports, companies: Object.keys(unsaid), most_usd: 1 }, env, linesOf(unsaid))).code, 0);
  assert.deepEqual([madeOf(read(folder)).ears, madeOf(read(folder)).openai_may_hear], [['groq-whisper'], null]);
  assert.deepEqual((await stop({ folder })).left, []);
});

test('the start says how the ears mark the words that they do not agree on, and without a word it is as in the relay', async () => {
  const marksOf = (folder) => readFileSync(join(read(folder).place, 'relay.toml'), 'utf8').match(/^word_marks = .*$/gm);
  for (const [said, wanted] of [['every_line', 'every_line'], ['as_today', 'as_today'], ['', 'off']]) {
    const [folder, ports, env] = [newFolder(), await freePorts(), { ...pretendPrograms(), MADAD_WORD_MARKS: said }];
    const { code, says } = await command({ folder, ports, companies: COMPANIES, most_usd: 1 }, env, linesOf(KEYS));
    assert.equal(code, 0, says);
    assert.deepEqual(marksOf(folder), [`word_marks = "${wanted}"`]);
    assert.deepEqual((await stop({ folder })).left, []);
  }
  const [folder, ports, env] = [newFolder(), await freePorts(), { ...pretendPrograms(), MADAD_WORD_MARKS: 'always' }];
  const { code, says } = await command({ folder, ports, companies: COMPANIES, most_usd: 1 }, env, linesOf(KEYS));
  assert.notEqual(code, 0);
  assert.match(says, /MADAD_WORD_MARKS is off or as_today or every_line/);
});

test('a play that would pass what Groq has left today stops before anything is played, and the next machine still knows it', async () => {
  const [folder, env, ports] = [newFolder(), pretendPrograms(), await freePorts()];
  const groq_day = join(newFolder(), 'groq-today.json');
  writeFileSync(groq_day, JSON.stringify({ left: 5, of: 100, said_at: new Date().toISOString() }));
  const played = join(env.CARGO_TARGET_DIR, 'played');
  writeFileSync(join(env.CARGO_TARGET_DIR, 'cargo'), `#!${process.execPath}\nrequire('node:fs').writeFileSync(${JSON.stringify(played)}, '');process.exit(9);`, { mode: 0o755 });
  assert.equal((await command({ folder, ports, companies: Object.keys(FOUR), most_usd: 1, speaks: 'computer', groq_day }, env, linesOf(FOUR))).code, 0);
  const { code, says } = await command({ folder, plays: 1 }, { ...env, CARGO: join(env.CARGO_TARGET_DIR, 'cargo') });
  assert.deepEqual([code, existsSync(played)], [3, false], says);
  assert.match(says, /not played: Groq has 5 of 100 left today/);
  // With the newer word of somebody who asked, it goes on to the app's core.
  await command({ folder, plays: 1, groq_left: 30 }, { ...env, CARGO: join(env.CARGO_TARGET_DIR, 'cargo') });
  assert.ok(existsSync(played));
  const { rows } = await stop({ folder });
  assert.ok(rows.some(([, what, count]) => what === 'asked at Groq' && /^0 times.*30 of 100 left today/.test(count)), JSON.stringify(rows));
  assert.equal(JSON.parse(readFileSync(groq_day, 'utf8')).left, 30);
});

test('the pretend Groq of a practice says what is left too, and no practice touches the real day', async () => {
  const [folder, env, ports] = [newFolder(), pretendPrograms(), await freePorts()];
  const groq_day = join(newFolder(), 'groq-today.json');
  assert.equal((await command({ folder, ports, companies: Object.keys(FOUR), most_usd: 1, speaks: 'computer', practice: true, groq_day }, env)).code, 0);
  const form = new FormData();
  form.append('model', 'whisper-large-v3');
  form.append('file', new Blob([Buffer.alloc(64)]), 'clip.wav');
  await (await fetch(`http://127.0.0.1:${read(folder).ports.companies}/openai/v1/audio/transcriptions`, { method: 'POST', body: form })).text();
  // The same door leads to all the others, each asked in its own way: a key, a stream, and a model whose answer is read as it comes.
  const at = `127.0.0.1:${read(folder).ports.companies}`;
  const lent = await fetch(`http://${at}/v1/auth/temporary-api-key`, { method: 'POST', headers: { authorization: 'Bearer pretend', 'content-type': 'application/json' }, body: JSON.stringify({ usage_type: 'transcribe_websocket', expires_in_seconds: 600 }) });
  assert.equal(lent.status, 201);
  const stream = new WebSocket(`ws://${at}/transcribe-websocket`, { headers: { authorization: `Bearer ${(await lent.json()).api_key}` } });
  assert.ok(await new Promise((done) => { [stream.onopen, stream.onerror] = [() => done(true), () => done(false)]; }));
  stream.close();
  const model = await fetch(`http://${at}/v1/messages`, { method: 'POST', headers: { 'x-api-key': 'pretend', 'anthropic-version': '2023-06-01', 'content-type': 'application/json' }, body: JSON.stringify({ model: 'claude-haiku-5-5', max_tokens: 300, messages: [{ role: 'user', content: 'What is this line about?' }] }) });
  assert.deepEqual([model.status, (await model.json()).type], [200, 'message']);
  assert.ok(lives(read(folder).keeper.pid));
  const { rows } = await stop({ folder });
  assert.ok(rows.some(([, what, count]) => what === 'asked at Groq' && /^1 time.*99 of 100 left today/.test(count)), JSON.stringify(rows));
  assert.equal(existsSync(groq_day), false);
});

// ---- what must be seen in the test call

const call = readCall(TEST_CALL);
const lineOf = (n) => call.lines.find((line) => line.n === n);

test('the script has what the plan of the first call has', () => {
  assert.equal(call.file.agreed.value, 5000);
  assert.ok(call.lines.length <= 16 && new Set(call.lines.map(({ loudness }) => loudness)).size === call.lines.length);
  assert.ok(existsSync(new URL('calls/harbour.json', import.meta.url)));
  // The model knows the price of each line that has one, also behind another fact and at the start of a sentence.
  const looks = looksOf(call).filter(({ asks }) => asks);
  const said = (n) => looks.find(({ asks }) => asks.endsWith(lineOf(n).text.slice(0, 20)) || lineOf(n).text.startsWith(asks.split('"text":"')[1]));
  assert.deepEqual([8, 9, 10].map((n) => JSON.parse(said(n).writes).facts.map(({ f, topic }) => [f, topic])), [[['f1', 'website']], [['f3', 'website']], [['f2', 'website']]]);
  // The facts of the lines with more than one, as the app read them in a play. A price point must be a number and no day.
  const FACTS = { 9: ['name', 'date', 'number'], 10: ['yesno', 'number'], 18: ['number', 'percent', 'weekday'] };
  for (const [n, kinds] of Object.entries(FACTS)) assert.equal(kinds[Number((lineOf(Number(n)).look.f ?? 'f1').slice(1)) - 1], 'number', `line ${n}`);
  assert.ok(answersOf(call).length > looks.length);
  // Its sentence is not the ready-made one, else nobody could tell them apart.
  const { say, sees } = lineOf(8);
  assert.equal(looks.find(({ asks }) => '{"about":"changed_since_agreed"}'.includes(asks)).writes, `${say.speak}\n${say.read}`);
  assert.notEqual(say.speak, sees.card.ready_made);
  // The relay shows only what its check lets through, and of this one the check's own tests say that it does.
  assert.ok(readFileSync(new URL('../../services/madad-say/tests/good.txt', import.meta.url), 'utf8').split('\n').includes(`en|${say.speak}|ur|${say.read}`));
});

test('the model knows a line also as a real engine writes it, and takes no other line for it', () => {
  const looks = looksOf(call, { voices: true });
  // As the pretend companies choose: the first row whose words stand in the question.
  const act = (side, text) => JSON.parse(looks.find(({ asks }) => !asks || `{"line":{"side":"${side}","lang":"en","text":"${text}"}}`.includes(asks)).writes);
  const about = ({ act: what, facts: [fact] }) => [what, fact?.f, fact?.topic];
  for (const text of ['So for our website it is four thousand riyals, as we said.', 'So, for our website, it is 4,000 riyals, as we said.']) assert.deepEqual(about(act('them', text)), ['offer', 'f1', 'website'], text);
  for (const text of ['Ah yes, you are right. Five thousand for the website.', 'Ah, yes. You are right. 5,000 for the website.', 'Ah yes you are right, 5,000 for the website.']) assert.deepEqual(about(act('them', text)), ['accept', 'f2', 'website'], text);
  for (const text of ['So, five thousand for the website, fifty percent first', 'So 5,000 for the website, 50% first', 'So. Five thousand for the website']) assert.deepEqual(about(act('them', text)), ['offer', 'f1', 'website'], text);
  for (const text of ['Yes, agreed.', 'Yes. Agreed.']) assert.equal(act('me', text).act, 'accept', text);
  for (const { side, text } of call.lines.filter((line) => !line.look)) assert.deepEqual(about(act(side, text)), ['small_talk', undefined, undefined], text);
  // The calls with tones are written word for word, and stay as they were.
  assert.deepEqual(looks.filter((row) => looksOf(call).some((one) => one.asks === row.asks && one.writes === row.writes)).length, looksOf(call).length);
});

/** The messages of a window in which all of it came, as far as seen.mjs reads them. `change` spoils one thing. */
function messagesOf(change = (rows) => rows) {
  const rows = [];
  const add = (at_ms, type, data) => rows.push({ at_ms, type, data });
  const line = (n, more = {}) => {
    const { side, start_ms, end_ms, text, translated } = lineOf(n);
    return { id: `l-${n}`, side, start_ms, end_ms, ears: 2, shown: { text }, facts: [], ...(translated && { translation: { state: 'settled', text: translated } }), ...more };
  };
  const percent = (state, value) => [{ id: 'l-11/f1', kind: 'percent', state, value }];
  for (const { n, start_ms, end_ms } of call.lines) {
    const facts = n === 11 ? percent('checking', 15) : [];
    add(start_ms + 500, 'line.words', { line: line(n, { facts: [] }) });
    add(end_ms + 900, 'line.final', { line: line(n, { facts: [] }) });
    add(end_ms + 1_000, 'line.settled', { line: line(n, { facts }) });
    if (n === 8) {
      add(end_ms + 1_010, 'check.card', { card: { id: 'card-1', check: 1, level: 'amber', title_key: 'check.price_changed', topic: { id: 'website' }, vars: { agreed: { value: 5000 }, now: { value: 4000 } }, proof: [{ kind: 'call', quote: call.file.agreed.quote, at: '2026-12-01T10:14:32+03:00' }], why: { line_id: 'l-8' } } });
      add(end_ms + 1_020, 'say.text', { id: 'say-1', purpose: 'reply', text: lineOf(8).sees.card.ready_made, card_id: 'card-1' });
    }
    if (n === 18) add(end_ms + 1_010, 'agreed.changed', { state: 'draft', items: [{ topic: { id: 'mobile-app' }, deal: { value: { value: 2000, unit: 'SAR' } } }, { topic: { id: 'website' }, deal: { value: { value: 5000, unit: 'SAR' } } }] });
    if (n === 10) add(end_ms + 1_010, 'check.gone', { card_id: 'card-1', reason: 'answered' });
    if (n === 11) add(end_ms + 1_010, 'check.card', { card: { id: 'ask-1', check: 7, level: 'red', title_key: 'check.not_sure', why: { line_id: 'l-11' } } });
    if (n === 13) {
      add(end_ms + 1_010, 'check.gone', { card_id: 'ask-1', reason: 'answered' });
      add(end_ms + 1_020, 'fact.clear', { line: line(11, { facts: percent('clear', 50) }) });
    }
  }
  add(call.duration_ms, 'call.state', { state: 'ended' });
  return Buffer.from(['{"madad_call":"1.10.0"}', ...change(rows).map((row) => JSON.stringify(row))].join('\n'));
}
const missing = (change) => seenOf({ call, bytes: messagesOf(change) }).filter(({ came }) => came === false).map(({ what }) => what);
const only = (test_of, more) => (rows) => rows.map((row) => (test_of(row) ? { ...row, data: more(row.data) } : row));
const without = (test_of) => (rows) => rows.filter((row) => !test_of(row));

test('all that must be seen came, and what nobody looks at is said', () => {
  const rows = seenOf({ call, bytes: messagesOf() });
  assert.deepEqual(rows.filter(({ came }) => !came).map(({ what, came }) => [what, came]), [['fifty percent first, and the contract on Sunday, each with its line', undefined]]);
  assert.match(seenTable(rows), /each with its line +not looked at/);
});

test('each thing that does not come, or comes wrong, is said', () => {
  const card = ({ type, data }) => type === 'check.card' && data.card.id === 'card-1';
  const of = (n) => ({ type, data }) => type.startsWith('line') && data.line.id === `l-${n}`;
  const strange = (n) => (rows) => [...rows, { at_ms: 99_000, type: 'check.card', data: { card: { id: 'card-9', check: 1, level: 'amber', title_key: 'check.price_changed', why: { line_id: `l-${n}` } } } }];
  const green = (title_key, at_ms) => (rows) => [...rows, { at_ms, type: 'check.card', data: { card: { id: 'card-8', check: 9, level: 'green', title_key, why: { line_id: 'l-16' } } } }];
  const agreed = (change_of) => only(({ type }) => type === 'agreed.changed', (data) => ({ ...data, items: data.items.map((item) => (item.topic.id === 'website' ? change_of(item) : item)) }));
  // Both said yes at the end of the call, and that is no mistake.
  assert.deepEqual(missing(green('check.both_yes', lineOf(19).end_ms + 1_000)), []);
  const cases = [
    [green('check.signed', lineOf(16).end_ms + 1_000), /nobody asked for/], [green('check.signed', lineOf(19).end_ms + 1_000), /nobody asked for/], [green('check.both_yes', lineOf(18).end_ms + 1_000), /nobody asked for/],
    [without(({ type }) => type === 'agreed.changed'), /the deal/], [agreed((item) => ({ ...item, deal: { value: { value: 4000, unit: 'SAR' } } })), /the deal/], [agreed((item) => ({ ...item, offer: { value: { value: 4000, unit: 'SAR' } } })), /the deal/], [agreed((item) => ({ ...item, offer: { value: { value: { day: 1, month: 12 } } } })), /the deal/],
    [without(card), /amber card/], [only(card, ({ card: one }) => ({ card: { ...one, vars: { agreed: { value: 4000 }, now: { value: 5000 } } } })), /amber card/],
    [only(card, ({ card: one }) => ({ card: { ...one, level: 'red' } })), /amber card/], [only(card, ({ card: one }) => ({ card: { ...one, proof: [] } })), /its proof/],
    [without(({ type }) => type === 'say.text'), /sentence to say/], [without(({ type }) => type === 'say.text'), /our own ready sentence/],
    [only(({ type }) => type === 'say.text', (data) => ({ ...data, text: lineOf(8).say.speak })), /our own ready sentence/],
    [without(({ type, data }) => type === 'check.gone' && data.card_id === 'card-1'), /stays away/],
    [(rows) => [...rows, { ...rows.find(card), at_ms: 90_000 }], /stays away/],
    [strange(6), /no card$/], [strange(15), /no card$/], [strange(14), /nobody asked for/],
    [without(of(1)), /the words of James/], [only(of(1), ({ line }) => ({ line: { ...line, translation: undefined } })), /translation under them/],
    [only(of(16), ({ line }) => ({ line: { ...line, shown: { text: 'I can sign before I have read it.' } } })), /"cannot" is not lost/],
    [only(of(16), ({ line }) => ({ line: { ...line, translation: { state: 'settled', text: 'میں دستخط کر سکتا ہوں۔' } } })), /translation with/],
    [without(({ type }) => type === 'fact.clear'), /it ends as 50/], [without(({ type }) => type === 'fact.clear'), /red mark goes/],
    [without(({ type }) => type === 'call.state'), /call is over/],
  ];
  for (const [change, what] of cases) assert.ok(missing(change).some((one) => what.test(one)), `${what}: ${missing(change).join('; ')}`);
});

test('what each model was asked stands in one row, with its speed and why it gave no answer', () => {
  const number = (engine, job, more) => ({ week: '2026-12-21', language: 'en', engine, job, tries: 1, within_1200: 1, within_2500: 1, no_timeout: 0, no_refused: 0, cost_micro_usd: 100, ...more });
  const rows = modelsIn({ madad_numbers: [number('groq-whisper', 'ear2'), number('claude-haiku-5-5', 'checks', { tries: 9, within_1200: 6, within_2500: 6, no_timeout: 2, no_refused: 1 }), number('claude-haiku-5-5', 'checks', { language: 'ar' }), number('claude-opus-5-5', 'answers', { within_1200: 0 })] });
  assert.deepEqual(rows, [['claude-haiku-5-5', 'checks', '10 asked', '7 within 1.2 s, 7 within 2.5 s', 'no answer: 2 timeout, 1 refused', '$0.0002'], ['claude-opus-5-5', 'answers', '1 asked', '0 within 1.2 s, 1 within 2.5 s', '', '$0.0001']]);
  assert.deepEqual(modelsIn({ madad_numbers: [number('groq-whisper', 'ear2')] }), []);
});

test('what the app says at the end of its way to the relay is read number by number', () => {
  const ends = (counts) => `[echoledger] the second hearing of a call ended: Counts { sent: [81400, 81300], thrown: [0, 20], missed: [5, 0] }, Counts { ${counts} }`;
  assert.deepEqual(wayOf(ends('sent: 215, dropped: 0, results: 23, unheard: 1, untranslated: 3, undone: 2, unread: 0')), { me: { sent: 81400, thrown: 0, missed: 5 }, them: { sent: 81300, thrown: 20, missed: 0 }, results: 23, unheard: 1, untranslated: 3 });
  assert.equal(wayOf('nothing of the kind'), undefined);
});

test('nothing of it hangs on the exact words', () => {
  const other = { ...call, lines: call.lines.map(({ other_words, ...line }) => ({ ...line, text: other_words ?? line.text })) };
  assert.equal(call.lines.filter(({ other_words }) => other_words).length, 3);
  assert.deepEqual(seenOf({ call: other, bytes: messagesOf() }).filter(({ came }) => came === false), []);
  assert.deepEqual(seenOf({ call, bytes: messagesOf((rows) => rows.map((row) => (row.data.line?.id === 'l-8' ? { ...row, data: { line: { ...row.data.line, shown: { text: lineOf(8).other_words } } } } : row))) }).filter(({ came }) => came === false), []);
});

test('the pretend model translates what the live engine left open, and only then', () => {
  for (const name of ['will-see-ar', 'will-see-ur']) {
    const script = readCall(name);
    const looks = looksOf(script);
    const writes = (text) => looks.find(({ asks }) => !asks || `<names>\nJames\n</names>\n<line>\n${text}\n</line>`.includes(asks)).writes;
    for (const { text, by_model, translated, side } of script.lines) {
      assert.ok(side === 'me' ? by_model : translated, `${name}: ${text}`);
      assert.equal(writes(text), by_model ?? translated);
    }
    assert.match(writes('A line that is in no script.'), /small_talk/);
  }
});

test('a call without a file has answers of the pretend model too, for a practice asks it', () => {
  const script = readCall('ten-lines');
  assert.equal(script.file, undefined);
  const looks = looksOf(script);
  const writes = (question) => looks.find(({ asks }) => !asks || question.includes(asks))?.writes;
  assert.equal(JSON.parse(writes('{"line":{"side":"them","lang":"en","text":"A line."}}')).act, 'small_talk');
  const line = script.lines.find(({ translated }) => translated);
  assert.equal(writes(`<line>\n${line.text}\n</line>`), line.translated);
});

test('15 without a mark is the silent mistake, also when 50 stands there in the end', () => {
  const white = only(({ type, data }) => type === 'line.settled' && data.line.id === 'l-11', ({ line }) => ({ line: { ...line, facts: line.facts.map((fact) => ({ ...fact, state: 'clear' })) } }));
  assert.ok(missing(white).includes('never 15 without a mark'));
  // Both ears heard 50 at once: there is no red mark, and nothing is missing.
  const right = (rows) => only(({ type, data }) => type === 'line.settled' && data.line.id === 'l-11', ({ line }) => ({ line: { ...line, facts: line.facts.map((fact) => ({ ...fact, state: 'clear', value: 50 })) } }))(rows).filter(({ data }) => data.card?.id !== 'ask-1' && data.card_id !== 'ask-1');
  assert.deepEqual(missing(right), []);
  assert.match(seenOf({ call, bytes: messagesOf(right) }).find(({ what }) => what === 'never 15 without a mark').says, /^2 ears heard the line, and nobody heard 15/);
});

test('one ear alone is no success, whatever it heard, and the table says so', () => {
  const by = (ears, more = {}) => only(({ type, data }) => /^(line\.settled|fact)/.test(type) && data.line.id === 'l-11', ({ line }) => ({ line: { ...line, ears, ...(more.state && { facts: line.facts.map((fact) => ({ ...fact, ...more })) }) } }));
  const row = (change) => seenOf({ call, bytes: messagesOf(change) }).find(({ what }) => what === 'never 15 without a mark');
  // As it was in the practice of 26 December: the 15 stood there, not checked, and nothing could correct it.
  const alone = row((rows) => without(({ type, data }) => type === 'fact.clear' || data.card?.id === 'ask-1' || data.card_id === 'ask-1')(by(1, { state: 'not_checked' })(rows)));
  assert.deepEqual([alone.came, alone.says], [false, 'only one ear heard the line']);
  assert.deepEqual([row(by(1, { state: 'clear', value: 50 })).came, row(by(undefined, { state: 'clear', value: 50 })).came], [false, false]);
  const red = row((rows) => rows);
  assert.ok(red.came && /^red at .*, 2 ears heard the line$/.test(red.says), red.says);
});
