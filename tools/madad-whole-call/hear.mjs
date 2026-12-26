// What Soniox and AssemblyAI hear in single lines of a computer's voice, asked in the way the app and the relay ask them. It
// finds the line of the test call that is really hard to hear, before a whole call is played. Only through way-out.mjs.

import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { setTimeout as wait } from 'node:timers/promises';
import { RATE } from './call.mjs';
import { table } from './checks.mjs';
import { samplesOf } from './real.mjs';

/** Nobody else is asked here: Groq has too little of its day, and the models hear nothing. */
export const HEARS = ['soniox', 'assemblyai'];
/** As the app sends it (web/app/Stt/Drivers/SonioxDriver.php). */
const STREAM = { model: 'stt-rt-v6', audio_format: 'pcm_s16le', sample_rate: RATE, num_channels: 1, enable_endpoint_detection: true, language_hints: ['en'] };
const FRAME_MS = 50;
/** The silence of a call before and behind a line. */
const [BEFORE_MS, BEHIND_MS] = [500, 1_500];
/** The relay cuts a line with so much sound around it. */
const AROUND_MS = 300;
const LONGEST_WAIT_MS = 20_000;
/** Below it a word of the first ear is not sure (services/madad-core/src/settle.rs). */
const NOT_SURE = 0.8;

const NUMBERS = [[/\bfive thousand\b/g, '5000'], [/\bfifteen\b/g, '15'], [/\bfifty\b/g, '50'], [/(\d)\s*(?:%|per ?cent\b)/g, '$1%'], [/(\d),(?=\d{3}\b)/g, '$1']];
/** The numbers and the days of a line, as far as the test call says them. */
export function factsOf(text) {
  const plain = NUMBERS.reduce((so_far, [what, as]) => so_far.replace(what, as), text.toLowerCase());
  return plain.match(/\d+(?:\.\d+)?%?|\b(?:mon|tues|wednes|thurs|fri|satur|sun)day\b/g) ?? [];
}

/** The lines of a folder: lines.json with `[{ name, text }]`, and the sound of each as <name>.wav. */
export function readLines(folder, only) {
  const lines = JSON.parse(readFileSync(join(folder, 'lines.json'), 'utf8')).filter(({ name }) => !only || only.split(',').some((one) => name.startsWith(one)));
  if (!lines.length) throw new Error(`no line in ${folder}${only ? ` begins with ${only}` : ''}`);
  return lines.map(({ name, text }) => ({ name, text, samples: samplesOf(readFileSync(join(folder, `${name}.wav`)), name) }));
}

const bytesOf = (samples) => Buffer.from(samples.buffer, samples.byteOffset, samples.byteLength);

async function bySoniox(at, samples, { terms, longest_ms, opening }) {
  const lent = await fetch(`http://${at}/v1/auth/temporary-api-key`, { method: 'POST', headers: { authorization: 'Bearer pretend', 'content-type': 'application/json' }, body: JSON.stringify({ usage_type: 'transcribe_websocket', expires_in_seconds: 60, single_use: true }), signal: AbortSignal.timeout(longest_ms) });
  if (!lent.ok) throw new Error(String(lent.status));
  const socket = new WebSocket(`ws://${at}/transcribe-websocket`, { headers: { authorization: `Bearer ${(await lent.json()).api_key}` } });
  const tokens = [];
  let [is_whole, wrong] = [false];
  socket.onmessage = ({ data }) => {
    const said = JSON.parse(data);
    if (said.error_code) wrong = String(said.error_code);
    if (said.finished) is_whole = true;
    tokens.push(...(said.tokens ?? []).filter(({ is_final, text, translation_status }) => is_final && translation_status !== 'translation' && !/^<.*>$/.test(text)));
  };
  const closed = new Promise((done) => { socket.onclose = done; });
  const late = setTimeout(() => { wrong ??= 'too late'; socket.close(); }, longest_ms + (samples.length * 1000) / RATE);
  try {
    if (!await new Promise((done) => { [socket.onopen, socket.onerror] = [() => done(true), () => done(false)]; })) throw new Error('no connection');
    socket.send(JSON.stringify(opening ?? { ...STREAM, ...(terms.length && { context: { terms } }) }));
    const [frame, began] = [(RATE / 1000) * FRAME_MS, performance.now()];
    // As fast as it is said, for what comes too fast may be heard in another way.
    for (let n = 0; n * frame < samples.length && socket.readyState === WebSocket.OPEN; n++) {
      socket.send(bytesOf(samples.slice(n * frame, (n + 1) * frame)));
      await wait(Math.max(0, began + (n + 1) * FRAME_MS - performance.now()));
    }
    if (socket.readyState === WebSocket.OPEN) socket.send('');
    await closed;
  } finally {
    clearTimeout(late);
    socket.close();
  }
  if (wrong || !is_whole) throw new Error(wrong ?? 'it ended too early');
  return { text: tokens.map(({ text }) => text).join('').trim(), tokens };
}

