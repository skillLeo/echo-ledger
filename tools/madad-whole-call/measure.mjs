// What a call with real companies came to: how long each step took, which lines came once, and which words and numbers are
// right. The times are those of the call's clock, against the place of each line on its tape. Words and numbers are counted
// by the bench (words.py), so they mean the same as in its tables.

import { spawn } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { everyLineOf, everywhere, table, timesOf } from './checks.mjs';
import { SECOND_EARS } from './way-out.mjs';

/** The goals of card MD-01d in ms, and those of gate A for 95 of 100 lines, which are harder: a line may take longer when the second ear changed it. */
const GOAL = { first: 1_000, translated: 3_000 };
const GATE_A = { first: 800, settled: 2_000, changed: 3_000 };
/** A line and what came of it are said at the same time, at least for this part of the shorter one. */
const TOGETHER = 0.3;
const RED = ['checking', 'ask', 'unsure'];
/** What a user takes for right and is not, and what is gone without a word (tools/madad-bench/counting.py). */
const [UNWARNED, GONE] = [['wrong', 'never said'], ['lost', 'part lost']];
const SAID = ['right', 'marked', ...GONE, 'wrong'];

/** The key facts as our user would name them. Every other kind of the bench is a number: 4,500, 20%, two weeks. */
const KINDS = { 'prices and numbers': [], 'dates and times': ['date', 'time', 'day', 'weekday', 'month'], names: ['name'], 'a "not"': ['not'] };
const NAMED = Object.values(KINDS).flat();

/** The Python of the bench: counting needs nothing but its own library. */
const PYTHON = process.env.MADAD_PYTHON ?? 'python3';

const shared = (a, b) => Math.min(a.end_ms, b.end_ms) - Math.max(a.start_ms, b.start_ms);
const meet = (a, b) => shared(a, b) > TOGETHER * Math.min(a.end_ms - a.start_ms, b.end_ms - b.start_ms);

/** Lines of the script with the captions that came of them: one with one, or more when an ear cut a line or joined two. */
export function groupsOf(lines, rows) {
  const groups = lines.map((line) => ({ lines: [line], rows: [] }));
  const strange = [];
  for (const row of rows) {
    const mine = groups.filter((group) => group.lines.some((line) => line.side === row.line.side && meet(line, row.line)));
    if (!mine.length) {
      strange.push(row);
      continue;
    }
    const [first, ...others] = mine;
    first.rows.push(row);
    for (const other of others) {
      first.lines.push(...other.lines);
      first.rows.push(...other.rows);
      groups.splice(groups.indexOf(other), 1);
    }
  }
  return { groups, strange };
}

const bare = (text) => text.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
/** Captions of one group that say the same thing at the same time, or the same words one after another when they were said once. */
function twice({ lines, rows }) {
  const said = lines.map(({ text }) => bare(text));
  return rows.filter((row, i) => rows.slice(0, i).some((other) => {
    if (meet(row.line, other.line)) return true;
    const text = bare(row.line.shown.text);
    return text === bare(other.line.shown.text) && !said.some((one, k) => said.indexOf(one) !== k) && !said.some((one) => one.split(text).length > 2);
  })).length;
}

/** The middle one, and the one that 95 of 100 stay under. */
export function spread(values) {
  const sorted = values.filter(Number.isFinite).sort((a, b) => a - b);
  const at = (share) => sorted[Math.max(0, Math.ceil(share * sorted.length) - 1)];
  return { n: sorted.length, middle: at(0.5), most: at(0.95) };
}

/** What was said. A practice has lines that the first ear is made to hear wrong: there the call itself says which value is true. */
const truthOf = ({ text, again, red }) => (red?.value !== undefined && again ? again : text);

/**
 * What a line shows, and where it is red. A place that asks shows two spellings ("5,000 or 4,000?"), and it was said once: the
 * count gets the first one, red. With both of them it takes the second for words of the line and loses the number behind it.
 */
