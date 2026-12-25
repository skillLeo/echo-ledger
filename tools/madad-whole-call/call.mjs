// A call as calls/*.json writes it down, made into two tapes and the answers of the pretend companies.
//
// No voice is needed. A line is a tone, and its loudness says which line it is: line 3 is 3000 at its loudest. The live
// engine gets the sound as it is, so it finds its answer by the loudness. An engine that hears a line again gets it out of
// Opus, a little louder or quieter, so it finds its answer by the length of the clip: no two lines are as long.

import { readFileSync } from 'node:fs';

export const RATE = 16_000;
/** One wave of the tone is 32 samples, and every one of them has a sample at its very top. */
const WAVE = 32;
const LOUDER_BY = 1000;
/** What the relay puts around a line, on both sides together (services/assist-relay, `BEFORE_MS` and `AFTER_MS`). */
const AROUND_MS = 600;
/** Two lines differ by more than this, and what a clip is longer or shorter than its line stays below. */
const LENGTHS_APART_MS = 60;
/** A doubt is listened to again with more of the call around it: up to 3.6 s, and at least this much (the sound after a line
 * is there as soon as the first answer is). */
const AROUND_A_DOUBT_MS = 1_800;

const HERE = new URL('./calls/', import.meta.url);

/** The call, each line with its number, its loudness and its place. */
export function readCall(name) {
  const call = JSON.parse(readFileSync(new URL(`${name}.json`, HERE), 'utf8'));
  let at = call.starts_ms;
  call.name = name;
  call.lines = call.lines.map((line, i) => {
    const start_ms = at;
    at += line.ms + call.pause_ms;
    return { ...line, n: i + 1, loudness: (i + 1) * LOUDER_BY, start_ms, end_ms: start_ms + line.ms };
  });
  call.duration_ms = at - call.pause_ms + call.ends_ms;
  const lengths = call.lines.map((line) => line.ms).sort((a, b) => a - b);
  if (lengths.some((ms, i) => i && ms - lengths[i - 1] <= LENGTHS_APART_MS)) throw new Error(`${name}: two lines are as long as each other`);
  const doubts = call.lines.filter((line) => line.again);
  if (doubts.length > 1 || doubts.some((line) => line.ms + AROUND_A_DOUBT_MS <= lengths.at(-1) + AROUND_MS)) throw new Error(`${name}: at most one line is heard differently, and with more sound around it it is the longest of all`);
  if (call.lines.some((line) => line.ms % 10 || line.loudness > 16_000)) throw new Error(`${name}: a line lasts whole 10 ms, and there are at most 16 of them`);
  return call;
}

/** The sound of one side: 16-bit samples, the other side's lines are silence. */
export function tapeOf(call, side) {
  const tape = new Int16Array((call.duration_ms * RATE) / 1000);
  for (const line of call.lines.filter((one) => one.side === side)) {
    const from = (line.start_ms * RATE) / 1000;
    for (let i = 0; i < (line.ms * RATE) / 1000; i++) tape[from + i] = Math.round(line.loudness * Math.sin((2 * Math.PI * i) / WAVE));
  }
  return Buffer.from(tape.buffer);
}

/** What the pretend companies answer (tools/madad-pretend-engines/README.md, "The answers"). */
export function answersOf(call) {
  const live = call.lines.map(({ loudness, text, translated }) => ({ engine: 'soniox-live', clip: loudness, text, ...(translated && { translated }) }));
  const again = [...call.lines].sort((a, b) => b.ms - a.ms)
    .map((line) => ({ longer_than_ms: line.ms + AROUND_MS - LENGTHS_APART_MS / 2, text: line.again ?? line.text }));
  // Longer than every line with its usual sound around it: that is the doubt, and the engine stays with what it heard.
  const doubt = call.lines.filter((line) => line.again).map((line) => ({ longer_than_ms: line.ms + AROUND_A_DOUBT_MS, text: line.again }));
  return [...live, ...doubt, ...again];
}

/** The line a clip of an engine is, by its loudness; undefined when it is none of them. */
export function lineOf(call, loudest) {
  return call.lines.find((line) => Math.abs(loudest - line.loudness) < LOUDER_BY / 2);
}
