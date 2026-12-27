// Facts that came out of old calls and papers, beside the answers written by hand: right, wrong, missed.
//   node tools/madad-facts/count.mjs <answers folder> <results.json> [--list]
//   What a text model read goes through table.mjs, which counts with this file.
//
// The answers folder has open/ and locked/, one file for each call or paper. The results are one object: the id of the call or paper => its facts, with
// the columns of a fact (topic, kind, value, status, segment_index or line_ref and page, quote, answer). Of the locked part only numbers are printed.
//
// Right: the same place, kind, value and topic, and a yes only where there is one. Wrong: another value, kind or topic, a yes nobody gave, a trap, or
// something no answer knows. Missed: nothing came. An answer that came with a wrong value is wrong, not missed as well. Wrong and missed are never one
// number.
//
// The value: every part that came has to stand in the answer. "a month", a tax or an hour that nobody said make another value. `value_ok` in an answer
// names the parts that are true in this call though the line does not say them: right when they come, not missed when they do not.
// Right, but counted once more in a line of its own, because somebody should look at it: a topic with a name the answers do not know, a day, a tax or a
// coin left out, a value beside words that have none. A coin left out is right because the money of the client's file fills it in.

import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

const PARTS = ['open', 'locked'];
const FALSE_YES = new Set(['yes_but', 'inshallah', 'echo', 'late_yes', 'other_yes', 'no_answer']);
/** Kinds whose words are the fact: a day or a number in them may be left out. */
const WORDS = new Set(['person', 'place', 'promise', 'condition', 'other']);
const MONEY = { riyal: ['SAR', 'QAR'], dirham: ['AED'], dinar: ['KWD', 'BHD'], rupee: ['PKR'], dollar: ['USD'], pound: ['GBP'] };
/** Parts beside the number, and the word for one that nobody said. */
const INVENTED = { per: 'a "per" nobody said', tax: 'a tax nobody said', time: 'an hour nobody said' };
const ANOTHER_THING = 'another thing';
const FEW_WORDS = 'too few of its words';
const LOOKS = ['topic to look at', 'the day left out', 'the coin left out', 'the tax left out', 'a value the answer does not have'];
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

/** @param {object|null} also what is true of the value too, though its line does not say it (`value_ok`) */
export function sameValue(right, came, currency, also = null) {
  if (!right || !came) return !right && !came;
  const [a, b] = [right, came];
  const both = [a.kind, b.kind].sort().join(' ');
  for (const part of Object.keys(INVENTED)) {
    const theirs = b[part] ?? null;
    // What is said about a value and left out is no other value; "a month" is one.
    if (theirs === null && part === 'per' && a.per) return false;
    if (theirs !== null && ![a[part], also?.[part]].some((mine) => (mine ?? null) !== null && (part === 'time' ? near((mine - theirs) % 720, 0) : mine === theirs))) return false;
  }
  if (both === 'amount amount') return near(a.value, b.value) && sameMoney(a.unit, b.unit, currency);
  if (both === 'amount number') return near(a.value, b.value) && sameMoney(a.unit ?? b.unit, undefined, currency);
  if (both === 'number percent') return near(a.value * (a.kind === 'number' ? 100 : 1), b.value * (b.kind === 'number' ? 100 : 1));
  if (a.kind !== b.kind) return false;
  if (a.kind === 'time') return near((a.value - b.value) % 720, 0);
  if (a.kind === 'duration') return LENGTHS[a.unit]?.[0] === LENGTHS[b.unit]?.[0] && near(a.value * LENGTHS[a.unit][1], b.value * LENGTHS[b.unit][1]);

  return typeof a.value === 'number' && typeof b.value === 'number' ? near(a.value, b.value) : String(a.value) === String(b.value);
}