function shownOnce({ shown: { text }, facts = [] }) {
  const [red, parts] = [[], []];
  let [from, length] = [0, 0];
  const add = (part) => { parts.push(part); length += part.length; };
  const places = facts.filter(({ state, in_shown }) => RED.includes(state) && in_shown).sort((a, b) => a.in_shown[0] - b.in_shown[0]);
  for (const { state, in_shown: [start, end], readings } of places) {
    if (start < from) continue;
    add(text.slice(from, start));
    const at = length;
    add(state === 'ask' && readings?.length > 1 ? readings[0].text : text.slice(start, end));
    red.push([at, length]);
    from = end;
  }
  add(text.slice(from));
  return { text: parts.join(''), red };
}

/** One group as a row of the bench (without facts when the script has none: then the reader of the bench finds them): what was said, what stands there, and where it is red. */
function rowOf({ lines, rows }, call) {
  const [marked, texts] = [[], []];
  let at = 0;
  for (const { line } of rows) {
    const { text, red } = shownOnce(line);
    marked.push(...red.map(([start, end]) => [at + start, at + end]));
    texts.push(text);
    at += text.length + 1;
  }
  return { lang: call.sides[lines[0].side].speaks, truth: lines.map(truthOf).join(' '), facts: lines.every(({ facts }) => facts) ? lines.flatMap(({ facts }) => facts) : null, heard: texts.join(' '), marked };
}

/**
 * The program with the shared rules of this very commit (tools/madad-bench/rules.py), built the first time. The bench counts
 * with it, or a value that the app reads rightly and the bench's own older reader does not would stand in the table as lost.
 */
export function rulesOfThisBuild() {
  return new Promise((done, failed) => {
    const work = process.env.MADAD_BENCH_WORK ?? join(tmpdir(), 'madad-whole-call-bench');
    const program = spawn(PYTHON, [fileURLToPath(new URL('../madad-bench/rules.py', import.meta.url)), 'HEAD'], { stdio: ['ignore', 'pipe', 'inherit'], env: { ...process.env, MADAD_BENCH_WORK: work } });
    const out = [];
    program.stdout.on('data', (part) => out.push(part));
    program.once('error', failed).once('close', (code) => (code ? failed(new Error('the rules of this commit cannot be built for the count')) : done(Buffer.concat(out).toString('utf8').trim())));
  });
}

/** The bench's count of these rows; an empty list tells whether the bench can be asked at all. */
export function count(rows) {
  return new Promise((done, failed) => {
    const program = spawn(PYTHON, [fileURLToPath(new URL('words.py', import.meta.url))], { stdio: ['pipe', 'pipe', 'pipe'] });
    const [out, bad] = [[], []];
    program.stdout.on('data', (part) => out.push(part));
    program.stderr.on('data', (part) => bad.push(part));
    program.stdin.on('error', () => {});
    program.once('error', failed).once('close', (code) => {
      if (code) return failed(new Error(`the words cannot be counted: ${Buffer.concat(bad).toString('utf8').trim().split('\n').at(-1)}`));
      done(Buffer.concat(out).toString('utf8').split('\n').filter(Boolean).map((row) => JSON.parse(row)));
    });
    program.stdin.end(rows.map((row) => `${JSON.stringify(row)}\n`).join(''));
  });
}

