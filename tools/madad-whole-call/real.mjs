// A call with voices: real/*.txt says who says what and when, a computer voice says it, and a folder holds the two sides.
// Everybody and every price in it is invented. The sound stands outside the repository.

import { spawn } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { basename, join, resolve } from 'node:path';
import { RATE } from './call.mjs';

const HERE = new URL('./real/', import.meta.url);
/** The calls that real/ writes down. */
export const REAL_CALLS = ['en-ur', 'en-ar', 'ar-ur'];

/** So loud is the loudest sample of every line: voices of two engines should not differ by their loudness. */
const PEAK = 16_000;
const ENDS_MS = 6_000;
const SIDES = ['me', 'them'];

const cells = (line) => line.split('|').map((cell) => cell.trim());

/**
 * What counts in a line, as the readers of the numbers write it: [kind, value, unit, words]. "= words" says where it stands
 * in the line, for one that the reader of the bench does not find by itself, or that is said twice. A time that says its half
 * of the day has it as its unit, and twelve hours: "time 6:00 pm = six in the evening".
 */
function factOf(text) {
  const [fact, words = null] = text.split(' = ');
  const [kind, value, unit = null] = fact.split(' ');
  if (kind === 'not') return ['not', 'not', null, words];
  // As names.tsv of the bench calls it. Every name of these calls is told to the ears before the call.
  if (kind === 'name') return ['name', value, 'listed', words];
  if (kind === 'date') return [kind, value, null, words];
  if (kind === 'time') return [kind, value.split(':').reduce((hours, minutes) => Number(hours) * 60 + Number(minutes)), unit, words];
  const number = Number(value);
  if (!kind || !Number.isFinite(number)) throw new Error(`"${text}" is no fact`);
  return [kind, number, unit, words];
}

/** One file of real/: the sides with their voices, the names, and the lines without a time yet. */
export function scriptOf(name) {
  if (!REAL_CALLS.includes(name)) throw new Error(`there is no call ${name} with voices; there are ${REAL_CALLS.join(', ')}`);
  const rows = readFileSync(new URL(`${name}.txt`, HERE), 'utf8').split('\n').filter((row) => row && !row.startsWith('#'));
  const head = Object.fromEntries(rows.filter((row) => /^\w+: /.test(row)).map((row) => [row.split(':')[0], row.slice(row.indexOf(':') + 1).trim()]));
  const side = (text) => {
    const [speaks, reads, engine, voice, called] = text.split(' ');
    return { speaks, reads, ...(called && { name: called }), voice: { engine, voice } };
  };
  const names = cells(head.names).map((one, i) => {
    const [kind] = one.split(' ');
    return { id: `n-${i + 1}`, kind, forms: one.slice(kind.length).split(';').map((form) => form.trim()) };
  });
  const lines = rows.filter((row) => /^(me|them) \|/.test(row)).map((row, i) => {
    const [who, before, text, facts] = cells(row);
    return { n: i + 1, side: who, before_ms: Number(before), text, facts: facts ? facts.split(';').map((one) => factOf(one.trim())) : [] };
  });
  if (!lines.length || lines.some(({ before_ms, text }) => !Number.isInteger(before_ms) || !text)) throw new Error(`${name}: a line needs its silence and its words`);
  return { name, title: head.title, project: head.project, sides: { me: side(head.me), them: side(head.them) }, names, lines };
}

/** The samples of a WAV file with one channel of 16 bits at 16 kHz. */
export function samplesOf(bytes, what) {
  if (bytes.toString('latin1', 0, 4) !== 'RIFF' || bytes.toString('latin1', 8, 12) !== 'WAVE') throw new Error(`${what} is no WAV`);
  let format;
  for (let at = 12; at + 8 <= bytes.length;) {
    const [id, size] = [bytes.toString('latin1', at, at + 4), bytes.readUInt32LE(at + 4)];
    if (id === 'fmt ') format = [bytes.readUInt16LE(at + 10), bytes.readUInt32LE(at + 12), bytes.readUInt16LE(at + 22)];
    if (id === 'data') {
      if (format?.join() !== [1, RATE, 16].join()) throw new Error(`${what} is not one channel of 16 bits at ${RATE} Hz`);
      const data = bytes.subarray(at + 8, Math.min(at + 8 + size, bytes.length));
      return new Int16Array(Uint8Array.from(data.subarray(0, data.length & ~1)).buffer);
    }
    at += 8 + size + (size % 2);
  }
  throw new Error(`${what} has no sound`);
}