/** Whether a fact that came points at these words: the same line and words that overlap, or the same cell. */
export function samePlace(source, place, came) {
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

/** At least half of the words of the answer's quote. One word of a promise does not say what was promised. */
function hasWords(place, came) {
  const [words, theirs] = [place.quote, came.quote].map((quote) => fold(quote).split(' '));
  const found = words.filter((word) => { const at = theirs.indexOf(word); if (at >= 0) theirs.splice(at, 1); return at >= 0; });

  return 2 * found.length >= words.length;
}

/** A name as it is looked up: "The gate" and "gate", "القفل" and "قفل". */
const nameOf = (topic) => fold(topic).replace(/(^| )(?:the|an?) (?=\S)/gu, '$1').replace(/(^| )ال(?=\S{2})/gu, '$1');

/**
 * Whether the topic that came is the answer's own (`topic_ok`: other ones that are right too), another one of this call, or a name nobody knows. A reader
 * who gives a topic more than one name (`topics`) is right with any of them.
 */
function topicOf(source, answer, came) {
  const names = [came.topic, ...(came.topics ?? [])].map(nameOf).filter(Boolean);
  const isCalled = (topic) => [topic, ...(source.topics[topic]?.names ?? [])].some((one) => names.includes(nameOf(one)));
  if ([answer.topic, ...(answer.topic_ok ?? [])].some(isCalled)) return 'own';

  return Object.keys(source.topics).some(isCalled) ? 'another' : 'unknown';
}

const isValueOf = (source, answer, came, without = {}) => sameValue({ ...answer.value, ...without }, came.value, source.currency, answer.value_ok);

/** Beside one answer: '' is right, a word says what is wrong with it, null is another place, kind or value. */
function beside(source, answer, came) {
  const places = isKind(answer, came) ? placesOf(answer).filter((place) => samePlace(source, place, came)) : [];
  if (places.length === 0) return null;
  const hasValue = Boolean(answer.value && came.value) && (isValueOf(source, answer, came) || (isOnlyPer(answer, came) && isValueOf(source, answer, came, { per: undefined })));
  // The sheet itself allows this fact as a promise or a condition too (`kind_ok`), and those have no value: their words are the fact.
  const isWords = answer.kind !== came.kind && WORDS.has(came.kind) && !came.value;
  if (answer.value && !hasValue && !isWords && (came.value || !WORDS.has(answer.kind))) return null;
  if (topicOf(source, answer, came) === 'another') return ANOTHER_THING;

  return hasValue || places.some((place) => hasWords(place, came)) ? '' : FEW_WORDS;
}

/** What somebody should look at in a fact that is right. */
function looksOf(source, answer, came) {
  const [mine, theirs] = [answer.value, came.value];
  const is = [topicOf(source, answer, came) === 'unknown', mine && !theirs, mine?.kind === 'amount' && mine.unit && theirs && !theirs.unit, mine?.tax && theirs && !theirs.tax, !mine && theirs];

  return LOOKS.filter((_, at) => is[at]);
}

/** Why a fact at the place of this answer is wrong. */
function whyNot(source, answer, came) {
  if (!isKind(answer, came)) return 'another kind';
  if (answer.value?.per && !came.value?.per && isValueOf(source, answer, came, { per: undefined })) return '"per" left out';
  const part = Object.keys(INVENTED).find((one) => came.value?.[one] !== undefined && answer.value && isValueOf(source, answer, { value: { ...came.value, [one]: undefined } }));

  return INVENTED[part] ?? 'another value';
}

/** A trap is known by its number: what somebody put on top of it does not make it another one. */
const isTrap = (trap, came, currency) => { const bare = (value) => value && { ...value, per: undefined, tax: undefined, time: undefined }; return trap.value === null || sameValue(bare(trap.value), bare(came.value), currency); };

// ---- One call or paper ----------------------------------------------------------------------------------------------

/**
 * What became of every answer and of every fact that came.
 *
 * @returns {{answers: {answer: object, is: string, yes: string|null}[], came: {fact: object, is: string, why: string, looks: string[]}[]}}
 */
export function compare(source, facts) {
  const state = new Map(source.facts.map((answer) => [answer, { is: 'missed', yes: answer.status === 'accepted' ? 'missed' : null }]));
  const came = facts.map((fact) => ({ fact, is: null, why: '', looks: [] }));
  const set = (row, is, why = '') => Object.assign(row, { is, why });
  const left = () => came.filter((row) => row.is === null);
  const free = (row, test) => source.facts.find((answer) => state.get(answer).is === 'missed' && test(answer, row.fact));

  for (const row of left()) {
    const isIt = (one, fact) => beside(source, one, fact) === '';
    const answer = free(row, isIt) ?? source.facts.find((one) => isIt(one, row.fact));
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
      if (!isAgain) { mine.is = 'right'; row.looks = looksOf(source, answer, row.fact); }
      if (row.fact.status === 'accepted') mine.yes = 'right';
    }
  }
  for (const row of left()) {
    const trap = source.traps.find((one) => !FALSE_YES.has(one.reason) && samePlace(source, one, row.fact) && isTrap(one, row.fact, source.currency));
    if (trap) set(row, 'wrong', `trap: ${trap.reason}`);
  }
  const isAt = (one, fact) => placesOf(one).some((place) => samePlace(source, place, fact));
  for (const row of left()) {
    const whys = source.facts.map((one) => beside(source, one, row.fact));
    const why = whys.includes(FEW_WORDS) ? FEW_WORDS : whys.find(Boolean);
    if (!why) continue;
    // The right number at another topic: when its own answer came already, it is the other topic's answer that is wrong.
    const answer = free(row, (one, fact) => beside(source, one, fact) === why) ?? free(row, (one, fact) => isKind(one, fact) && isAt(one, fact) && topicOf(source, one, fact) === 'own');
    if (answer) state.get(answer).is = 'wrong';
    set(row, 'wrong', why);
  }
  for (const row of left()) {
    const answer = free(row, (one, fact) => isKind(one, fact) && isAt(one, fact)) ?? free(row, (one, fact) => isAt(one, fact) && sameValue(one.value, fact.value, source.currency, one.value_ok));
    if (!answer) continue;
    state.get(answer).is = 'wrong';
    set(row, 'wrong', whyNot(source, answer, row.fact));
  }
  for (const row of left()) {
    const known = row.fact.value ? source.facts.filter((one) => one.value && isKind(one, row.fact) && isValueOf(source, one, row.fact)) : [];
    const answer = known.find((one) => topicOf(source, one, row.fact) !== 'another');
    if (!answer) { set(row, 'wrong', known.length ? ANOTHER_THING : 'no answer knows it'); continue; }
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

/** @returns {{groups: Map<string, object>, locked: object, list: string[], reasons: Map<string, number>, looks: Map<string, {open: number, locked: number}>}} */
export function count(sources, results) {
  // A wrong id would look like a call where nothing was found.
  const strangers = Object.keys(results).filter((id) => !sources.some((source) => source.id === id));
  if (strangers.length) throw new Error(`no answers for: ${strangers.join(', ')}`);
  const groups = new Map();
  const [locked, list, reasons] = [empty(), [], new Map()];
  const looks = new Map(LOOKS.map((what) => [what, { open: 0, locked: 0 }]));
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
    for (const { fact, is, why, looks: seen } of came) {
      for (const sum of into(fact.kind)) {
        if (is !== 'again') sum.came += 1;
        if (is === 'wrong') sum.wrong += 1;
        if (is === 'wrong' && why.includes('yes')) sum.falseYes += 1;
      }
      for (const what of seen) looks.get(what)[isLocked ? 'locked' : 'open'] += 1;
      if (isLocked) continue;
      const at = `${source.id} line ${fact.line_ref ?? Number(fact.segment_index) + 1}`;
      list.push(...seen.map((what) => `${at}: right, ${what} (${fact.kind})`));
      if (is === 'wrong') {
        reasons.set(why, (reasons.get(why) ?? 0) + 1);
        list.push(`${at}: wrong, ${why} (${fact.kind})`);
      }
    }
  }

  return { groups, locked, list, reasons, looks };
}

const share = (part, all) => {
  if (all === 0) return '-';
  const [low, high] = range(part, all).map((p) => Math.round(p * 100));

  return `${part} of ${all} = ${Math.round((part / all) * 1000) / 10}% (${low} to ${high})`;
};

export function print({ groups, locked, reasons, looks }) {
  const row = (name, s) => `${name.padEnd(24)} right ${share(s.right, s.answers).padEnd(32)} missed ${String(s.missed).padEnd(4)} wrong ${share(s.wrong, s.came).padEnd(30)} yes ${s.yesRight} of ${s.yes}, false ${s.falseYes}${s.elsewhere ? `, at another line ${s.elsewhere}` : ''}`;
  const order = (name) => ['all', 'language', 'recording', 'kind'].indexOf(name.split(' ')[0]);
  const lines = ['open part'];
  for (const [name, s] of [...groups].sort(([a], [b]) => order(a) - order(b) || a.localeCompare(b))) lines.push(row(name, s));
  if (reasons.size) lines.push(`why wrong: ${[...reasons].sort((a, b) => b[1] - a[1]).map(([why, n]) => `${why} ${n}`).join(', ')}`);
  for (const [what, n] of looks) lines.push(`${what}: ${n.open}${locked.answers ? `, locked half ${n.locked}` : ''}`);
  if (locked.answers) lines.push(`locked half: ${locked.right} of ${locked.answers} right, ${locked.missed} missed, ${locked.wrong} wrong of ${locked.came}, yes ${locked.yesRight} of ${locked.yes}, false ${locked.falseYes}`);

  return lines.join('\n');
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const [folder, results] = process.argv.slice(2).filter((arg) => !arg.startsWith('--'));
  if (!folder || !results) { console.error('count.mjs <answers folder> <results.json> [--list]'); process.exit(2); }
  let done;
  try { done = count(readAnswers(folder), JSON.parse(readFileSync(results, 'utf8'))); } catch (error) { console.error(`count.mjs: ${error.message}`); process.exit(2); }
  if (process.argv.includes('--list')) console.log(`${done.list.join('\n')}\n`);
  console.log(print(done));
}