/** Everything that is measured of a call, as numbers. */
export async function measure({ call, bytes, count: counted_by = count }) {
  const { rows } = timesOf(call, bytes);
  const there = rows.filter(({ line, count: came }) => line && !came['line.gone']);
  const { groups, strange } = groupsOf(call.lines, there);
  const heard = groups.filter((group) => group.rows.length);

  const [first, settled, changed, translated] = [[], [], [], []];
  let untranslated = 0;
  for (const group of heard) {
    const by_time = [...group.rows].sort((a, b) => a.line.start_ms - b.line.start_ms);
    first.push(Math.min(...by_time.map(({ words_at }) => words_at ?? Infinity)) - Math.min(...group.lines.map(({ start_ms }) => start_ms)));
    by_time.forEach((row, i) => {
      // A line that was cut in two ends where its ear says; the last part ends with the voice.
      const ended = i < by_time.length - 1 ? row.line.end_ms : Math.max(...group.lines.map(({ end_ms }) => end_ms));
      (row.changed ? changed : settled).push(row.settled_at - ended);
      if (row.line.side !== 'them') return;
      if (row.translated_at === undefined) untranslated += 1;
      else translated.push(row.translated_at - ended);
    });
  }

  const counted = await counted_by(groups.map((group) => rowOf(group, call)));
  const words = Object.fromEntries(['me', 'them'].map((side) => {
    const mine = counted.filter((_, i) => groups[i].lines[0].side === side);
    const all = mine.reduce((sum, one) => sum + one.words, 0);
    return [side, { all, wrong: mine.reduce((sum, one) => sum + one.wrong_words, 0) }];
  }));
  const facts = counted.flatMap((one, i) => one.facts.map(([kind, verdict]) => ({ kind, verdict, line: groups[i].lines[0].n })));
  const which = (verdicts) => facts.filter(({ verdict }) => verdicts.includes(verdict));

  const lasted = [];
  let still = 0;
  for (const { reds } of there) {
    reds.forEach(({ on, at }, i) => {
      if (!on) return;
      if (reds[i + 1]) lasted.push(reds[i + 1].at - at);
      else still += 1;
    });
  }
  return {
    lines: call.lines.length, captions: there.length,
    first: spread(first), settled: spread([...settled, ...changed]), as_heard: spread(settled), changed: spread(changed), translated: spread(translated), untranslated,
    lost: groups.filter((group) => !group.rows.length).map(({ lines: [line] }) => line.n),
    doubled: groups.filter((group) => twice(group)).map(({ lines: [line] }) => line.n), strange: strange.length,
    words, kinds: Object.fromEntries(Object.entries(KINDS).map(([name, kinds]) => {
      const mine = facts.filter(({ kind }) => (kinds.length ? kinds.includes(kind) : !NAMED.includes(kind)));
      const n = (verdicts) => mine.filter(({ verdict }) => verdicts.includes(verdict)).length;
      return [name, { said: n(SAID), right: n(['right']), marked: n(['marked']), wrong: n(UNWARNED), gone: n(GONE) }];
    })),
    facts: { said: which(SAID).length, right: which(['right']).length, marked: which(['marked']).length, wrong: which(UNWARNED), gone: which(GONE) },
    red: { ...spread(lasted), longest: lasted.length ? Math.max(...lasted) : undefined, still },
  };
}

const seconds = (ms) => (Number.isFinite(ms) ? (ms / 1000).toFixed(2) : '-');
const whole = (ms) => (Number.isFinite(ms) ? Math.round(ms).toLocaleString('en') : '-');
const cents = (usd) => (usd * 100).toFixed(2);
const places = (rows) => rows.map(({ kind, line }) => `${kind} in line ${line}`).join(', ');
const percent = ({ all, wrong }) => (all ? `${((100 * (all - wrong)) / all).toFixed(1)}% of ${all}` : '-');

