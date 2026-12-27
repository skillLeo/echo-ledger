// The sixty lines of services/madad-record/tests/six_ways/lines.txt, and then the twelve of places.txt, as three calls of computer voices: in each one
// both sides say all of them, in two languages, so that the three calls hold the six directions of a translation. Everybody in them is invented, nothing is played aloud.
//
//   node six_call.mjs <folder outside of the repository> <the bench's voices.json> [en-ar,en-ur,ar-ur]
//
// Each folder can be played by tools/madad-whole-call (run --real … --call <folder>/<name>), and six.py counts what came of it.
import { spawn } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { basename, join, resolve } from 'node:path';
import { samplesOf, together, wavOf } from '../../madad-whole-call/real.mjs';

const LINES = new URL('../../../services/madad-record/tests/six_ways/lines.txt', import.meta.url);
/** Name of a call: the language of them, and that of our user. */
const CALLS = ['en-ar', 'en-ur', 'ar-ur'];
const VOICES = { them: { en: ['supertonic', 'M3'], ar: ['supertonic', 'M4'] }, me: { ar: ['supertonic', 'F3'], ur: ['matcha', 'urdu-matcha-tts'] } };
/** What belongs to what: two prices, first and second, "not A but B", who gives and who takes. */
const PLACES = new URL('places.txt', LINES);
const WAITS_MS = [700, 1100, 900];

const kinds_of_the_bench = ['amount', 'number', 'percent', 'duration', 'date', 'time', 'weekday', 'name', 'not'];

/** A fact as the bench writes it: [kind, value, unit, words]. */
function factOf(text, place) {
  const [kind, both = '', unit = null] = text.split(' ');
  const right = both.split('|')[0];
  if (kind === 'not') return ['not', 'not', null, null];
  if (kind === 'name') return ['name', right, 'listed', place];
  if (kind === 'weekday') return [kind, right, null, null];
  if (kind === 'date') return [kind, `${right}-${unit}`, null, null];
  if (kind === 'time') return [kind, right.split(':').reduce((sum, part, i) => sum + Number(part) * (i ? 1 : 60), 0), null, null];
  return [kind === 'code' ? 'number' : kind, Number(right.replaceAll(/[,%]/g, '')), unit, null];
}

export function linesOf(text) {
  const all = [];
  for (const row of text.split('\n').filter((one) => one && !one.startsWith('#'))) {
    const head = /^\[(\d+)\] (.*)$/.exec(row);
    if (head) all.push({ id: head[1], facts: head[2].split('; ') });
    else all.at(-1)[row.slice(0, 2)] = row.slice(5);
  }
  return all;
}

/** The line as it is said, and its facts. */
export function said(line, lang) {
  const places = Object.fromEntries([...line[lang].matchAll(/\{(\d):([^|]*)\|/g)].map(([, n, words]) => [n, words]));
  const facts = line.facts.map((fact, i) => factOf(fact, places[i + 1])).filter(([kind]) => kinds_of_the_bench.includes(kind));
  return { text: line[lang].replaceAll(/\{\d:([^|]*)\|[^}]*\}/g, '$1').replaceAll('  ', ' '), facts };
}

/** The names a user would have written down: in names.tsv the others say "no", and the call does not know them. */
function namesOf(lines) {
  const rows = readFileSync(new URL('../names.tsv', import.meta.url), 'utf8').split('\n').filter((row) => row && !row.startsWith('#')).map((row) => row.split('\t'));
  const used = new Set(lines.flatMap(({ facts }) => facts).filter((fact) => fact.startsWith('name ')).map((fact) => fact.split(' ')[1].split('|')[0]));
  return rows.filter(([id, , listed]) => used.has(id) && listed === 'yes').map(([id, kind, , en, ar, ur]) => ({ id, kind, forms: [...new Set([en, ar, ur])] }));
}

export function scriptOf(name) {
  const [them, me] = name.split('-');
  const tables = [LINES, PLACES].map((file) => linesOf(readFileSync(file, 'utf8')));
  const one = (side, line, lang, i) => ({ side, id: line.id, before_ms: WAITS_MS[i % WAITS_MS.length], ...said(line, lang) });
  // Our user says each line half a table later than they do, so that nobody only repeats what was said just now.
  const both = (all) => all.flatMap((line, i) => [one('them', line, them, i), one('me', all[(i + all.length / 2) % all.length], me, i + 1)]);
  const lines = tables.flatMap(both).map((line, i) => ({ n: i + 1, ...line }));
  const side = (who, lang) => ({ speaks: lang, reads: lang, voice: { engine: VOICES[who][lang][0], voice: VOICES[who][lang][1] } });
  return { name: `six-${name}`, title: `Seventy-two lines, ${them} and ${me}`, project: 'Six directions', sides: { me: side('me', me), them: { ...side('them', them), name: 'Client' } }, names: namesOf(tables.flat()), lines, commands: [] };
}

function say([command, ...args], jobs) {
  return new Promise((done, failed) => {
    const program = spawn(command, args, { stdio: ['pipe', 'ignore', 'inherit'] });
    program.once('error', failed).once('exit', (code) => (code ? failed(new Error(`the voice stopped with ${code}`)) : done()));
    program.stdin.end(jobs.map((job) => `${JSON.stringify(job)}\n`).join(''));
  });
}

async function speak(name, folder, voices) {
  const script = scriptOf(name);
  const place = join(folder, script.name);
  mkdirSync(join(place, 'lines'), { recursive: true });
  const jobs = script.lines.map((line) => {
    const { speaks, voice: { engine, voice } } = script.sides[line.side];
    return { engine, job: { id: `${script.name}-${line.n}`, lang: speaks, voice, text: line.text, whole: true, out: join(resolve(place), 'lines', `${String(line.n).padStart(3, '0')}-${line.side}.wav`) } };
  });
  for (const engine of new Set(jobs.map((one) => one.engine))) {
    const mine = jobs.filter((one) => one.engine === engine && !existsSync(one.job.out)).map(({ job }) => job);
    if (mine.length) await say(voices[engine].cmd, mine);
  }
  const { call, tapes } = together(script, jobs.map(({ job }) => samplesOf(readFileSync(job.out), basename(job.out))));
  for (const side of ['me', 'them']) writeFileSync(join(place, `${side}.wav`), wavOf(tapes[side]));
  writeFileSync(join(place, 'call.json'), JSON.stringify(call, null, 1));
  console.log(`${script.name}: ${call.lines.length} lines, ${(call.duration_ms / 60_000).toFixed(1)} minutes, ${call.names.length} names on the list`);
}

if (process.argv[1]?.endsWith('six_call.mjs')) {
  const [folder, voices, names = CALLS.join()] = process.argv.slice(2);
  if (!folder || !voices) throw new Error('say where the sound goes, and where voices.json is');
  const engines = JSON.parse(readFileSync(voices, 'utf8'));
  for (const name of names.split(',')) await speak(name, resolve(folder), engines);
}