async function byAssemblyAi(at, samples, { terms, longest_ms }) {
  const form = new FormData();
  form.append('config', new Blob([JSON.stringify({ language_codes: ['en'], timestamps: true, sample_rate: RATE, channels: 1, ...(terms.length && { keyterms_prompt: terms }) })], { type: 'application/json' }));
  form.append('audio', new Blob([bytesOf(samples)], { type: 'audio/pcm' }), 'clip.pcm');
  const answer = await fetch(`http://${at}/v1/transcribe`, { method: 'POST', headers: { authorization: 'pretend', 'x-aai-model': 'universal-3-6-pro' }, body: form, signal: AbortSignal.timeout(longest_ms) });
  if (!answer.ok) throw new Error(String(answer.status));
  const { text, words } = await answer.json();
  if (typeof text !== 'string') throw new Error('an answer without words');
  return { text: text.trim(), tokens: words ?? [] };
}

/** How sure it is of the number: its least sure piece of one, or of all when it wrote none. */
function heardOf({ text, tokens }) {
  const sure = (some) => some.map(({ confidence }) => confidence).filter(Number.isFinite);
  const [of_number, of_all] = [sure(tokens.filter((one) => /\d|fif/i.test(one.text))), sure(tokens)];
  const lowest = Math.min(...(of_number.length ? of_number : of_all));
  return { text, ...(Number.isFinite(lowest) && { sure: Number(lowest.toFixed(2)) }) };
}

/** What was heard from there on: the words of the line, without those that were said before it in the same stream. */
function onlyFrom(ms, { tokens }) {
  const of_line = tokens.filter(({ start_ms }) => start_ms >= ms - FRAME_MS);
  return { text: of_line.map(({ text }) => text).join('').trim(), tokens: of_line };
}

async function hearOne(at, { name, text, samples }, turn, asked) {
  const before_it = asked.before_it ?? new Int16Array((BEFORE_MS * RATE) / 1000);
  const before_ms = (before_it.length * 1000) / RATE;
  const whole = new Int16Array(before_it.length + samples.length + (BEHIND_MS * RATE) / 1000);
  whole.set(before_it);
  whole.set(samples, before_it.length);
  const no = (company) => (error) => ({ error: `${company}: ${error.name === 'TimeoutError' ? 'too late' : error.message}` });
  const first = await bySoniox(at, whole, asked).then(asked.before_it ? (heard) => onlyFrom(before_ms, heard) : (heard) => heard).catch(no('Soniox'));
  // The relay cuts the line where the first ear heard words.
  const times = (first.tokens ?? []).filter(({ start_ms, end_ms }) => Number.isFinite(start_ms) && Number.isFinite(end_ms));
  const from = times.length ? Math.min(...times.map(({ start_ms }) => start_ms)) : before_ms;
  const to = times.length ? Math.max(...times.map(({ end_ms }) => end_ms)) : before_ms + (samples.length * 1000) / RATE;
  const place = (ms) => Math.round((Math.max(0, ms) * RATE) / 1000);
  const second = await byAssemblyAi(at, whole.slice(place(from - AROUND_MS), place(to + AROUND_MS)), asked).catch(no('AssemblyAI'));
  const [soniox, assemblyai] = [first, second].map((one) => (one.error ? one : heardOf(one)));
  const facts = [text, soniox.text ?? '', assemblyai.text ?? ''].map(factsOf);
  const [said, one, two] = facts.map((some) => some.join());
  // A repeat answers a red line only when both heard a value there (services/madad-record/src/facts.rs, `answers`). A day is no
  // value for a number, and a day that only one of them heard stays red, whatever is said of the numbers.
  const [days_one, days_two] = [facts[1], facts[2]].map((some) => some.filter((fact) => fact.endsWith('day')).length);
  const differ = facts[1].length === facts[2].length && days_one === days_two ? 'they disagree' : 'only one heard it';
  const says = soniox.error || assemblyai.error ? 'no answer' : one !== two ? differ : one === said ? 'both right' : 'BOTH WRONG';
  return { name, turn, said: text, soniox, assemblyai, says };
}

/**
 * Every line `tries` times, a few at the same moment. A company that does not answer spoils its own row only. As in the call:
 * `before_it` is all sound of this side until the line, in the same stream, and `opening` the first message of the app. A line
 * alone may be heard in another way than in its call.
 */
export async function hearLines({ port, lines, tries = 2, terms = [], at_once = 4, longest_ms = LONGEST_WAIT_MS, before_it, opening }) {
  const waiting = lines.flatMap((line) => Array.from({ length: tries }, (_, i) => [line, i + 1]));
  const rows = new Array(waiting.length);
  let next = 0;
  await Promise.all(Array.from({ length: at_once }, async () => {
    for (let n = next++; n < waiting.length; n = next++) rows[n] = await hearOne(`127.0.0.1:${port}`, waiting[n][0], waiting[n][1], { terms, longest_ms, before_it, opening });
  }));
  return rows;
}

/** The lines that ended so in every try. With "they disagree" a line turns red; with "both right" it does not. */
export function everyTime(rows, says = 'they disagree') {
  return [...new Set(rows.map(({ name }) => name))].filter((name) => rows.every((row) => row.name !== name || row.says === says));
}

export function heardTable(rows) {
  const cell = ({ text, sure, error }) => (error ? `no answer: ${error}` : `${text || '(no words)'}${sure === undefined ? '' : ` (${sure.toFixed(2)})`}`);
  const unsure = ({ soniox, says }) => (says === 'both right' && soniox.sure < NOT_SURE ? ', but Soniox is not sure: that alone is no red line' : '');
  return table([['line', 'try', 'Soniox', 'AssemblyAI', ''], ...rows.map((row) => [row.name, String(row.turn), cell(row.soniox), cell(row.assemblyai), `${row.says}${unsure(row)}`])]);
}