/** The checks of a call with real companies, and its table: `{ checks, rows, numbers }`. */
export async function realChecks({ call, bytes, report, server, folder, secrets, asked }) {
  const numbers = await measure({ call, bytes });
  const { rows } = timesOf(call, bytes);
  const heard = [...new Set(rows.flatMap(({ line }) => [line?.heard?.text, line?.shown?.text, line?.translation?.text, line?.ear2?.text]).filter((text) => text?.includes(' ')))];
  const { checks, add, ledger } = everywhere({ call, bytes, report, server, folder, secrets, heard });
  const usd = Object.fromEntries(['live_captions', 'call_checks', 'call_translator'].map((name) => [name, ledger(name).reduce((sum, { cost_usd }) => sum + Number(cost_usd), 0)]));
  const said_no = asked.filter(({ status }) => status !== 101 && !(status >= 200 && status < 300));
  add('the companies answered', Object.entries(Object.groupBy(said_no, ({ route, status }) => `${route}: ${status}`)).map(([what, all]) => `${all.length} times ${what}`), `${asked.length} requests`);

  const { first, settled, as_heard, changed, translated, untranslated, lost, doubled, strange, words, kinds, facts, red } = numbers;
  // With two of them the first one is the second ear, and the other one hears only what is in doubt.
  const second = SECOND_EARS.find((name) => asked.some(({ company }) => company === name));
  const ear2 = spread(asked.filter(({ company, status }) => company === second && status === 200).map(({ ms }) => ms));
  // The models that translate every line, when the run let them through: what the app counted, and what the companies took.
  const [every, of_models] = [everyLineOf(readFileSync(join(folder, 'logs/app.txt'), 'utf8')), Object.entries(Object.groupBy(asked.filter(({ every_line }) => every_line), ({ model }) => model))];
  const by_model = of_models.map(([model, all]) => ({ model, asked: all.length, waited: spread(all.filter(({ status }) => status === 200).map(({ ms }) => ms)), usd: all.reduce((sum, one) => sum + one.usd, 0) }));
  const row = (what, value, more = '', goal = '', reached = undefined, gate = '') => ({ what, value, more, goal, reached, gate });
  const gate = (name, { n, most }) => (n ? `${GATE_A[name] / 1000} s: ${most <= GATE_A[name] ? 'reached' : 'NOT YET'}` : '-');
  const table_rows = [
    row('first grey word, ms', whole(first.middle), whole(first.most), whole(GOAL.first), first.most <= GOAL.first, gate('first', first)),
    row('settled line, ms', whole(settled.middle), whole(settled.most)),
    row('  one that stayed as it was', whole(as_heard.middle), whole(as_heard.most), '', undefined, gate('settled', as_heard)),
    row('  one that the second ear changed', whole(changed.middle), `${whole(changed.most)}, ${changed.n} of ${settled.n}`, '', undefined, gate('changed', changed)),
    row('settled translation, ms', whole(translated.middle), whole(translated.most), whole(GOAL.translated), translated.most <= GOAL.translated && !untranslated),
    row('their lines without a translation', untranslated),
    row('lines lost', lost.length, lost.join(', '), '0', !lost.length),
    row('lines doubled', doubled.length, doubled.join(', '), '0', !doubled.length),
    row('captions of nothing that was said', strange),
    row(`words right, ${call.sides.me.speaks} (our user)`, percent(words.me)),
    row(`words right, ${call.sides.them.speaks} (them)`, percent(words.them)),
    row('key facts right', `${facts.right} of ${facts.said}`, `${facts.marked} with a red line`),
    ...Object.entries(kinds).map(([name, one]) => row(`  ${name}`, `${one.right} of ${one.said}`, `${one.marked} with a red line, ${one.wrong} wrong without, ${one.gone} gone without`)),
    row('wrong facts without a red line', facts.wrong.length, places(facts.wrong), '0', !facts.wrong.length),
    row('facts gone without a red line', facts.gone.length, places(facts.gone)),
    row('a red line stays, s', seconds(red.middle), red.n ? `${seconds(red.most)}, ${seconds(red.longest)} the longest of ${red.n}` : ''),
    row('red lines still there at the end', red.still),
    row('second ear answers, ms', whole(ear2.middle), `${whole(ear2.most)}, ${ear2.n} clips`),
    ...(by_model.length ? [
      row('every line by a model', `${every?.taken} of ${every?.asked}`, `${every?.marked} more with a mark, ${every?.late} late, ${every?.refused} refused, ${every?.nobody} without an answer`),
      row('  the second model stood in', every?.stood_in, `${every?.after} came late and took the place of a mark`),
      ...by_model.flatMap(({ model, asked: lines, waited, usd: dollars }) => [
        row(`  ${model}, ms`, whole(waited.middle), `${whole(waited.most)}, ${waited.n} of ${lines} lines`),
        row(`  ${model}, US cents an hour`, cents((dollars * 3_600_000) / call.duration_ms), `${cents(dollars)} in this call`),
      ]),
    ] : []),
    row('cost, US cents', cents(usd.live_captions + usd.call_checks + usd.call_translator), `${cents(usd.live_captions)} live, ${cents(usd.call_translator)} translator, ${cents(usd.call_checks)} second ear and models`),
  ];
  return { checks, rows: table_rows, numbers: { ...numbers, ear2, usd, ...(by_model.length && { every_line: { ...every, by_model } }) } };
}

/** The table of one call; a time has the middle one, and the one that 95 of 100 stay under. */
export const realTable = (rows) => table([['', 'middle', '95 of 100, or more', 'goal', '', 'gate A'], ...rows.map(({ what, value, more, goal, reached, gate = '' }) => [what, value, more, goal, reached === undefined ? '' : reached ? 'reached' : 'NOT YET', gate].map(String))]);
