// A whole captioned call on this machine, from two sides of sound to the messages of the call window. The server, the relay
// and the app's core are the real ones; what only pretends stands under every table (PRETENDS, below).

import { mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { parseArgs } from 'node:util';
import { readCall } from './call.mjs';
import { checksOf, MISSING, table, timeTable } from './checks.mjs';
import { build, Machine } from './machine.mjs';

const PRETENDS = [
  'Soniox, Groq and Microsoft: tools/madad-pretend-engines answers for them, and the sound is tones',
  'the key an engine sends: the relay gets one from the server, but its test door sends a made-up one of its own',
  'the app asking for its two live streams and its ticket: no code of the app does it yet',
  'the way between the record of the call and the relay: no code of the app does it yet',
  'a window: a file takes its messages',
];

const USAGE = `usage: node tools/madad-whole-call/cli.mjs <command> [--call ten-lines] [--folder <folder>] [--built]
  build      builds the two Rust programs, and plays nothing
  run        plays the call and says what came of it; exit code 0 when only what is known to be missing is missing
  --folder   where everything of the run stands (a new folder when left out)
  --built    the two Rust programs are built already`;

async function run({ call: name, folder, built }) {
  const call = readCall(name);
  const place = folder ? resolve(folder) : mkdtempSync(join(tmpdir(), 'madad-whole-call-'));
  mkdirSync(place, { recursive: true });
  if (!built) await build();
  const machine = new Machine(place, call);
  for (const signal of ['SIGINT', 'SIGTERM']) process.once(signal, () => machine.stop().finally(() => process.exit(130)));
  try {
    await machine.start();
    console.log(`${call.title}: ${call.lines.length} lines, ${(call.duration_ms / 1000).toFixed(0)} s, in ${place}`);
    const { report, messages: bytes } = await machine.play();
    await machine.stopRelay();
    const server = await machine.look();
    const { checks, times } = checksOf({ call, bytes, report, server, requests: machine.companies.requests(), folder: place, secrets: machine.secrets });
    writeFileSync(join(place, 'checks.json'), JSON.stringify(checks, null, 2));
    console.log(`\n${timeTable(times)}\n\n${table([['', 'what', 'says'], ...checks.map(({ name: what, state, says }) => [state, what, says])])}\n`);
    for (const { name: what } of checks.filter(({ state }) => state === 'missing')) console.log(`missing: ${what}: ${MISSING[what]}`);
    for (const one of PRETENDS) console.log(`only pretends: ${one}`);
    return checks.some(({ state }) => state === 'wrong') ? 1 : 0;
  } finally {
    await machine.stop();
  }
}

const { positionals, values } = parseArgs({
  allowPositionals: true,
  options: { call: { type: 'string', default: 'ten-lines' }, folder: { type: 'string' }, built: { type: 'boolean', default: false } },
});
if (positionals.join() === 'run') process.exitCode = await run(values);
else if (positionals.join() === 'build') await build();
else {
  console.error(USAGE);
  process.exitCode = 2;
}
