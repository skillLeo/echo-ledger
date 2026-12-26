// A whole captioned call on this machine, from two sides of sound to the messages of the call window. The server, the relay
// and the app's core are the real ones; what only pretends, and what is never played, stands under every table (PRETENDS and
// NOT_PLAYED, below). With --real the voices of the call go out to real companies, which costs money (way-out.mjs).

import { existsSync, mkdirSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { request as askPlain } from 'node:http';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { parseArgs } from 'node:util';
import { PretendEngines } from '../madad-pretend-engines/server.mjs';
import { CALLS, RATE, readCall, TEST_CALL } from './call.mjs';
import { checksOf, MISSING, table, timeTable } from './checks.mjs';
import { earsAway, FAULTS } from './faults.mjs';
import { build, Machine, timesIn } from './machine.mjs';
import { groqSays, MOST_OF_A_PLAY } from './groq-day.mjs';
import { everyTime, heardTable, hearLines, HEARS, readLines } from './hear.mjs';
import { count, realChecks, realTable, rulesOfThisBuild } from './measure.mjs';
import { REAL_CALLS, readFolder, speak } from './real.mjs';
import { addresses, keep, play as playInto, start, stop, whoSpeaks } from './stand.mjs';
import { companiesOf, WayOut } from './way-out.mjs';

const PRETENDS = [
  'Soniox, Groq, OpenAI, Microsoft and Anthropic: tools/madad-pretend-engines answers for them, and the sound is tones',
  'that all is done at Groq that our side still has to do there, with a paid plan (tools/madad-whole-call/server/start.php)',
  'that OpenAI may hear a line again, in the calls "doubts-…": today it may not, and with Groq alone no doubt changes a number',
  'the key an engine sends: the relay gets one from the server, but its test door sends a made-up one of its own',
  'the app asking for its two live streams, and telling the names of the call: its own code needs a window',
  'a window: a file takes its messages',
];

/** Parts of a call that this one never comes to: "ok" above says nothing about them. */
const NOT_PLAYED = [
  'the web',
  'a page of the website that follows the call',
];

/** What pretends in a call with real companies, beside the last three of PRETENDS. */
const PRETENDS_BESIDE_REAL = [
  'every other company: tools/madad-pretend-engines answers for it. The checking model is one of them unless --real names "anthropic"; then it knows a line only when the script says what the line is about',
  'that AssemblyAI may hear customers: it may not, and hears only the voices of a computer here, or a person who has said yes to it (tools/madad-whole-call/server/start.php)',
];

/** So many calls play side by side: each of them is quiet for most of its time. */
const AT_ONCE = 4;

/** Where the key of each company comes from: `el-secret --env` puts it there, and it leaves this program's settings at once. */
const KEY_IN = { soniox: 'SONIOX_TEST_KEY', assemblyai: 'ASSEMBLYAI_TEST_KEY', groq: 'GROQ_TEST_KEY', anthropic: 'MADAD_CLAUDE_TEST_KEY' };
const MOST_USD = '0.50';

const USAGE = `usage: node tools/madad-whole-call/cli.mjs <command> [--call ${CALLS.join()},${TEST_CALL}] [--fault none] [--folder <folder>] [--built] [--real soniox,assemblyai,groq]
  build      builds the two Rust programs, and plays nothing
  run        plays the calls and says what came of them; exit code 0 when only what is known to be missing is missing
  start      starts the server, the relay and the companies in --folder, and leaves them standing, for an app or for "play". With
             --real soniox,groq,anthropic the keys come on standard input, a line for each company: soniox=<key>. Without
             "anthropic" the checking model pretends. AssemblyAI (soniox,assemblyai,groq,anthropic) hears a line again only with
             one of these two, and Groq is behind it then:
               --voices computer            only "play" speaks there, and nobody can sign in
               --assemblyai-may-hear-me     a person speaks, who has said yes, and training is switched off at AssemblyAI
  play       plays the call "${TEST_CALL}", or the folder of --call, into what stands in --folder, and says what must be seen
  stop       ends what stands in --folder, and looks that nothing is left
  hear       asks Soniox and AssemblyAI, and nobody else, what they hear in the single lines of --folder (lines.json, and a WAV for
             each; only voices of a computer): --real soniox,assemblyai, --only <beginning of names>, --tries (2 when left out)
             With --call <folder with voices> --line <number> --opening <file with { first, terms }, what the app and the relay
             ask with> each line is heard in its place in that call, after all that was said before it. Alone it may be heard in another way.
  voices     lets the voices of --voices say the calls ${REAL_CALLS.join()}, each into a folder of --folder; nothing is played aloud
  --call     which of them, with a comma between (all when left out)
  --fault    what goes wrong in the call "${CALLS[0]}": ${Object.entries(FAULTS).map(([name, { says }]) => `${name}: ${says}`).join('\n             ')}
             more than one with a comma between them, or "all": they are played at the same time
  --folder   where everything of the run stands (a new folder when left out)
  --built    the two Rust programs are built already
  --real     the call goes out to these companies, and that COSTS MONEY. Then --call is the folder of one call of "voices", and
             MADAD_STARTER the folder that the bench counts with. It reads the facts with the rules of this commit, which are built
             the first time (MADAD_RULES: another program that is there). The keys come from the Keychain, and from nowhere else:
             el-secret --env ${KEY_IN.soniox}=<name> -- el-secret --env ${KEY_IN.assemblyai}=<name> -- node … run --real soniox,assemblyai
  --groq-day the file that keeps what Groq said last of its day. When left out, "start" takes groq-today.json in --folder, and
             "run" keeps and knows nothing of the day. Behind AssemblyAI a play may ask it ${MOST_OF_A_PLAY} times. One that would pass what is left today is not played: exit code 3
  --groq-left with "play" and "run": so many are left at Groq now, when somebody has just seen it
  --ports    with "start": where the server and the relay stand (8790,8791 when left out), for a second machine beside one of an app
  --most-usd so much may one call cost (${MOST_USD} when left out); then nothing more goes out
  --practice the same way without money: made-up keys, and pretend companies at its end. --call is one of ${CALLS.join()}`;

const running = new Set();

async function run({ call: names = [...CALLS, TEST_CALL].join(), fault, folder, built, real, practice, 'most-usd': most, 'groq-day': groq_day, 'groq-left': left }) {
  if (real !== undefined) return runReal({ name: names, folder, built, real, practice, most, groq_day, groq_left: numberOf(left) });
  if (practice || most !== undefined) throw new Error('--practice and --most-usd belong to --real');
  const calls = names.split(',');
  const strange = calls.filter((one) => ![...CALLS, TEST_CALL].includes(one));
  if (strange.length) throw new Error(`there is no call ${strange.join(', ')}; there are ${CALLS.join(', ')}, ${TEST_CALL}`);
  const faults = fault === 'all' ? Object.keys(FAULTS) : fault.split(',');
  const unknown = faults.filter((one) => !Object.hasOwn(FAULTS, one));
  if (unknown.length) throw new Error(`there is no fault ${unknown.join(', ')}; there are ${Object.keys(FAULTS).join(', ')}`);
  const place = folder ? resolve(folder) : mkdtempSync(join(tmpdir(), 'madad-whole-call-'));
  if (!built) await build();
  // The faults say which lines of the first call they hit. Every other call is played as it is.
  const games = calls.flatMap((name) => (name === CALLS[0] ? faults.map((one) => ({ name, fault: one, as: one })) : [{ name, fault: 'none', as: name }]));
  const waiting = [...games];
  const wrong = [];
  const player = async () => {
    for (let one = waiting.shift(); one; one = waiting.shift()) {
      const is_wrong = await (one.name === TEST_CALL ? playTwice(join(place, one.as)) : play(readCall(one.name), one.fault, join(place, one.as))).catch((error) => { console.log(`\n=== ${one.as}\nwrong: it did not come to its end: ${error.message}`); return true; });
      if (is_wrong) wrong.push(one);
    }
  };
  await Promise.all(Array.from({ length: AT_ONCE }, player));
  for (const one of PRETENDS) console.log(`only pretends: ${one}`);
  // Only the test call has a sentence of "What to say".
  for (const one of [...(calls.includes(TEST_CALL) ? [] : ['a sentence of "What to say"']), ...NOT_PLAYED]) console.log(`not played: ${one}`);
  console.log(`\n${table([['call', 'says'], ...games.map((one) => [one.as, wrong.includes(one) ? 'wrong' : 'ok'])])}`);
  return wrong.length ? 1 : 0;
}

/** The test call two times into one machine that stands, as for an app: what must be seen in it came both times, and stop leaves nothing. */
async function playTwice(folder) {
  const says = [];
  let wrong = false;
  const standing = { stop: () => stop({ folder }) };
  running.add(standing);
  try {
    await start({ folder });
    for (const time of ['first', 'second']) {
      const { place, text, ok } = await playInto({ folder, call: readCall(TEST_CALL) });
      says.push(`\n=== ${TEST_CALL}, the ${time} time, into a machine that stands\nin ${place}\n\n${text}`);
      wrong ||= !ok;
    }
  } finally {
    const { left, rows } = await stop({ folder });
    says.push(`\n${table(rows.map((row) => row.map(String)))}\n${left.length ? `LEFT: ${left.join(', ')}` : 'nothing is left'}`);
    wrong ||= left.length > 0;
    running.delete(standing);
    console.log(says.join('\n'));
  }
  return wrong;
}

/** One call, with one thing that goes wrong in it. Says whether anything of it is wrong that should not be. */
async function play(call, fault, place) {
  mkdirSync(place, { recursive: true });
  const machine = new Machine(place, call);
  running.add(machine);
  try {
    await machine.start();
    const { happens = [], mutes, says } = FAULTS[fault];
    const events = [...happens, ...earsAway(call)];
    const { report, messages: bytes, late } = await machine.play({ events, mutes });
    await machine.stopRelay();
    let server = await machine.look();
    const [saved] = server.client_agreements;
    const page = call.deal && saved && await machine.clientPage(saved);
    if (page) server = await machine.look();
    const kept = call.deal && await machine.agreementOf(report.session);
    const { checks, times } = checksOf({ call, bytes, late, report, server, page, kept, requests: machine.companies.requests(), holding: (text) => machine.companies.holding(text).length, file: machine.paired, folder: place, secrets: machine.secrets, fault: { ...FAULTS[fault], happens: events } });
    writeFileSync(join(place, 'checks.json'), JSON.stringify(checks, null, 2));
    // Each request: which engine got it, when it came and ended, and how long and loud its clip was. No word and no key.
    const clips = machine.companies.requests().map(({ engine, at_ms, ended_ms, status, hung_up, clip }) => ({ engine, at_ms, ended_ms, status, hung_up, ms: clip?.ms, loudest: clip?.loudest }));
    writeFileSync(join(place, 'clips.json'), JSON.stringify(clips));
    console.log([
      `\n=== ${call.name}, ${fault}: ${says}`, `${call.title}: ${call.lines.length} lines, ${(call.duration_ms / 1000).toFixed(0)} s, in ${place}`,
      timeTable(times), '', table([['', 'what', 'says'], ...checks.map((check) => [check.state, check.name, check.says])]), '',
      ...checks.filter(({ state }) => state === 'missing').map(({ name }) => `missing: ${name}: ${MISSING[name]}`),
    ].join('\n'));
    return checks.some(({ state }) => state === 'wrong');
  } finally {
    await machine.stop();
    running.delete(machine);
  }
}

/** The keys of these companies, out of the settings of this program, so that nothing it starts can have them. */
function keysOf(companies, practice) {
  const keys = Object.fromEntries(companies.map((name) => [name, practice ? `test-key-of-a-practice-${name}` : process.env[KEY_IN[name]]?.trim()]));
  for (const name of Object.values(KEY_IN)) delete process.env[name];
  const without = companies.filter((name) => !keys[name]);
  if (without.length) throw new Error(`no key: ${without.map((name) => KEY_IN[name]).join(' and ')} is empty (el-secret --env)`);
  return keys;
}

/** One call out to real companies, or a practice of it. Its table goes into the folder as table.json, without a word of the call. */
async function runReal({ name, folder, built, real, practice, most = MOST_USD, groq_day, groq_left }) {
  const companies = companiesOf(real);
  const keys = keysOf(companies, practice);
  const most_usd = Number(most);
  if (!(most_usd > 0 && most_usd <= 2)) throw new Error('--most-usd is more than 0 and at most 2 for one call');
  if (practice ? !CALLS.includes(name) : !existsSync(join(name ?? '', 'call.json'))) throw new Error(practice ? `a practice plays one of ${CALLS.join(', ')}` : 'say with --call the folder of one call that "voices" wrote');
  process.env.MADAD_RULES ??= await rulesOfThisBuild();
  await count([]); // before any money is spent: without the bench there would be no table
  const call = practice ? readCall(name) : readFolder(name);
  const place = join(folder ? resolve(folder) : mkdtempSync(join(tmpdir(), 'madad-real-call-')), `${call.name}-${new Date().toISOString().replace(/[:.]/g, '-')}`);
  if (!built) await build();
  mkdirSync(place, { recursive: true });
  const machine = new Machine(place, call, { keys, most_usd, practice, groq_day: groq_day && resolve(groq_day) });
  running.add(machine);
  try {
    await machine.start();
    machine.way.plays({ lines: call.lines.length, left: groq_left });
    const { report, messages: bytes } = await machine.play();
    await machine.stopRelay();
    const server = await machine.look();
    const { checks, rows, numbers } = await realChecks({ call, bytes, report, server, folder: place, secrets: machine.secrets, asked: machine.way.asked });
    writeFileSync(join(place, 'table.json'), JSON.stringify({ call: call.name, practice: Boolean(practice), numbers, rows, checks: checks.map(({ name: what, state }) => ({ what, state })) }, null, 1));
    writeFileSync(join(place, 'asked.json'), JSON.stringify(machine.way.asked));
    const groq = machine.way.groq();
    const { times, files } = timesIn(place, machine.way.secrets());
    checks.push({ name: 'no real key in any file of the run', state: times ? 'wrong' : 'ok', says: `${times} times in ${files} files` });
    console.log([
      `\n=== ${call.name}${practice ? ', a practice with pretend companies' : `, out to ${companies.join(' and ')}`}: ${call.title}`, `${call.lines.length} lines, ${(call.duration_ms / 1000).toFixed(0)} s, in ${place}`, '',
      realTable(rows), '', table([['', 'what', 'says'], ...checks.map((check) => [check.state, check.name, check.says])]), '',
      ...(groq ? [`Asked at Groq in this play: ${groqSays(groq)}`] : []),
      ...[...PRETENDS_BESIDE_REAL, ...PRETENDS.slice(-3)].map((one) => `only pretends: ${one}`),
    ].join('\n'));
    return checks.some(({ state }) => state === 'wrong') || rows.some(({ reached }) => reached === false) ? 1 : 0;
  } finally {
    await machine.stop();
    running.delete(machine);
  }
}

/** The sound of the calls of real/, each in its own folder. */
async function voices({ call: names, folder, voices: file }) {
  if (!folder || !file) throw new Error('say where the sound goes (--folder) and how the voices are started (--voices, the bench\'s voices.json)');
  const engines = JSON.parse(readFileSync(file, 'utf8'));
  for (const name of names?.split(',') ?? REAL_CALLS) {
    const { lines, duration_ms } = await speak(name, join(resolve(folder), name), engines);
    console.log(`${name}: ${lines.length} lines, ${(duration_ms / 1000).toFixed(0)} s`);
  }
}

/** Single lines, to two companies and nobody else: which of them is really hard to hear. */
async function hear({ folder, real = '', practice, only, tries = '2', 'most-usd': most = '0.10', call: in_call, line: n, opening: file_of_opening }) {
  if (!folder) throw new Error('say with --folder where the lines are');
  if (real !== HEARS.join()) throw new Error(`only Soniox and AssemblyAI hear single lines: --real ${HEARS.join()}`);
  const [most_usd, times] = [Number(most), Number(tries)];
  if (!(most_usd > 0 && most_usd <= 0.5)) throw new Error('--most-usd is more than 0 and at most 0.50 for single lines');
  if (!(Number.isInteger(times) && times > 0 && times <= 5)) throw new Error('--tries is a number from 1 to 5');
  const keys = keysOf(HEARS, practice);
  const lines = readLines(resolve(folder), only);
  // As in the call: all that this side said before the line, in the same stream, which is opened as the app opens it.
  if (![in_call, n, file_of_opening].every((one) => (one === undefined) === (in_call === undefined))) throw new Error('--call, --line and --opening belong together: the folder of a call with voices, the number of the line, and what the app and the relay ask with');
  let as_in_call = {};
  if (in_call) {
    const { lines: script, tapes } = readFolder(resolve(in_call));
    const line = script.find((one) => String(one.n) === n);
    if (!line) throw new Error(`the call has no line ${n}`);
    const tape = tapes[line.side];
    // Not all at the same moment: Soniox opens ten streams for an account, and an app may need two.
    const { first: opening, terms } = JSON.parse(readFileSync(resolve(file_of_opening), 'utf8'));
    if (!opening?.model || !Array.isArray(terms)) throw new Error('--opening is a file with { first, terms }: the first message of the app to Soniox, and the words the relay gives AssemblyAI');
    as_in_call = { before_it: new Int16Array(tape.buffer, tape.byteOffset, (line.start_ms * RATE) / 1000), opening, terms, at_once: 8 };
  }
  // Whatever is none of the two ends here. In a practice they are here too, and hear the same in every line.
  const here = await PretendEngines.start({ port: 0, answers: [{ text: 'I can pay 50% first.' }] });
  const ask = practice && ((options, came) => askPlain({ ...options, agent: false, host: '127.0.0.1', port: here.port, headers: { ...options.headers, host: `127.0.0.1:${here.port}` } }, came));
  const way = await WayOut.start({ keys, most_usd, pretend: here.port, ...(ask && { ask }) });
  const standing = { stop: () => Promise.all([way.close(), here.close()]) };
  running.add(standing);
  try {
    const rows = await hearLines({ port: way.port, lines, tries: times, terms: readCall(TEST_CALL).names.flatMap(({ forms }) => forms), ...as_in_call });
    const text = JSON.stringify({ practice: Boolean(practice), usd: way.usd(), rows }, null, 1);
    if (way.secrets().some((key) => text.includes(key))) throw new Error('a key stands in what was heard, so nothing is written');
    const file = join(resolve(folder), `heard-${new Date().toISOString().replace(/[:.]/g, '-')}.json`);
    writeFileSync(file, text);
    console.log([
      heardTable(rows), '', ...[['red every time, the two disagree', 'they disagree'], ['clear every time, both right', 'both right'], ['never take it, both wrong', 'BOTH WRONG']].map(([what, says]) => `${what}: ${everyTime(rows, says).join(', ') || 'no line'}`),
      practice ? 'a practice: nobody real was asked, and it cost nothing' : `at most $${way.usd().toFixed(3)}; nobody but these two was asked`, `in ${file}`,
    ].join('\n'));
    return rows.some(({ says }) => says === 'no answer') ? 1 : 0;
  } finally {
    await standing.stop();
    running.delete(standing);
  }
}

/** What somebody has just seen at Groq. */
function numberOf(left) {
  if (left !== undefined && !/^\d+$/.test(left)) throw new Error('--groq-left is a whole number');
  return left === undefined ? undefined : Number(left);
}

/** Where the server and the relay stand, when it is not the usual place: an app may be using the machine there. */
function portsOf(ports) {
  if (ports === undefined) return undefined;
  const [server, relay, ...more] = ports.split(',').map((one) => (/^\d+$/.test(one) ? Number(one) : NaN));
  if (more.length || server === relay || ![server, relay].every((port) => port >= 1024 && port <= 65_535)) throw new Error('--ports is two different numbers from 1024 to 65535, for the server and the relay: --ports 8890,8891');
  return { server, relay };
}

/** The machine that stays: what each of its commands says. */
async function stand(command, { folder, call: name, real, practice, voices: said, 'assemblyai-may-hear-me': may_hear_me, 'groq-day': groq_day, 'groq-left': left, 'most-usd': most = MOST_USD, ports }) {
  if (!folder) throw new Error('say with --folder where it stands');
  if (command === 'keep') return keep({ folder: resolve(folder) });
  if (command === 'start') {
    if (practice && real === undefined) throw new Error('--practice belongs to --real');
    const most_usd = Number(most);
    if (!(most_usd > 0 && most_usd <= 2)) throw new Error('--most-usd is more than 0 and at most 2');
    const companies = real === undefined ? undefined : companiesOf(real);
    const speaks = whoSpeaks({ companies, voices: said, may_hear_me });
    const now = await start({ folder, companies, most_usd, practice, speaks, groq_day, ports: portsOf(ports) });
    console.log([
      `it stands: ${addresses(now)}`,
      now.sign_in ? `sign in with ${now.sign_in.email} and the password ${now.sign_in.password} (a made-up person, on this machine alone)` : 'nobody can sign in: only the voices of a computer speak there, through "play"',
      ...(companies?.includes('assemblyai') ? ['AssemblyAI hears every line again, and Groq only in a doubt or when AssemblyAI does not answer'] : []),
      ...(now.cost?.groq ? [`Groq: ${groqSays(now.cost.groq)}`] : []),
      ...(may_hear_me ? [`nobody counts how often a call of the app asks Groq: the ${MOST_OF_A_PLAY} are for "play" alone. When its day is used up, a doubt has two ears`] : []),
      now.companies?.length ? `out to ${now.companies.join(' and ')}, for at most $${most_usd} until it is stopped` : 'every company is a pretend one, and nothing costs money',
      `its files: ${now.place}`, `stop it: node tools/madad-whole-call/cli.mjs stop --folder ${folder}`,
    ].join('\n'));
    return 0;
  }
  if (command === 'stop') {
    const { left, rows } = await stop({ folder });
    console.log(`${table(rows.map((row) => row.map(String)))}\n${left.length ? `LEFT: ${left.join(', ')}` : 'nothing is left'}`);
    return left.length ? 1 : 0;
  }
  const call = [undefined, TEST_CALL].includes(name) ? readCall(TEST_CALL) : readFolder(name);
  const { place, text, ok } = await playInto({ folder, call, groq_left: numberOf(left) });
  console.log(`\n=== ${call.name}: ${call.title}\nin ${place}\n\n${text}`);
  return ok ? 0 : 1;
}

const { positionals, values } = parseArgs({
  allowPositionals: true,
  options: {
    call: { type: 'string' }, fault: { type: 'string', default: 'none' }, folder: { type: 'string' }, built: { type: 'boolean', default: false },
    real: { type: 'string' }, practice: { type: 'boolean', default: false }, 'most-usd': { type: 'string' }, voices: { type: 'string' },
    'assemblyai-may-hear-me': { type: 'boolean', default: false }, 'groq-day': { type: 'string' }, 'groq-left': { type: 'string' },
    only: { type: 'string' }, tries: { type: 'string' }, line: { type: 'string' }, opening: { type: 'string' }, ports: { type: 'string' },
  },
});
// The keeper has an end of its own: it closes everything and counts before it goes. So has the start, which ends the keeper.
if (!['keep', 'start'].includes(positionals.join())) {
  for (const signal of ['SIGINT', 'SIGTERM']) process.once(signal, () => Promise.all([...running].map((machine) => machine.stop())).finally(() => process.exit(130)));
}
if (positionals.join() === 'run') {
  process.exitCode = await run(values).catch((error) => {
    if (!error.exit_code) throw error;
    console.error(`not played: ${error.message}`);
    return error.exit_code;
  });
}
else if (positionals.join() === 'hear') process.exitCode = await hear(values).catch((error) => { console.error(error.message); return 1; });
else if (positionals.join() === 'voices') await voices(values);
else if (positionals.join() === 'build') await build();
else if (['start', 'play', 'stop', 'keep'].includes(positionals.join())) process.exitCode = await stand(positionals[0], values).catch((error) => { console.error(error.message); return error.exit_code ?? 1; });
else {
  console.error(USAGE);
  process.exitCode = 2;
}
