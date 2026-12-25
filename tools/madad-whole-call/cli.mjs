// A whole captioned call on this machine, from two sides of sound to the messages of the call window. The server, the relay
// and the app's core are the real ones; what only pretends, and what is never played, stands under every table (PRETENDS and
// NOT_PLAYED, below). With --real the voices of the call go out to real companies, which costs money (way-out.mjs).

import { existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { parseArgs } from 'node:util';
import { CALLS, readCall } from './call.mjs';
import { checksOf, MISSING, table, timeTable } from './checks.mjs';
import { earsAway, FAULTS } from './faults.mjs';
import { build, Machine } from './machine.mjs';
import { count, realChecks, realTable, rulesOfThisBuild } from './measure.mjs';
import { REAL_CALLS, readFolder, speak } from './real.mjs';
import { COMPANIES } from './way-out.mjs';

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
  'a sentence of "What to say", and the web',
  'a page of the website that follows the call',
];

/** What pretends in a call with real companies, beside the last three of PRETENDS. */
const PRETENDS_BESIDE_REAL = [
  'Groq, Microsoft and Anthropic: tools/madad-pretend-engines answers for them, and it knows nothing of this call',
  'that AssemblyAI may hear customers: it may not, and hears only the voices of a computer here (tools/madad-whole-call/server/start.php)',
];

/** So many calls play side by side: each of them is quiet for most of its time. */
const AT_ONCE = 4;

/** Where the key of each company comes from: `el-secret --env` puts it there, and it leaves this program's settings at once. */
const KEY_IN = { soniox: 'SONIOX_TEST_KEY', assemblyai: 'ASSEMBLYAI_TEST_KEY' };
const MOST_USD = '0.50';

const USAGE = `usage: node tools/madad-whole-call/cli.mjs <command> [--call ${CALLS.join()}] [--fault none] [--folder <folder>] [--built] [--real soniox,assemblyai]
  build      builds the two Rust programs, and plays nothing
  run        plays the calls and says what came of them; exit code 0 when only what is known to be missing is missing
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
  --most-usd so much may one call cost (${MOST_USD} when left out); then nothing more goes out
  --practice the same way without money: made-up keys, and pretend companies at its end. --call is one of ${CALLS.join()}`;

const running = new Set();
for (const signal of ['SIGINT', 'SIGTERM']) process.once(signal, () => Promise.all([...running].map((machine) => machine.stop())).finally(() => process.exit(130)));

async function run({ call: names, fault, folder, built, real, practice, 'most-usd': most }) {
  if (real !== undefined) return runReal({ name: names, folder, built, real, practice, most });
  if (practice || most !== undefined) throw new Error('--practice and --most-usd belong to --real');
  const calls = names.split(',');
  const strange = calls.filter((one) => !CALLS.includes(one));
  if (strange.length) throw new Error(`there is no call ${strange.join(', ')}; there are ${CALLS.join(', ')}`);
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
      const is_wrong = await play(readCall(one.name), one.fault, join(place, one.as)).catch((error) => { console.log(`\n=== ${one.as}\nwrong: it did not come to its end: ${error.message}`); return true; });
      if (is_wrong) wrong.push(one);
    }
  };
  await Promise.all(Array.from({ length: AT_ONCE }, player));
  for (const one of PRETENDS) console.log(`only pretends: ${one}`);
  for (const one of NOT_PLAYED) console.log(`not played: ${one}`);
  console.log(`\n${table([['call', 'says'], ...games.map((one) => [one.as, wrong.includes(one) ? 'wrong' : 'ok'])])}`);
  return wrong.length ? 1 : 0;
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

/** How often one of these texts stands in the files of the folder, whatever kind of file it is. Only the number is said. */
function timesIn(folder, texts) {
  const files = readdirSync(folder, { recursive: true }).map((name) => join(folder, name)).filter((path) => statSync(path).isFile());
  let times = 0;
  for (const path of files) {
    const bytes = readFileSync(path);
    for (const text of texts) for (let at = bytes.indexOf(text); at >= 0; at = bytes.indexOf(text, at + 1)) times += 1;
  }
  return { times, files: files.length };
}

