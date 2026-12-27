// The pretend call: a saved or a made call checked, played and read the way docs/MADAD_CONTRACT.md says, with no engine
// and no internet. README.md beside this file explains every command.

import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';
import { checkCall, RULES } from './check.mjs';
import { MADE, makeCall } from './make.mjs';
import { serve, toStream } from './play.mjs';
import { answer, readCall, Reader } from './state.mjs';

const here = dirname(fileURLToPath(import.meta.url));

const USAGE = `usage: node tools/madad-pretend-call/cli.mjs <command> <call> [options]
  check <call> [--strict]          says where the call breaks a rule of the contract
  play  <call> [--speed <n>|max]   sends it to standard output, at its own pace
  serve <call> [--speed <n>|max]   sends it to every reader that connects, as a web socket or an event stream
        [--port <port>]            0 or nothing takes any free port
        [--from <seq>]             play and serve: the call has already come to this message
        [--lines <n>]              play: at most the newest n lines of what came before
  state <call>                     what a reader knows at the end
  make  <call>                     writes the call itself to standard output
<call> is a file, - for standard input, or one of these names:
  ${savedCalls().join(', ')}
  ${Object.keys(MADE).join(', ')} (made anew each time; [--seed <n>] makes another one)`;

/** A mistake of the person who typed the command: said in one line, without a stack. */
class Mistake extends Error {}

/** The names of the calls in calls/. */
function savedCalls() {
  return readdirSync(join(here, 'calls')).filter((name) => name.endsWith('.jsonl')).map((name) => name.replace('.jsonl', '')).sort();
}

/** The bytes of a call: standard input, a file, a call that lives here, or one that is made now. */
function load(name, options) {
  if (name === '-') return readFileSync(0);
  if (existsSync(name)) return readFileSync(name);
  if (savedCalls().includes(name)) return readFileSync(join(here, 'calls', `${name}.jsonl`));
  if (Object.hasOwn(MADE, name)) return makeCall(name, { seed: whole(options, 'seed', 0) });
  throw new Mistake(`there is no file and no call named ${name}`);
}

/** The messages of a call, or a mistake when it is not one. */
function messagesOf(call) {
  try {
    return readCall(call);
  } catch (error) {
    throw new Mistake(`${error.message}: this is not a saved call`);
  }
}

/** A whole number from an option, not below `least`; undefined when the option is not there. */
function whole(options, name, least) {
  if (options[name] === undefined) return undefined;
  const number = Number(options[name]);
  if (!Number.isInteger(number) || number < least) throw new Mistake(`--${name} is a whole number from ${least}, not ${options[name]}`);
  return number;
}

function speedOf({ speed }) {
  const times = speed === 'max' ? Infinity : Number(speed);
  if (!(times > 0)) throw new Mistake(`--speed is a number above 0, or max, not ${speed}`);
  return times;
}

const COMMANDS = {
  check(call, { strict }) {
    const { messages, errors, notes } = checkCall(call, { strict });
    for (const { line, text } of notes) console.error(`note: ${line ? `line ${line}: ` : ''}${text}`);
    for (const { line, rule, text } of errors) console.error(`line ${line}: ${rule}: ${text}`);
    if (errors.length === 0) {
      console.log(`good: ${messages} messages`);
      return 0;
    }
    console.log(`refused: ${errors.length} mistakes in ${messages} messages`);
    for (const rule of new Set(errors.map((error) => error.rule))) console.log(`  ${rule}: ${RULES[rule]}`);
    return 1;
  },

  async play(call, options) {
    const [now, lines, speed] = [whole(options, 'from', 1), whole(options, 'lines', 0), speedOf(options)];
    await toStream(answer(messagesOf(call), { now, lines }), speed, process.stdout);
    return 0;
  },

  async serve(call, options) {
    const [messages, now, speed] = [messagesOf(call), whole(options, 'from', 1), speedOf(options)];
    const server = await serve({ messagesFor: (asked) => answer(messages, { now, ...asked }), speed, port: whole(options, 'port', 0) });
    const { address, port } = server.address();
    console.log(`ws://${address}:${port}/\nhttp://${address}:${port}/`);
    console.error('A web socket and an event stream, only for this computer. Stop with Ctrl-C.');
    return 0;
  },

  state(call) {
    const reader = new Reader();
    let lost = 0;
    for (const { seq, text } of messagesOf(call)) {
      if (reader.take(JSON.parse(text)) !== 'missing') continue;
      if (lost === 0) console.error(`something is missing between ${reader.last} and ${seq}: a reader asks for it again, here nobody answers`);
      lost += 1;
    }
    process.stdout.write(String(reader));
    return lost ? 1 : 0;
  },

  make(call) {
    process.stdout.write(call);
    return 0;
  },
};

/** Runs one command and gives its exit code: 0 for good, 1 for a refused call, 2 for a command it does not understand. */
export async function main(args) {
  const options = {
    speed: { type: 'string', default: '1' },
    from: { type: 'string' },
    lines: { type: 'string' },
    port: { type: 'string' },
    seed: { type: 'string' },
    strict: { type: 'boolean', default: false },
  };
  try {
    const { values, positionals } = parseArgs({ args, options, allowPositionals: true });
    const [command, name] = positionals;
    if (!Object.hasOwn(COMMANDS, command ?? '') || !name || positionals.length > 2) throw new Mistake(USAGE);
    return await COMMANDS[command](load(name, values), values);
  } catch (error) {
    if (!(error instanceof Mistake) && !String(error.code).startsWith('ERR_PARSE_ARGS') && error.code !== 'EADDRINUSE') throw error;
    console.error(error.message);
    return 2;
  }
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  // A reader such as `head` that has seen enough is no error.
  process.stdout.on('error', (error) => process.exit(error.code === 'EPIPE' ? 0 : 1));
  process.exitCode = await main(process.argv.slice(2));
}