export function wavOf(samples) {
  const head = Buffer.alloc(44);
  head.write('RIFF', 0, 'latin1');
  head.writeUInt32LE(36 + samples.byteLength, 4);
  head.write('WAVEfmt ', 8, 'latin1');
  for (const [at, value] of [[16, 16], [24, RATE], [28, RATE * 2], [40, samples.byteLength]]) head.writeUInt32LE(value, at);
  for (const [at, value] of [[20, 1], [22, 1], [32, 2], [34, 16]]) head.writeUInt16LE(value, at);
  head.write('data', 36, 'latin1');
  return Buffer.concat([head, Buffer.from(samples.buffer, samples.byteOffset, samples.byteLength)]);
}

/** The two sides as one stream of samples each, every line with its place. `clips` holds the samples of each line. */
export function together(script, clips) {
  let at = 0;
  const lines = script.lines.map((line, i) => {
    const start_ms = Math.max(0, at + line.before_ms);
    const end_ms = start_ms + Math.ceil((clips[i].length * 1000) / RATE);
    at = Math.max(at, end_ms);
    return { ...line, start_ms, end_ms };
  });
  const duration_ms = Math.ceil((at + ENDS_MS) / 1000) * 1000;
  const tapes = Object.fromEntries(SIDES.map((side) => [side, new Int16Array((duration_ms * RATE) / 1000)]));
  lines.forEach((line, i) => {
    const loudest = clips[i].reduce((most, sample) => Math.max(most, Math.abs(sample)), 1);
    const [tape, from] = [tapes[line.side], (line.start_ms * RATE) / 1000];
    clips[i].forEach((sample, k) => { tape[from + k] = Math.round((sample * PEAK) / loudest); });
  });
  return { call: { ...script, lines, duration_ms }, tapes };
}

/** Lets the voices say the call, and writes its folder. `voices` is the bench's voices.json: how each engine is started. */
export async function speak(name, folder, voices) {
  const script = scriptOf(name);
  const place = join(folder, 'lines');
  mkdirSync(place, { recursive: true });
  const jobs = script.lines.map((line) => {
    const { speaks, voice: { engine, voice } } = script.sides[line.side];
    return { engine, id: `${name}-${line.n}`, lang: speaks, voice, text: line.text, whole: true, out: join(resolve(place), `${String(line.n).padStart(2, '0')}-${line.side}.wav`) };
  });
  for (const engine of new Set(jobs.map((job) => job.engine))) {
    const command = voices[engine]?.cmd;
    if (!command) throw new Error(`the voices do not say how ${engine} is started`);
    const mine = jobs.filter((job) => job.engine === engine && !existsSync(job.out));
    if (mine.length) await say(command, mine);
  }
  const { call, tapes } = together(script, jobs.map(({ out }) => samplesOf(readFileSync(out), basename(out))));
  for (const side of SIDES) writeFileSync(join(folder, `${side}.wav`), wavOf(tapes[side]));
  writeFileSync(join(folder, 'call.json'), JSON.stringify(call, null, 1));
  return call;
}

function say([command, ...args], jobs) {
  return new Promise((done, failed) => {
    const program = spawn(command, args, { stdio: ['pipe', 'ignore', 'inherit'] });
    program.once('error', failed).once('exit', (code) => (code ? failed(new Error(`the voice stopped with ${code}`)) : done()));
    program.stdin.end(jobs.map(({ engine, ...job }) => `${JSON.stringify(job)}\n`).join(''));
  });
}

/** A folder that `speak` wrote: the call, and its two sides as the app gets them. */
export function readFolder(folder) {
  const call = JSON.parse(readFileSync(join(folder, 'call.json'), 'utf8'));
  const tapes = Object.fromEntries(SIDES.map((side) => {
    const samples = samplesOf(readFileSync(join(folder, `${side}.wav`)), `${side}.wav`);
    if (samples.length !== (call.duration_ms * RATE) / 1000) throw new Error(`${side}.wav is not as long as its call`);
    return [side, Buffer.from(samples.buffer)];
  }));
  // In a call with voices our user presses nothing.
  return { ...call, commands: call.commands ?? [], tapes };
}