/** One call out to real companies, or a practice of it. Its table goes into the folder as table.json, without a word of the call. */
async function runReal({ name, folder, built, real, practice, most = MOST_USD }) {
  const companies = real.split(',');
  const strange = companies.filter((one) => !Object.hasOwn(COMPANIES, one));
  if (strange.length || Object.keys(COMPANIES).some((one) => !companies.includes(one))) throw new Error(`--real is ${Object.keys(COMPANIES).join()}: one ear is not a whole call, and nobody else is let through`);
  const keys = keysOf(companies, practice);
  const most_usd = Number(most);
  if (!(most_usd > 0 && most_usd <= 2)) throw new Error('--most-usd is more than 0 and at most 2 for one call');
  if (practice ? !CALLS.includes(name) : !existsSync(join(name, 'call.json'))) throw new Error(practice ? `a practice plays one of ${CALLS.join(', ')}` : 'say with --call the folder of one call that "voices" wrote');
  process.env.MADAD_RULES ??= await rulesOfThisBuild();
  await count([]); // before any money is spent: without the bench there would be no table
  const call = practice ? readCall(name) : readFolder(name);
  const place = join(folder ? resolve(folder) : mkdtempSync(join(tmpdir(), 'madad-real-call-')), `${call.name}-${new Date().toISOString().replace(/[:.]/g, '-')}`);
  if (!built) await build();
  mkdirSync(place, { recursive: true });
  const machine = new Machine(place, call, { keys, most_usd, practice });
  running.add(machine);
  try {
    await machine.start();
    const { report, messages: bytes } = await machine.play();
    await machine.stopRelay();
    const server = await machine.look();
    const { checks, rows, numbers } = await realChecks({ call, bytes, report, server, folder: place, secrets: machine.secrets, asked: machine.way.asked });
    writeFileSync(join(place, 'table.json'), JSON.stringify({ call: call.name, practice: Boolean(practice), numbers, rows, checks: checks.map(({ name: what, state }) => ({ what, state })) }, null, 1));
    writeFileSync(join(place, 'asked.json'), JSON.stringify(machine.way.asked));
    const { times, files } = timesIn(place, machine.way.secrets());
    checks.push({ name: 'no real key in any file of the run', state: times ? 'wrong' : 'ok', says: `${times} times in ${files} files` });
    console.log([
      `\n=== ${call.name}${practice ? ', a practice with pretend companies' : `, out to ${companies.join(' and ')}`}: ${call.title}`, `${call.lines.length} lines, ${(call.duration_ms / 1000).toFixed(0)} s, in ${place}`, '',
      realTable(rows), '', table([['', 'what', 'says'], ...checks.map((check) => [check.state, check.name, check.says])]), '',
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
  for (const name of names === CALLS.join() ? REAL_CALLS : names.split(',')) {
    const { lines, duration_ms } = await speak(name, join(resolve(folder), name), engines);
    console.log(`${name}: ${lines.length} lines, ${(duration_ms / 1000).toFixed(0)} s`);
  }
}

const { positionals, values } = parseArgs({
  allowPositionals: true,
  options: {
    call: { type: 'string', default: CALLS.join() }, fault: { type: 'string', default: 'none' }, folder: { type: 'string' }, built: { type: 'boolean', default: false },
    real: { type: 'string' }, practice: { type: 'boolean', default: false }, 'most-usd': { type: 'string' }, voices: { type: 'string' },
  },
});
if (positionals.join() === 'run') process.exitCode = await run(values);
else if (positionals.join() === 'voices') await voices(values);
else if (positionals.join() === 'build') await build();
else {
  console.error(USAGE);
  process.exitCode = 2;
}
