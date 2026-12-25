// Facts that came out of old calls and papers, beside the answers written by hand: right, wrong, missed.
//   node tools/madad-facts/count.mjs <answers folder> <results.json> [--list]
//
// The answers folder has open/ and locked/, one file for each call or paper. The results are one object: the id of the call or paper => its facts, with
// the columns of a fact (kind, value, status, segment_index or line_ref and page, quote, answer). Of the locked part only numbers are printed.
//
// Right: the same place, kind and value, and a yes only where there is one. Wrong: another value or kind, a yes nobody gave, a trap, or something no
// answer knows. Missed: nothing came. An answer that came with a wrong value is wrong, not missed as well. Wrong and missed are never one number.

import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

const PARTS = ['open', 'locked'];
const FALSE_YES = new Set(['yes_but', 'inshallah', 'echo', 'late_yes', 'other_yes', 'no_answer']);
/** Kinds whose words are the fact: a day or a number in them may be left out. */
const WORDS = new Set(['person', 'place', 'promise', 'condition', 'other']);
const MONEY = { riyal: ['SAR', 'QAR'], dirham: ['AED'], dinar: ['KWD', 'BHD'], rupee: ['PKR'], dollar: ['USD'], pound: ['GBP'] };
const LENGTHS = { minute: ['time', 1], hour: ['time', 60], day: ['time', 1440], week: ['time', 10080], month: ['months', 1], year: ['months', 12], installment: ['installment', 1] };

// ---- Reading the two sides ------------------------------------------------------------------------------------------

export function readAnswers(folder) {
  return PARTS.flatMap((part) => {
    let names = [];
    try { names = readdirSync(join(folder, part)); } catch { return []; }

    return names.filter((name) => name.endsWith('.json')).sort().map((name) => ({ part, ...JSON.parse(readFileSync(join(folder, part, name), 'utf8')) }));
  });
}

