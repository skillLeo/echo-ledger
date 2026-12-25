// A whole captioned call on this machine, from two sides of sound to the messages of the call window. The server, the relay
// and the app's core are the real ones; what only pretends, and what is never played, stands under every table (PRETENDS and
// NOT_PLAYED, below).

import { mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { parseArgs } from 'node:util';
import { CALLS, readCall } from './call.mjs';
import { checksOf, MISSING, table, timeTable } from './checks.mjs';
import { earsAway, FAULTS } from './faults.mjs';
import { build, Machine } from './machine.mjs';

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

/** So many calls play side by side: each of them is quiet for most of its time. */
const AT_ONCE = 4;

const USAGE = `usage: node tools/madad-whole-call/cli.mjs <command> [--call ${CALLS.join()}] [--fault none] [--folder <folder>] [--built]
  build      builds the two Rust programs, and plays nothing
  run        plays the calls and says what came of them; exit code 0 when only what is known to be missing is missing
  --call     which of them, with a comma between (all when left out)
  --fault    what goes wrong in the call "${CALLS[0]}": ${Object.entries(FAULTS).map(([name, { says }]) => `${name}: ${says}`).join('\n             ')}
             more than one with a comma between them, or "all": they are played at the same time
  --folder   where everything of the run stands (a new folder when left out)
  --built    the two Rust programs are built already`;

const running = new Set();
for (const signal of ['SIGINT', 'SIGTERM']) process.once(signal, () => Promise.all([...running].map((machine) => machine.stop())).finally(() => process.exit(130)));

async function run({ call: names, fault, folder, built }) {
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

const { positionals, values } = parseArgs({
  allowPositionals: true,
  options: { call: { type: 'string', default: CALLS.join() }, fault: { type: 'string', default: 'none' }, folder: { type: 'string' }, built: { type: 'boolean', default: false } },
});
if (positionals.join() === 'run') process.exitCode = await run(values);
else if (positionals.join() === 'build') await build();
else {
  console.error(USAGE);
  process.exitCode = 2;
}
