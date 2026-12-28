// What docs/MADAD_CONTRACT.md says about one line: about a record of it alone, and about the step from one record to the
// next. `refuse(rule, text)` is called for everything that breaks a rule; check.mjs lists the rules. The texts name ids,
// states, counts and places, never the words: what people said does not belong in a log (section 2, rule 7).

import { readFileSync } from 'node:fs';
import { isDeepStrictEqual } from 'node:util';
import { countSaid, inPieces, isLastPiece, isNumber, numbersIn, sameUnit, saysAnother, saysTheSame, saysTimeOrDate } from './numbers.mjs';

/** Of the states of its facts a line has the first one here (section 5). */
export const WORST_FIRST = ['ask', 'checking', 'unsure', 'not_checked', 'held', 'clear'];
/** Letters, marks and digits, and the signs that stand inside a word or a number: can't, twenty-five, 5,000, 3:30. */
const WORDS = /(?:[\p{L}\p{M}\p{N}\u200c\u200d]|(?<=\p{L}\p{M}*)['’-](?=\p{L})|(?<=\p{N})[.,:/٫٬](?=\p{N}))+/gu;
/** Arabic writes "and", "with", "for" and "the" in one piece with the next word, so a place covers them too. */
const ARABIC_START = /^[وفبلك]?(?:ال)?ـ?$/;

const NAMES = JSON.parse(readFileSync(new URL('../../services/madad-core/data/names.json', import.meta.url), 'utf8'));

/** Percent, months and years, which an engine writes in many ways in Urdu. */
const NUMBER_WORDS = new Set(['پرسنٹ', 'منتھس', 'ایئرز']);

/** A city as everybody writes it, and as an engine hears it: لاهور, لهور. */
const CITIES = Object.values(NAMES.as_heard).flat().map((row) => row.split(' '));

/** Letters that Urdu says alike: ط, ٹ and ت are one sound. */
const SOUNDS = new Map(['تٹط', 'دڈ', 'رڑ', 'سثص', 'زذضظج', 'کقك', 'نں', 'یيىےئ', 'اآأإٱع', 'وؤ'].flatMap((row) => [...row].map((letter) => [letter, row[0]])));
const soundOf = (word) => [...word.replace(/[ہهةۃ]$/u, 'ا')].filter((c) => !/[\p{M}ءہهةۃحھ]/u.test(c)).map((c) => SOUNDS.get(c) ?? c).join('').replace(/(.)\1+/gu, '$1');

const isLatin = (text) => /\p{Script=Latin}/u.test(text);
/** What stays of a name when only its sound counts: Hamad and Hammad, Usman and Osman are one, Hamad and Hamid too. */
const nameSound = (name) =>
  isLatin(name) ? name.toLowerCase().replace(/[^a-z]|[aeiouyhw]/g, '').replace(/(.)\1+/g, '$1') : soundOf(name.replace(/[^\p{L}\p{M}]/gu, '')).replace(/[اوی]/g, '');

/**
 * Whether a word is only written in its usual form, which the screen does wherever it stands: a word of numbers, and a name that everybody
 * knows (لاهور for لهور, عدنان for ادنان), also when no list has it.
 */
function isUsual(old, word) {
  const [[before, signs], [now, same]] = [old, word].map((one) => [one.replace(/[^\p{L}\p{M}]/gu, ''), one.replace(/[\p{L}\p{M}]/gu, '')]);
  if (signs !== same) return false;
  const isCity = ([name, ...heard]) => now.endsWith(name) && heard.some((one) => before === now.slice(0, -name.length) + one);
  return NUMBER_WORDS.has(now) || CITIES.some(isCity) || (NAMES.urdu_names.includes(now) && soundOf(before) === soundOf(now));
}

const MOST_UNITS = 2000;
const LONGEST_LINE_MS = 18_000;

/** Whether two values are one reading: 9,000 and 9,000 riyals are, 9,000 riyals and 9,000 dollars or 9 o'clock are not. */
export function same(a, b) {
  if (a.kind !== b.kind || !sameUnit(a.unit, b.unit)) return false;
  if (typeof (a.value ?? 0) !== 'object' || typeof (b.value ?? 0) !== 'object') return a.value === b.value;
  // The 15th and 15 January, 3:30 and 3:30 in the afternoon: only what both say has to be the same.
  return Object.keys(a.value).every((key) => !(key in b.value) || a.value[key] === b.value[key]);
}

/** The readings of a fact, each with its kind: its own, or the one of the fact. */
const readingsOf = ({ kind, readings }) => readings.map((reading) => ({ kind, ...reading }));

const overlap = (a, b) => a[0] < b[1] && b[0] < a[1];
const at = (text, [from, to]) => text.slice(from, to);
const written = (place) => `[${place.join(', ')}]`;

/** A test for one text: whether a place may start or end at `position` without cutting a word or a sign. */
function edges(text) {
  let words;
  return (position) => {
    if (position === 0 || position >= text.length) return true;
    words ??= [...text.matchAll(WORDS)].map((word) => [word.index, word.index + word[0].length]);
    const inSign = text[position - 1] === '\u200d' || /^[\p{M}\p{Emoji_Modifier}\u200d\udc00-\udfff]/u.test(text.slice(position, position + 2));
    return !inSign && !words.some(([from, to]) => from < position && position < to);
  };
}

/** Whether the words at the place are `wanted`. */
function holds(text, place, wanted) {
  const words = at(text, place);
  return words === wanted || (words.endsWith(wanted) && ARABIC_START.test(words.slice(0, -wanted.length)));
}

/** Where these words stand in the text, not as a part of another word; -1 when they do not. */
function whereIs(words, text) {
  const mayEnd = edges(text);
  let from = text.indexOf(words);
  while (from >= 0 && !(mayEnd(from) && mayEnd(from + words.length))) from = text.indexOf(words, from + 1);
  return from;
}

/** Whether the place covers the words of a reading and more: "15% first" for 15%. */
const tooWide = (text, place, readings) =>
  !readings.some((reading) => holds(text, place, reading.text)) && readings.some((reading) => whereIs(reading.text, at(text, place)) >= 0);

/** The reading that stands at the place: in its own words, or in other words for the same number (fifteen percent for 15%). */
function standing(text, place, fact) {
  const readings = readingsOf(fact);
  if (tooWide(text, place, readings)) return undefined;
  return readings.find((reading) => holds(text, place, reading.text)) ?? readings.find((reading) => saysTheSame({ range: fact.range, ...reading }, at(text, place)));
}

/**
 * The reading that ear 1 heard at this place. Its engine may have written a "not" into the word beside it, موكراتشي for مو كراتشي
 * (`shown.names` says that something is written in another way on the screen): then the place covers that whole word.
 */
function heardAt({ heard, shown }, fact) {
  const first = { ...fact, readings: fact.readings.slice(0, 1) };
  const there = standing(heard.text, fact.in_heard, first);
  if (there) return there;
  if ([inPieces, isLastPiece].some((isIt) => isIt(readingsOf(first)[0], at(heard.text, fact.in_heard)))) return readingsOf(first)[0];
  if (!shown.names) return undefined;
  const apart = at(heard.text, fact.in_heard).replace(/م[وؤبش]|(?<=\p{L}{2})م[اى](?!\p{L})/gu, (not) => ` ${not.replace('ؤ', 'و')} `).trim();
  const [reading] = readingsOf(first);
  return whereIs(reading.text, apart) >= 0 || saysTheSame({ range: fact.range, ...reading }, apart) ? reading : undefined;
}

/** Whether the words of an open question hold the reading whose words the line shows: the one of ear 1, or any of them. */
function asks(words, fact, from, spoken) {
  const readings = readingsOf(fact);
  const mine = from === 'ear1' ? readings.slice(0, 1) : readings;
  const numbers = numbersIn(words);
  // "quarter to 11" stands in an Arabic line as 10:45, and "May 16" with the Arabic month.
  return mine.some((reading) => (spoken && words.includes(reading.text)) || numbers.includes(reading.value) || (spoken && saysTimeOrDate(reading, words)));
}

/** Whether two readings of an open question stand in the words that are shown: "15% or 50%?". */
function showsBoth(fact, text) {
  let rest = text;
  const others = readingsOf(fact).filter(({ text: words }) => {
    const from = whereIs(words, rest);
    if (from >= 0) rest = rest.slice(0, from) + ' '.repeat(words.length) + rest.slice(from + words.length);
    return from < 0;
  });
  // Only a number, a month and a weekday may stand there in another way than its reading: fifteen percent for 15%, and "Monday" in Arabic.
  const named = others.filter((reading) => ['month', 'weekday'].includes(reading.kind) && saysTimeOrDate(reading, rest));
  return fact.readings.length - others.length + countSaid(others.filter(isNumber), rest) + named.length > 1;
}

/** Everything that one record says wrongly by itself. `unseen`: fact id → ears that listened again and are not in `tries`. */
export function checkRecord(line, refuse, unseen = new Map()) {
  const { id, side, n, state, start_ms, end_ms, ears, ear2, echo, cut, heard, shown, translation, facts } = line;
  if (id !== `${side}-${n}`) refuse('line-id', `${id} is not the id of line ${n} of ${side}`);
  if (end_ms < start_ms) refuse('times', `${id} ends at ${end_ms} ms, before its start at ${start_ms} ms`);
  if (end_ms - start_ms > LONGEST_LINE_MS) refuse('length', `${id} is ${end_ms - start_ms} ms long, a line is cut after ${LONGEST_LINE_MS} ms at the latest`);
  for (const [name, text] of [['heard', heard?.text], ['shown', shown.text]]) {
    if (text?.length > MOST_UNITS) refuse('length', `${id}: ${name}.text has ${text.length} units, more than ${MOST_UNITS}`);
  }
  if (echo && heard && heard.text.trim().split(/\s+/).length >= 3) refuse('echo', `${id} is marked as an echo and has 3 words or more`);
  if (ear2 && ears < 2) refuse('ears', `${id} has ears ${ears}, and ear2 says that a second one has answered`);

  const worst = WORST_FIRST.find((name) => facts.some((fact) => fact.state === name));
  if (state !== 'moving' && worst && state !== worst) refuse('line-state', `${id} is ${state}, the worst of its facts is ${worst}`);
  if (!worst && !['moving', 'held', cut ? 'not_checked' : 'clear'].includes(state)) refuse('line-state', `${id} is ${state} and has no fact`);

  const texts = { heard: heard?.text, shown: shown.text, translation: translation?.text ?? '' };
  const mayEnd = { heard: edges(texts.heard ?? ''), shown: edges(texts.shown), translation: edges(texts.translation) };
  const placeIsRight = (name, field, place) => {
    const [from, to] = place;
    const wrong =
      from >= to ? 'is empty'
      : to > texts[name].length ? `ends behind the text, which has ${texts[name].length} units`
      : !mayEnd[name](from) ? `cuts a word at ${from}`
      : !mayEnd[name](to) ? `cuts a word at ${to}`
      : /^\s|\s$/.test(at(texts[name], place)) ? 'has a space at its edge'
      : null;
    if (wrong) refuse('place', `${field} ${written(place)} ${wrong}`);
    return !wrong;
  };

  for (const [name, stable] of [['shown', shown.stable ?? 0], ['translation', translation?.stable ?? 0]]) {
    if (stable > texts[name].length) refuse('stable', `${id}: ${name}.stable is ${stable}, the text has ${texts[name].length} units`);
    else if (!mayEnd[name](stable)) refuse('stable', `${id}: ${name}.stable cuts a word at ${stable}`);
  }

  const seen = new Set();
  let end = 0;
  for (const fact of facts) {
    if (!fact.id.startsWith(`${id}/f`)) refuse('fact-list', `${fact.id} is a fact of another line than ${id}`);
    if (seen.has(fact.id)) refuse('fact-list', `${fact.id} stands twice in its line`);
    seen.add(fact.id);
    // Every engine counts once. A record does not say which ones listened again, but there were not more of them than tries.
    const most = ears + (fact.tries ?? 0) + (unseen.get(fact.id) ?? 0);
    const counted = Math.max(...[fact, ...(fact.readings ?? [])].map((one) => one.ears ?? 1));
    if (counted > most) refuse('ears', `${fact.id} has ears ${counted}, and ${most} engines at most can have heard it`);
    const right = ['heard', 'shown', 'translation'].map((name) => !fact[`in_${name}`] || placeIsRight(name, `${fact.id}: in_${name}`, fact[`in_${name}`]));
    if (right[1] && fact.in_shown[0] < end) refuse('fact-list', `${fact.id} does not stand behind the fact before it in shown.text`);
    end = Math.max(end, fact.in_shown[1]);
    if (state !== 'moving' && right.every(Boolean)) checkFact(fact, line, refuse);
  }

  const doubts = (translation?.doubt ?? []).filter(({ at: place, fact_id: about }) => {
    if (about && !seen.has(about)) refuse('fact-list', `${id}: a doubt about the translation names ${about}, which is not in the line`);
    return placeIsRight('translation', `${id}: the doubt at`, place);
  });
  if (state !== 'moving' && translation?.text) checkTranslation(line, doubts, refuse);
}

function checkFact(fact, { start_ms, end_ms, heard, shown, facts }, refuse) {
  const { id, kind, value, state, ears, missing = [], range, per, sound } = fact;
  const readings = readingsOf(fact);
  if (sound[0] >= sound[1] || sound[0] < start_ms || sound[1] > end_ms) {
    refuse('times', `${id}: sound ${written(sound)} is not a part of the line's ${written([start_ms, end_ms])}`);
  }

  // The user's own list may write a name in another way than the ear did.
  const listed = kind === 'name' && fact.ref !== undefined ? readings.find((reading) => reading.value) : undefined;
  const mine = readings.find((reading) => same(reading, fact)) ?? listed;
  if (!mine) refuse('readings', `${id}: no reading has its value`);
  else if (mine.ears !== ears) refuse('ears', `${id} has ears ${ears}, the reading with its value has ${mine.ears}`);
  if (value === undefined && readings.some((reading) => (reading.value ?? null) !== null)) refuse('readings', `${id} has no value, and a reading has one`);
  readings.forEach((reading, i) => {
    if (fact.readings[i].kind === kind) refuse('readings', `${id}: reading ${i} names the kind of its fact, which is only for another one`);
    // Two that nobody can read are one only in the same words.
    if (readings.slice(0, i).some((other) => same(other, reading) && (reading.value !== undefined || other.text === reading.text))) refuse('readings', `${id}: reading ${i} says the same as one before it`);
    if (saysAnother({ range, ...reading }, reading.text)) refuse('readings', `${id}: the text of reading ${i} says another number than its value`);
  });

  const covered = at(shown.text, fact.in_shown);
  const now = standing(shown.text, fact.in_shown, fact);
  if (heardAt({ heard, shown }, fact) === undefined) refuse('covers', `${id}: in_heard ${written(fact.in_heard)} does not cover the words of reading 0`);
  if (state === 'ask') {
    if (!asks(covered, fact, shown.from, true)) refuse('covers', `${id}: in_shown ${written(fact.in_shown)} does not hold the words of ${shown.from}`);
    if (!showsBoth(fact, shown.text)) refuse('question', `${id} is an open question, and shown.text does not hold two of its readings`);
  } else if (value === null && state === 'clear') {
    if (now && now.value !== null) refuse('covers', `${id} was never said, and its words still stand at in_shown ${written(fact.in_shown)}`);
  } else if (kind === 'name' && shown.names) {
    // Written the way the user's list does: the same sound, never another name (4.2). A form in other letters cannot be compared here.
    const forms = [value, ...readings.flatMap((reading) => [reading.value, reading.text])].filter((form) => form && isLatin(form) === isLatin(covered));
    if (forms.length > 0 && !forms.some((form) => holds(shown.text, fact.in_shown, form) || nameSound(form) === nameSound(covered))) {
      refuse('covers', `${id}: in_shown ${written(fact.in_shown)} is another name than an ear heard`);
    }
  } else if (now === undefined && state !== 'clear' && isLastPiece(mine ?? fact, covered)) {
    // Both pieces stand there until somebody knows which number it is.
  } else if (now ? (state === 'clear' || !missing.includes('shown')) && !same(now, mine ?? fact) : shown.from === 'ear1' || saysAnother(fact, covered) || tooWide(shown.text, fact.in_shown, readings)) {
    // Also while a fact is in doubt its value is the one that stands in the text, except where `missing` says that it does not.
    // Ear 2 may write a value in its own way (9,000 for nine thousand), so there only another number is wrong.
    refuse('covers', `${id}: in_shown ${written(fact.in_shown)} does not cover the words of its reading`);
  }
  if (value !== null && state !== 'ask') {
    for (const [name, reading] of [['heard', readings[0]], ['shown', now]]) {
      // Not heard there, or written so that nobody can read it while another ear wrote a value.
      const isGone = value !== undefined && (reading?.value ?? null) === null;
      if (reading && isGone !== missing.includes(name)) {
        refuse('covers', `${id}: missing ${isGone ? 'does not name' : 'names'} ${name}, where it was ${isGone ? 'not ' : ''}said`);
      }
    }
  }

  if (range) {
    const other = facts.find((one) => one.id === range.with);
    if (other?.range?.with !== id || other.range.end === range.end) refuse('partners', `${id}: ${range.with} is not the other end of its range`);
    else if ((state === 'clear') !== (other.state === 'clear')) refuse('partners', `${id} is ${state} and the other end of its range is ${other.state}`);
  }
  if (kind === 'amount' && per && state === 'clear') {
    const said = facts.filter((one) => one.kind === 'per' && one.value === per);
    if (said.length > 0 && !said.some((one) => one.state === 'clear')) refuse('partners', `${id} is clear before ${said[0].id}, which says how often`);
  }
}

/** A finished translation says every fact, or has a doubt there. One that is still made may be wrong only behind `stable`. */
function checkTranslation({ id: lineId, shown, translation, facts }, doubts, refuse) {
  const { text, state: made, stable = 0 } = translation;
  for (const fact of facts) {
    const { id, kind, value, state, readings, missing = [], in_translation: place } = fact;
    if (doubts.some((doubt) => doubt.fact_id === id || (place && overlap(doubt.at, place)))) continue;
    const settled = made === 'settled';
    // While a "not" is in doubt it may be missing in the translation, and no longer when it is clear.
    if (settled && value !== null && (missing.includes('translation') ? state === 'clear' : !place)) {
      refuse('translation', `${lineId}: the translation is settled, leaves out ${id} and has no doubt`);
      continue;
    }
    if (!place) continue;
    if (!settled && place[0] >= stable) continue;
    const words = at(text, place);
    const numbers = numbersIn(words);
    const wrong =
      state === 'ask' ? numbers.length > 0 && typeof readings[0].value === 'number' && !asks(words, fact, shown.from, false)
      : value === null ? readings.some((reading) => typeof reading.value === 'number' && numbers.includes(reading.value))
      : saysAnother({ ...fact, value: (standing(shown.text, fact.in_shown, fact) ?? fact).value }, words);
    if (wrong) refuse('translation', `${lineId}: in_translation ${written(place)} of ${id} says another number, and there is no doubt`);
    if (settled && state === 'ask' && Math.max(...[text, words].map((all) => countSaid(readingsOf(fact), all))) < 2) refuse('question', `${id} is an open question, and the translation does not hold two of its readings`);
  }
}

/** The text without the words of these facts: what must stay as it is when only they change. */
const around = (text, places) => {
  let rest = text;
  for (const [from, to] of [...places].sort((a, b) => b[0] - a[0])) rest = `${rest.slice(0, from)}\0${rest.slice(to)}`;
  return rest;
};

/** The words outside of these places, and one mark where places stand beside each other. */
function outside(text, places) {
  const units = text.split('');
  for (const [from, to] of places) units.fill('\0', from, to);
  return (units.join('').match(/\0(?:[\s\0]*\0)?|[^\s\0]+/g) ?? []).map((word) => (word[0] === '\0' ? '\0' : word));
}

/**
 * Whether two texts differ only where these facts stand. `shown.names` allows no more: a name as the user's list has it, a coin in its
 * usual form (750 riyals for "750 reals"), and a "not" as a word of its own. Elsewhere only what `isUsual` lets through.
 */
function onlyFacts([before, places], [now, their]) {
  const [old, words] = [outside(before, places), outside(now, their)];
  return old.length === words.length && words.every((word, i) => word === old[i] || isUsual(old[i], word));
}

/** The place of a fact in what was heard. A "not" shares its place with the word it was written into, so only its own letters count. */
function ownPlace(text, { kind, in_heard: [from, to], readings: [{ text: words }] }) {
  const at = kind === 'not' ? text.slice(from, to).replaceAll('ؤ', 'و').indexOf(words) : -1;
  return at < 0 ? [from, to] : [from + at, from + at + words.length];
}

/** Whether `now` is `before` with other words at the place of a fact, or with none there. */
function onlyThere(before, place, now) {
  const [start, end] = [before.slice(0, place[0]).trimEnd(), before.slice(place[1]).trimStart()];
  return now.startsWith(start) && now.endsWith(end) && now.length >= start.length + end.length;
}

/** What a fact may become: the message type → the states it may come from. */
const FROM = {
  'fact.clear': ['held', 'checking', 'ask'],
  'fact.ask': ['checking'],
  'fact.unsure': ['held', 'checking'],
  'fact.not_checked': ['held', 'checking'],
};
const BECOMES = { 'fact.checking': 'checking', 'fact.clear': 'clear', 'fact.ask': 'ask', 'fact.unsure': 'unsure', 'fact.not_checked': 'not_checked' };

/**
 * The step to this record. `before` is the record this reader had (undefined for a new line) and `final` the one of
 * `line.final`; `highest` is the highest number a fact of the line has had, and `sure` the facts that were clear before.
 */
export function checkStep({ type, data, before, final, highest, sure = new Set() }, refuse) {
  const { line } = data;
  const { id, start_ms, end_ms, heard, shown, translation, facts } = line;
  const fact = data.fact_id && facts.find((one) => one.id === data.fact_id);
  if (data.fact_id && !fact) return refuse('fact-list', `${data.fact_id} is not in the line of its message`);
  if (fact && fact.state !== BECOMES[type]) refuse('fact-state', `${fact.id} is ${fact.state} in a ${type}`);

  const added = facts.map((one) => Number(one.id.split('/f')[1])).filter((k) => k > highest).sort((a, b) => a - b);
  if (added.some((k, i) => k !== highest + 1 + i)) refuse('fact-list', `${id}: a new fact has the number ${added.at(-1)}, the highest so far was ${highest}`);
  if (type === 'line.final') checkFinal(line, refuse);
  if (!before) return undefined;

  if (start_ms !== before.start_ms) refuse('times', `${id} started at ${before.start_ms} ms, not at ${start_ms} ms`);
  if (before.end_ms !== undefined && end_ms !== before.end_ms) refuse('times', `${id} ended at ${before.end_ms} ms, not at ${end_ms} ms`);
  if (line.ears < before.ears) refuse('ears', `${id} had ears ${before.ears}, now ${line.ears}`);
  if (Boolean(translation) !== Boolean(before.translation)) refuse('translation', `${id}: a translation is there from the first message on, or never`);
  else if (translation && translation.lang !== before.translation.lang) refuse('translation', `${id}: the language of the translation changed`);

  if (type === 'line.words' || type === 'line.final') return checkSpeaking(before, line, refuse);

  if (!isDeepStrictEqual(heard, before.heard)) refuse('heard', `${id}: heard changed after line.final`);
  const pieces = before.facts.map((old) => [old, facts.some((one) => one.id === old.id) ? undefined : wholeOf(old, before, line)]);
  for (const [old, whole] of pieces) {
    const now = facts.find((one) => one.id === old.id);
    if (now) pieces.some(([, one]) => one === now) || checkReadings(old, now, refuse);
    else if (!whole || (type !== 'line.settled' && whole.id !== data.fact_id)) refuse('fact-list', `${old.id} is gone from its line`);
  }
  for (const now of facts) checkDoubt(before.facts.find((one) => one.id === now.id), now, refuse);
  if (type === 'line.settled') return checkSettled(data, before, refuse);
  return checkLater({ type, data, before, final, fact, sure }, refuse);
}

/** While the person speaks: what is stable stays, and the text only grows. */
function checkSpeaking(before, line, refuse) {
  const { id, state, heard, shown, translation } = line;
  for (const [name, old, now] of [
    // The user's own list may write a name in another way at line.final, so there the words of ear 1 count.
    ['shown', before.shown, { ...shown, text: heard?.text ?? shown.text }],
    ['translation', before.translation, translation],
  ]) {
    if (!old || !now) continue;
    const { stable = 0 } = old;
    if (state === 'moving' && (now.stable ?? 0) < stable) refuse('stable', `${id}: ${name}.stable went from ${stable} down to ${now.stable ?? 0}`);
    if (now.text.slice(0, stable) !== old.text.slice(0, stable)) refuse('stable', `${id}: ${name}.text changed in its first ${stable} units, which were stable`);
    if (state === 'moving' && now.text.length < old.text.length) refuse('stable', `${id}: ${name}.text went from ${old.text.length} down to ${now.text.length} units`);
  }
}

/** At line.final the words on the screen are the ones ear 1 heard. Only a fact may be written in another way, when `names` says so. */
function checkFinal({ id, heard, shown, facts }, refuse) {
  const places = [facts.map((fact) => ownPlace(heard.text, fact)), facts.map((fact) => fact.in_shown)];
  const same = shown.names ? onlyFacts([heard.text, places[0]], [shown.text, places[1]]) : heard.text === shown.text;
  if (!same) refuse('words', `${id}: shown.text is not what ear 1 heard`);
}

/** Every reading stays, in its place. */
/**
 * Ear 1 wrote one number in two pieces, "5000 and 600", and another ear heard it whole: then all but one of the pieces go, and the one that
 * stays covers the words of all of them. Only while every piece is `held`, so nobody has used one. Gives the fact that `piece` went into.
 */
function wholeOf(piece, before, { facts }) {
  const covers = ({ in_heard }, one) => in_heard && one.in_heard && in_heard[0] <= one.in_heard[0] && one.in_heard[1] <= in_heard[1];
  const isPiece = (one) => one.state === 'held' && ['number', 'amount'].includes(one.kind);
  return facts.find((now) => {
    const own = before.facts.find((one) => one.id === now.id);
    return own && own !== piece && [own, piece].every((one) => isPiece(one) && covers(now, one)) && (now.ears > 1 || now.readings.length > 1);
  });
}

function checkReadings(old, now, refuse) {
  const readings = readingsOf(now);
  const lost = readingsOf(old).findIndex((reading, i) => !readings[i] || !same(reading, readings[i]) || readings[i].ears < reading.ears);
  if (lost >= 0) refuse('readings', `${now.id}: reading ${lost} changed or is gone`);
}

/**
 * The silent mistake: two ears heard two values, and the fact is clear although nobody was told. It has to go through
 * fact.checking first; what was clear after that stays clear. Only an ordinary word may wait as held for the quiet check
 * nobody sees, and is clear after it when two ears agree. No message says that a late ear 2 heard another word.
 */
function checkDoubt(old, now, refuse) {
  const doubted = ['checking', 'ask', 'unsure'];
  if (now.readings.length < 2 || doubted.includes(now.state) || doubted.includes(old?.state)) return;
  if (old?.readings.length === now.readings.length && old.state === now.state) return;
  if (now.kind === 'word' && (now.state === 'held' || now.ears > 1)) return;
  refuse('doubt', `${now.id} is ${now.state} with ${now.readings.length} readings, and no fact.checking came before`);
}

/** line.settled: the words of ear 2 may be taken, but a line with a doubt keeps the ones of ear 1. */
function checkSettled({ line, changed }, before, refuse) {
  const { id, state, shown, facts } = line;
  if (changed !== (shown.text !== before.shown.text)) refuse('changed', `${id}: changed is ${changed}, and the text is ${changed ? 'the same' : 'another one'}`);
  // A name, a coin or a "not" that is found only now may be written its usual way too, in this one message (4.2). All other words are still
  // the ones that ear 1 heard.
  const same = shown.text === before.shown.text || (shown.names && onlyFacts([line.heard.text, facts.map((fact) => ownPlace(line.heard.text, fact))], [shown.text, facts.map((fact) => fact.in_shown)]));
  if (shown.from === 'ear1' && !same) refuse('words', `${id}: the words changed, and they are still the ones of ear 1`);
  if (shown.from === 'ear2' && facts.some((fact) => fact.state === 'checking')) refuse('words', `${id} has a doubt and does not keep the words of ear 1`);
  if (shown.corrected) refuse('words', `${id} is corrected before anybody listened again`);
  if (line.cut !== before.cut) refuse('cut', `${id}: cut was ${before.cut ?? 'not there'} at line.final, now it is ${line.cut ?? 'not there'}`);
  if (facts.length === 0 && state !== (line.cut ? 'not_checked' : 'clear')) refuse('line-state', `${id} is ${state} after line.settled and has no fact`);
  for (const fact of facts) {
    if (!['held', 'clear', 'checking', 'not_checked'].includes(fact.state)) refuse('fact-state', `${fact.id} is ${fact.state} at line.settled`);
    if (fact.tries > 1) refuse('tries', `${fact.id} has ${fact.tries} tries at line.settled`);
    if (fact.state === 'clear') needsTwo(fact, 'line.settled', refuse);
  }
}

/** A lost "not", a yes and a name are never clear with one ear, except when somebody answered or our user tapped. */
function needsTwo({ id, kind, ears }, how, refuse) {
  if (['not', 'yesno', 'name'].includes(kind) && ears < 2) refuse('ears', `${id} is a ${kind} and clear with ears ${ears} (${how})`);
}

/** "every month" says how often the amount beside it is paid. */
const isPerOf = (fact, amount) => fact.kind === 'per' && amount.per !== undefined && amount.per === fact.value;

/** After line.settled only one fact changes at a time, and only its words (with the other end of its range, or its per). */
function checkLater({ type, data, before, final, fact, sure }, refuse) {
  const { line, by, changed } = data;
  const isTap = type === 'fact.clear' && by === 'tap';
  const { id, shown, translation, facts } = line;
  if (line.cut ? !before.cut || isTap : before.cut && !isTap) refuse('cut', `${id}: cut was ${before.cut ?? 'not there'}, now it is ${line.cut ?? 'not there'} in a ${type}`);
  // Whoever hears a half again hears the same half. What our user has tapped stays as sure as it was.
  const heard = final?.cut && !isTap && facts.find((one) => one.state === 'clear' && !sure.has(one.id));
  if (heard) refuse('cut', `${heard.id} is clear in a line that was cut, and our user did not tap it`);
  const partners = facts.filter((one) => fact && (one === fact || one.range?.with === fact.id || isPerOf(one, fact) || isPerOf(fact, one)));
  for (const now of facts) {
    const old = before.facts.find((one) => one.id === now.id);
    if (!old) {
      if (now !== fact || type !== 'fact.checking') refuse('fact-state', `${now.id} is new in a ${type}`);
      continue;
    }
    const moved = now.state !== old.state || now.kind !== old.kind || !isDeepStrictEqual(now.value, old.value);
    if (moved && !partners.includes(now)) refuse('fact-state', `${now.id} changed from ${old.state} to ${now.state} in a ${type} about ${data.fact_id ?? 'no fact'}`);
    const more = now.tries - old.tries;
    const again = type === 'fact.checking' && now === fact;
    if (again ? more > 1 || (more < 0 && by !== 'user') : more !== 0) refuse('tries', `${now.id} had ${old.tries} tries, now ${now.tries}`);
  }

  if (fact && type !== 'fact.checking') {
    const old = before.facts.find((one) => one.id === fact.id);
    const tapped = final?.cut && isTap && old?.state === 'not_checked';
    if (old && !FROM[type].includes(old.state) && !tapped) refuse('fact-state', `${fact.id} goes from ${old.state} to ${fact.state}`);
    // Nobody else heard it: not in time, or not when our user wanted it heard again. With two ears it ends so when its quiet check had begun
    // and did not say yes, and in a line that was cut. No message tells that such a check has begun, so only the readings can be looked at.
    if (type === 'fact.not_checked' && fact.readings.length > 1) {
      refuse('fact-state', `${fact.id} is not_checked with ${fact.readings.length} readings: another ear heard something else`);
    }
    if (type === 'fact.clear') {
      if (changed === same(fact, readingsOf(fact)[0])) refuse('changed', `${fact.id}: changed is ${changed}, and its value is ${changed ? 'the one' : 'not the one'} ear 1 wrote`);
      if (old?.state === 'ask' && !['answer', 'tap'].includes(by)) refuse('fact-state', `${fact.id} was an open question, and ${by} does not close it`);
      if (old && old.state !== 'ask' && by === 'answer') refuse('fact-state', `${fact.id} was ${old.state}, there was no question to answer`);
      if (changed && !shown.corrected) refuse('words', `${id}: shown.corrected is not true, and ${fact.id} is not what ear 1 wrote`);
      if (!['answer', 'tap'].includes(by)) needsTwo(fact, by, refuse);
    }
  }

  if (shown.from !== before.shown.from) refuse('words', `${id}: the words were the ones of ${before.shown.from}, now ${shown.from}`);
  if (before.shown.corrected && !shown.corrected) refuse('words', `${id} is no longer corrected`);
  if (shown.corrected && final && shown.text === final.shown.text && !before.shown.corrected) refuse('words', `${id} is corrected, and its words are the ones of line.final`);
  if (shown.text === before.shown.text) return;
  const place = before.facts.find((one) => one.id === fact?.id)?.in_shown;
  const both = partners.filter((one) => one.state === fact?.state && before.facts.some((old) => old.id === one.id));
  const places = (record) => both.map((one) => record.facts.find((old) => old.id === one.id).in_shown);
  const mayChange = type === 'fact.ask' || type === 'fact.clear';
  if (!mayChange || !place || !(onlyThere(before.shown.text, place, shown.text) || around(before.shown.text, places(before)) === around(shown.text, places(line)))) {
    refuse('words', `${id}: shown.text changed outside the words of ${data.fact_id ?? 'a fact'} (${type})`);
    return;
  }
  // The old words of a fact never stand in a finished translation without a mark. A name or a word may look the same in both.
  if (translation?.state !== 'settled' || !translation.text || !fact.in_translation || ['name', 'word', 'code'].includes(fact.kind)) return;
  // A "not" in question has only its own word there, and the state of the fact marks it at `in_translation`. When it was a "not" after all,
  // the same word is right.
  if (fact.kind === 'not' && (fact.state === 'ask' || (type === 'fact.clear' && changed === false))) return;
  const old = before.facts.find((one) => one.id === fact.id);
  const doubted = translation.doubt?.some((doubt) => doubt.fact_id === fact.id || overlap(doubt.at, fact.in_translation));
  if (!doubted && old.in_translation && at(before.translation.text, old.in_translation) === at(translation.text, fact.in_translation)) {
    refuse('translation', `${id}: ${fact.id} changed, its words in the settled translation did not, and there is no doubt`);
  }
}