/** Letters and digits as they mean the same: models and pages write ي and ی, ١٠٠ and 100, 1,800 and 1800. */
export const fold = (text) => String(text ?? '').normalize('NFKC').toLowerCase()
  .replace(/[\u064b-\u065f\u0670\u0640\u200b-\u200f\u202a-\u202e\u2066-\u2069]/gu, '')
  .replace(/[ىی]/gu, 'ي').replace(/ک/gu, 'ك').replace(/[ہھ]/gu, 'ه').replace(/[أإآ]/gu, 'ا')
  .replace(/[\u0660-\u0669]/gu, (d) => d.charCodeAt(0) - 0x660).replace(/[\u06f0-\u06f9]/gu, (d) => d.charCodeAt(0) - 0x6f0)
  .replace(/(?<=\d)[,٬](?=\d)/gu, '').replace(/[\s.,،۔؟?!:;"'()]+/gu, ' ').trim();

// ---- The same value, the same place ---------------------------------------------------------------------------------

const near = (a, b) => Math.abs(Number(a) - Number(b)) < 0.005;

function sameMoney(unit, other, currency) {
  if (unit === other) return true;
  const isOf = (word, code) => MONEY[word]?.includes(code);
  if (unit && other) return isOf(unit, other) || isOf(other, unit);

  return (unit ?? other) === currency || isOf(unit ?? other, currency);
}

export function sameValue(right, came, currency) {
  if (!right || !came) return !right && !came;
  const [a, b] = [right, came];
  const both = [a.kind, b.kind].sort().join(' ');
  // What is said about a value and left out is no other value; "a month" is one.
  if ((a.per ?? null) !== (b.per ?? null) && a.per) return false;
  if (a.tax && b.tax && a.tax !== b.tax) return false;
  if (a.time !== undefined && b.time !== undefined && !near((a.time - b.time) % 720, 0)) return false;
  if (both === 'amount amount') return near(a.value, b.value) && sameMoney(a.unit, b.unit, currency);
  if (both === 'amount number') return near(a.value, b.value) && sameMoney(a.unit ?? b.unit, undefined, currency);
  if (both === 'number percent') return near(a.value * (a.kind === 'number' ? 100 : 1), b.value * (b.kind === 'number' ? 100 : 1));
  if (a.kind !== b.kind) return false;
  if (a.kind === 'time') return near((a.value - b.value) % 720, 0);
  if (a.kind === 'duration') return LENGTHS[a.unit]?.[0] === LENGTHS[b.unit]?.[0] && near(a.value * LENGTHS[a.unit][1], b.value * LENGTHS[b.unit][1]);

  return typeof a.value === 'number' && typeof b.value === 'number' ? near(a.value, b.value) : String(a.value) === String(b.value);
}

/** Whether a fact that came points at these words: the same line and words that overlap, or the same cell. */
function samePlace(source, place, came) {
  if (place.cell && came.line_ref === place.cell) return true;
  const line = source.lines[place.n - 1];
  const [mine, theirs] = [fold(place.quote), fold(came.quote)];
  const touch = theirs !== '' && (theirs.includes(mine) || mine.includes(theirs));
  if (source.source === 'document') {
    const isThere = came.line_ref === line.ref || (came.page ?? line.page) === line.page;

    return isThere && touch;
  }
  if (Number(came.segment_index) !== place.n - 1) return false;
  if (touch) return true;
  const [from, at] = [line.text.indexOf(came.quote), line.text.indexOf(place.quote)];

  return from >= 0 && at >= 0 && from < at + place.quote.length && at < from + came.quote.length;
}

/** In a table "per piece" stands in a cell of its own. */
const isOnlyPer = (answer, came) => Boolean(answer.cell && came.value && !came.value.per);
const isKind = (answer, came) => answer.kind === came.kind || (answer.kind_ok ?? []).includes(came.kind);
const placesOf = (answer) => [answer, ...(answer.again ?? [])];
/** Said twice with a yes each time: both lines of a yes are right. */
const isYesLine = (answer, index) => placesOf(answer).some((place) => place.yes && place.yes.n - 1 === Number(index));

function isRight(source, answer, came) {
  const value = !answer.value || (!came.value && WORDS.has(answer.kind)) || sameValue(answer.value, came.value, source.currency) || (isOnlyPer(answer, came) && sameValue({ ...answer.value, per: undefined }, came.value, source.currency));

  return value && isKind(answer, came) && placesOf(answer).some((place) => samePlace(source, place, came));
}

// ---- One call or paper ----------------------------------------------------------------------------------------------

/**
 * What became of every answer and of every fact that came.
 *
 * @returns {{answers: {answer: object, is: string, yes: string|null}[], came: {fact: object, is: string, why: string}[]}}
 */
export function compare(source, facts) {
  const state = new Map(source.facts.map((answer) => [answer, { is: 'missed', yes: answer.status === 'accepted' ? 'missed' : null }]));
  const came = facts.map((fact) => ({ fact, is: null, why: '' }));
  const set = (row, is, why = '') => Object.assign(row, { is, why });
  const left = () => came.filter((row) => row.is === null);
  const free = (row, test) => source.facts.find((answer) => state.get(answer).is === 'missed' && test(answer, row.fact));

  for (const row of left()) {
    const answer = free(row, (one, fact) => isRight(source, one, fact)) ?? source.facts.find((one) => isRight(source, one, row.fact));
    if (!answer) continue;
    const mine = state.get(answer);
    const isAgain = mine.is !== 'missed';
    if (row.fact.status === 'accepted' && answer.status !== 'accepted') {
      set(row, 'wrong', 'a yes nobody gave');
      if (!isAgain) mine.is = 'wrong';
    } else if (row.fact.status === 'accepted' && !isYesLine(answer, row.fact.answer?.segment_index)) {
      set(row, 'wrong', 'the yes stands in another line');
      if (!isAgain) mine.is = 'wrong';
      if (mine.yes === 'missed') mine.yes = 'wrong';
    } else {
      set(row, isAgain ? 'again' : 'right');
      if (!isAgain) mine.is = 'right';
      if (row.fact.status === 'accepted') mine.yes = 'right';
    }
  }
  for (const row of left()) {
    const trap = source.traps.find((one) => !FALSE_YES.has(one.reason) && samePlace(source, one, row.fact) && (one.value === null || sameValue(one.value, row.fact.value, source.currency)));
    if (trap) set(row, 'wrong', `trap: ${trap.reason}`);
  }
  for (const row of left()) {
    const answer = free(row, (one, fact) => isKind(one, fact) && placesOf(one).some((place) => samePlace(source, place, fact)))
      ?? free(row, (one, fact) => placesOf(one).some((place) => samePlace(source, place, fact)) && sameValue(one.value, fact.value, source.currency));
    if (!answer) continue;
    state.get(answer).is = 'wrong';
    const isPerGone = answer.value?.per && !row.fact.value?.per && sameValue({ ...answer.value, per: undefined }, row.fact.value, source.currency);
    set(row, 'wrong', !isKind(answer, row.fact) ? 'another kind' : isPerGone ? '"per" left out' : 'another value');
  }
  for (const row of left()) {
    const answer = row.fact.value && source.facts.find((one) => one.value && isKind(one, row.fact) && sameValue(one.value, row.fact.value, source.currency));
    if (!answer) { set(row, 'wrong', 'no answer knows it'); continue; }
    if (state.get(answer).is === 'missed') state.get(answer).is = 'elsewhere';
    set(row, 'elsewhere', 'the right value, at a line where it is only repeated');
  }

  return { answers: source.facts.filter((answer) => !answer.optional || state.get(answer).is === 'wrong').map((answer) => ({ answer, ...state.get(answer) })), came };
}

// ---- Counting -------------------------------------------------------------------------------------------------------

/** With so many looked at, the true share lies between these two (95 of 100 times). */
export function range(part, all) {
  if (all === 0) return [0, 1];
  const [z, p] = [1.96, part / all];
  const [middle, wide, whole] = [p + (z * z) / (2 * all), z * Math.sqrt((p * (1 - p) + (z * z) / (4 * all)) / all), 1 + (z * z) / all];

  return [Math.max(0, (middle - wide) / whole), Math.min(1, (middle + wide) / whole)];
}

const language = (source) => (source.language.includes('-') ? 'mixed' : source.language);
const empty = () => ({ answers: 0, right: 0, wrongAnswers: 0, missed: 0, elsewhere: 0, came: 0, wrong: 0, yes: 0, yesRight: 0, falseYes: 0 });

/** @returns {{groups: Map<string, object>, locked: object, list: string[], reasons: Map<string, number>}} */
export function count(sources, results) {
  const groups = new Map();
  const [locked, list, reasons] = [empty(), [], new Map()];
  const group = (name) => groups.get(name) ?? groups.set(name, empty()).get(name);
  for (const source of sources) {
    const isLocked = source.part === 'locked';
    const { answers, came } = compare(source, results[source.id] ?? []);
    const into = (kind) => (isLocked ? [locked] : [group('all'), group(`language ${language(source)}`), group(`recording ${source.recording}`), group(`kind ${kind}`)]);
    for (const { answer, is, yes } of answers) {
      for (const sum of into(answer.kind)) {
        sum.answers += 1;
        sum[{ right: 'right', wrong: 'wrongAnswers', missed: 'missed', elsewhere: 'elsewhere' }[is]] += 1;
        if (yes) sum.yes += 1;
        if (yes === 'right') sum.yesRight += 1;
      }
      if (!isLocked && is === 'missed') list.push(`${source.id} ${answer.id} line ${answer.n}: missed (${answer.kind})`);
    }
    for (const { fact, is, why } of came) {
      for (const sum of into(fact.kind)) {
        if (is !== 'again') sum.came += 1;
        if (is === 'wrong') sum.wrong += 1;
        if (is === 'wrong' && why.includes('yes')) sum.falseYes += 1;
      }
      if (is === 'wrong' && !isLocked) {
        reasons.set(why, (reasons.get(why) ?? 0) + 1);
        list.push(`${source.id} line ${fact.line_ref ?? Number(fact.segment_index) + 1}: wrong, ${why} (${fact.kind})`);
      }
    }
  }

  return { groups, locked, list, reasons };
}

const share = (part, all) => {
  if (all === 0) return '-';
  const [low, high] = range(part, all).map((p) => Math.round(p * 100));

  return `${part} of ${all} = ${Math.round((part / all) * 1000) / 10}% (${low} to ${high})`;
};

export function print({ groups, locked, reasons }) {
  const row = (name, s) => `${name.padEnd(24)} right ${share(s.right, s.answers).padEnd(32)} missed ${String(s.missed).padEnd(4)} wrong ${share(s.wrong, s.came).padEnd(30)} yes ${s.yesRight} of ${s.yes}, false ${s.falseYes}${s.elsewhere ? `, at another line ${s.elsewhere}` : ''}`;
  const order = (name) => ['all', 'language', 'recording', 'kind'].indexOf(name.split(' ')[0]);
  const lines = ['open part'];
  for (const [name, s] of [...groups].sort(([a], [b]) => order(a) - order(b) || a.localeCompare(b))) lines.push(row(name, s));
  if (reasons.size) lines.push(`why wrong: ${[...reasons].sort((a, b) => b[1] - a[1]).map(([why, n]) => `${why} ${n}`).join(', ')}`);
  if (locked.answers) lines.push(`locked half: ${locked.right} of ${locked.answers} right, ${locked.missed} missed, ${locked.wrong} wrong of ${locked.came}, yes ${locked.yesRight} of ${locked.yes}, false ${locked.falseYes}`);

  return lines.join('\n');
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const [folder, results] = process.argv.slice(2).filter((arg) => !arg.startsWith('--'));
  if (!folder || !results) { console.error('count.mjs <answers folder> <results.json> [--list]'); process.exit(2); }
  const done = count(readAnswers(folder), JSON.parse(readFileSync(results, 'utf8')));
  if (process.argv.includes('--list')) console.log(`${done.list.join('\n')}\n`);
  console.log(print(done));
}
