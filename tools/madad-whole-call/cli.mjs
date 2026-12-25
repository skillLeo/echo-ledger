// A whole captioned call on this machine, from two sides of sound to the messages of the call window. The server, the relay
// and the app's core are the real ones; what only pretends stands under every table (PRETENDS, below).
// and the app's core are the real ones; what only pretends, and what is
// never played, stands under every table (PRETENDS and NOT_PLAYED, below).

import { mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { parseArgs } from 'node:util';
import { readCall } from './call.mjs';
import { checksOf, MISSING, table, timeTable } from './checks.mjs';
import { FAULTS } from './faults.mjs';
import { build, Machine } from './machine.mjs';

const PRETENDS = [
  'Soniox, Groq and Microsoft: tools/madad-pretend-engines answers for them, and the sound is tones',
  'that all is done at Groq that our side still has to do there, with a paid plan (tools/madad-whole-call/server/start.php)',
  'the key an engine sends: the relay gets one from the server, but its test door sends a made-up one of its own',
  'the app asking for its two live streams, and telling the names of the call: its own code needs a window',
  'a window: a file takes its messages',
];

/** Parts of a call that this one never comes to: "ok" above says nothing about them. */
const NOT_PLAYED = [
  'the checks against a person\'s file, and what both sides agreed: the server of this call has no checking model open, so its ticket gives no right to them',
  'a page of the website that follows the call',
];

/** So many calls play side by side: each of them is quiet for most of its time. */
const AT_ONCE = 4;

const USAGE = `usage: node tools/madad-whole-call/cli.mjs <command> [--call ten-lines] [--fault none] [--folder <folder>] [--built]
  build      builds the two Rust programs, and plays nothing
  run        plays the call and says what came of it; exit code 0 when only what is known to be missing is missing
  --fault    what goes wrong in the call: ${Object.entries(FAULTS).map(([name, { says }]) => `${name}: ${says}`).join('\n             ')}
             more than one with a comma between them, or "all": they are played at the same time
  --folder   where everything of the run stands (a new folder when left out)
  --built    the two Rust programs are built already`;

const running = new Set();
for (const signal of ['SIGINT', 'SIGTERM']) process.once(signal, () => Promise.all([...running].map((machine) => machine.stop())).finally(() => process.exit(130)));

async function run({ call: name, fault, folder, built }) {
  const faults = fault === 'all' ? Object.keys(FAULTS) : fault.split(',');
  const unknown = faults.filter((one) => !Object.hasOwn(FAULTS, one));
  if (unknown.length) throw new Error(`there is no fault ${unknown.join(', ')}; there are ${Object.keys(FAULTS).join(', ')}`);
  const place = folder ? resolve(folder) : mkdtempSync(join(tmpdir(), 'madad-whole-call-'));
  if (!built) await build();
  const waiting = [...faults];
  const wrong = [];
  const player = async () => {
    for (let one = waiting.shift(); one; one = waiting.shift()) {
      const is_wrong = await play(readCall(name), one, join(place, one)).catch((error) => { console.log(`\n=== ${one}\nwrong: it did not come to its end: ${error.message}`); return true; });
      if (is_wrong) wrong.push(one);
    }
  };
  await Promise.all(Array.from({ length: AT_ONCE }, player));
  for (const one of PRETENDS) console.log(`only pretends: ${one}`);
  for (const one of NOT_PLAYED) console.log(`not played: ${one}`);
  console.log(`\n${table([['call', 'says'], ...faults.map((one) => [one, wrong.includes(one) ? 'wrong' : 'ok'])])}`);
  return wrong.length ? 1 : 0;
}

/** One call, with one thing that goes wrong in it. Says whether anything of it is wrong that should not be. */
async function play(call, fault, place) {
  mkdirSync(place, { recursive: true });
  const machine = new Machine(place, call);
  running.add(machine);
  try {
    await machine.start();
    const { happens: events, mutes, says } = FAULTS[fault];
    const { report, messages: bytes } = await machine.play({ events, mutes });
    await machine.stopRelay();
    const server = await machine.look();
    const { checks, times } = checksOf({ call, bytes, report, server, requests: machine.companies.requests(), folder: place, secrets: machine.secrets, fault: FAULTS[fault] });
    writeFileSync(join(place, 'checks.json'), JSON.stringify(checks, null, 2));
    // How long and how loud each clip was, and which engine got it: no word and no key.
    const clips = machine.companies.requests().map(({ engine, clip }) => ({ engine, ms: clip?.ms, loudest: clip?.loudest }));
    writeFileSync(join(place, 'clips.json'), JSON.stringify(clips));
    console.log([
      `\n=== ${fault}: ${says}`, `${call.title}: ${call.lines.length} lines, ${(call.duration_ms / 1000).toFixed(0)} s, in ${place}`,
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
  options: { call: { type: 'string', default: 'ten-lines' }, fault: { type: 'string', default: 'none' }, folder: { type: 'string' }, built: { type: 'boolean', default: false } },
});
if (positionals.join() === 'run') process.exitCode = await run(values);
else if (positionals.join() === 'build') await build();
else {
  console.error(USAGE);
  process.exitCode = 2;
}
