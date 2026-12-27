// The facts that came out of papers (more.php papers), beside the sheets written by hand, with the rules of count.mjs.
//   node tools/madad-facts/papers.mjs <sheets folder> <read.json> [--counts] [--more=FILE]
// Only the open part is read, and of it only the papers that were read.
//   --counts      only numbers, nothing of a paper: for papers whose answers nobody who builds may see
//   --more=FILE   what somebody who knows neither the program nor its result says of them: {"main": {paper: its main thing}, "true": ["paper line kind words"], "wrong": [the same]}
//
// Three numbers stand beside each other, and none of them replaces another:
//   strict             the sheet's own answer, under the name of the sheet
//   true for a person  also right: the same fact under the paper's main thing (`main` of the sheet), or one the sheet does not have and that is true
//   wrong and sure     what the strict count calls wrong and does not say "look at it" (state ok). Beside it stands how many of them are true for a person, and
//                      how many somebody found really wrong: that one has to be 0

import { readdirSync, readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { compare, count, fold, print, samePlace } from './count.mjs';

const ofAll = (part, all) => `${part} of ${all} (${((100 * part) / Math.max(1, all)).toFixed(1)} of 100)`;
export const keyOf = (id, fact) => `${id} ${fact.line_ref} ${fact.kind} ${fact.quote}`;

const minutes = (hour) => { const found = /^(\d{1,2}):(\d{2})$/.exec(String(hour ?? '')); return found ? Number(found[1]) * 60 + Number(found[2]) : null; };

/** A sheet can write an hour as a clock shows it ("19:00"): for the count it is minutes, and `clock` keeps the half of the day. */
export function withHours(sheet) {
  const of = (answer) => {
    const own = answer.value?.kind === 'time' ? minutes(answer.value.value) : null;
    const beside = minutes(answer.value_ok?.hour ?? answer.value?.hour ?? answer.value?.time);
    if (own === null && beside === null) return answer;
    const value = own === null ? { ...answer.value } : { ...answer.value, value: own };
    if (minutes(value.hour) !== null) delete value.hour;
    if (minutes(value.time) !== null) value.time = beside;

    return { ...answer, value, clock: own ?? beside, ...(beside === null ? {} : { value_ok: { ...answer.value_ok, time: beside } }) };
  };

  return { ...sheet, facts: sheet.facts.map(of), traps: sheet.traps.map(of) };
}

/** 19:00 that came as seven in the morning; a half that did not come at all is no mistake. */
const isOtherHalf = (answer, fact) => {
  const half = fact.value?.kind === 'time' ? fact.value.unit : fact.value?.half;

  return answer.clock !== undefined && ['am', 'pm'].includes(half) && (half === 'pm') !== (answer.clock % 1440 >= 720);
};

/**
 * The sheet of a long paper (`-long-` in its name) has only the lines that matter. What was found at another place of it is neither right nor wrong:
 * nobody wrote down what stands there. The numbers of its lines are counted in another way than ours, so the page and the words say which line it is.
 */
export function judged(sheet, facts) {
  if (!sheet.id.includes('-long-')) return facts;

  return facts.filter((fact) => sheet.lines.some((line) => line.page === fact.page
    && [[line.text, fact.quote], [fact.quote, line.text]].some(([all, part]) => fold(part) !== '' && fold(all).includes(fold(part)))));
}

/** The same sheet, in which a fact may also stand under the main thing of its paper. */
const underMain = (sheet) => (sheet.main ? { ...sheet, facts: sheet.facts.map((answer) => ({ ...answer, topic_ok: [...(answer.topic_ok ?? []), sheet.main] })) } : sheet);

/**
 * "Two years of guarantee, but not on the glass" is one fact of the product and two answers of the sheet. The strict count gives a fact to one answer, so the
 * other one is missed there, though the person reads it. So many of them there are; no other number changes by it.
 */
export function together(sheets, facts) {
  return sheets.reduce((sum, sheet) => {
    const done = compare(sheet, judged(sheet, facts[sheet.id] ?? []));

    return sum + done.answers.filter(({ answer, is }) => is === 'missed' && done.came.some(({ fact, is: how }) => ['right', 'again'].includes(how)
      && samePlace(sheet, answer, fact) && fold(answer.quote ?? '') !== '' && fold(fact.quote).includes(fold(answer.quote)))).length;
  }, 0);
}

/** @returns {{strict: number, person: number, halves: number, answers: number, came: number, notJudged: number, waits: number, wrong: number, strictSure: number, sure: {id: string, fact: object, why: string}[]}} */
export function forPerson(sheets, facts, isTrue = new Set()) {
  const sum = { strict: 0, person: 0, halves: 0, answers: 0, came: 0, notJudged: 0, waits: 0, wrong: 0, strictSure: 0, sure: [] };
  for (const sheet of sheets) {
    const mine = judged(sheet, facts[sheet.id] ?? []);
    sum.notJudged += (facts[sheet.id] ?? []).length - mine.length;
    const strict = compare(sheet, mine);
    const wide = compare(underMain(sheet), mine);
    sum.strict += strict.answers.filter(({ is }) => is === 'right').length;
    sum.answers += strict.answers.length;
    // Right in the strict count stays right here: a wide name may take the place of the sheet's own answer.
    sum.person += Math.max(strict.answers.filter(({ is }) => is === 'right').length, wide.answers.filter(({ is }) => is === 'right').length);
    sum.came += mine.length;
    sum.halves += mine.filter((fact) => fact.state === 'ok' && sheet.facts.some((answer) => isOtherHalf(answer, fact) && compare({ ...sheet, facts: [answer], traps: [] }, [fact]).came[0].is === 'right')).length;
    sum.waits += mine.filter((fact) => fact.state !== 'ok').length;
    sum.strictSure += strict.came.filter(({ fact, is }) => is === 'wrong' && fact.state === 'ok').length;
    for (const [n, { fact, is, why }] of wide.came.entries()) {
      if (is !== 'wrong' || strict.came[n].is !== 'wrong' || isTrue.has(keyOf(sheet.id, fact))) continue;
      sum.wrong += 1;
      if (fact.state === 'ok') sum.sure.push({ id: sheet.id, fact, why });
    }
  }

  return sum;
}

export function report(sheets, read, { counts = false, isTrue = new Set(), isWrong = new Set() } = {}) {
  const came = sheets.filter((sheet) => read.facts[sheet.id]);
  const done = count(came, Object.fromEntries(came.map((sheet) => [sheet.id, judged(sheet, read.facts[sheet.id])])));
  const all = done.groups.get('all') ?? { right: 0, answers: 0 };
  const person = forPerson(came, read.facts, isTrue);
  const pages = came.reduce((sum, { id }) => sum + read.pages[id], 0);
  const says = came.reduce((sum, { id }) => sum + (read.says?.[id] ?? 0), 0);
  const sayWrong = person.sure.filter(({ id, fact }) => isWrong.has(keyOf(id, fact))).length;
  const lines = [print(done), '',
    `strict, facts right: ${ofAll(all.right, all.answers)}, the goal is 90 (95 for all of Madad)`,
    `true for a person: ${ofAll(person.person, person.answers)}`,
    `missed in both, though their words stand whole in a right fact that came: ${together(came, read.facts)}`,
    `wrong and sure: ${person.strictSure} in the strict count; of them ${person.strictSure - person.sure.length} are true for a person, ${sayWrong} are really wrong (goal 0), ${person.sure.length - sayWrong} nobody has judged yet`,
    `wrong and "look at it": ${person.wrong - person.sure.length} · facts that came: ${person.came}, of them "look at it": ${person.waits}`,
    `hours in the wrong half of the day, sure of it: ${person.halves} (goal 0)`,
    `prices at a wrong thing, sure of it: ${person.sure.filter(({ fact, why }) => fact.kind === 'price' && why === 'another thing').length} (goal 0)`,
    `papers read: ${came.length} of ${sheets.length}, ${pages} pages as the price counts them${Object.entries(read.notRead).map(([id, why]) => `; ${id} not read: ${why}`).join('')}`,
    `paid: US$${read.cost.usd.toFixed(4)} for ${read.cost.questions} questions${pages && !Object.keys(read.notRead).length ? `, US$${(read.cost.usd / pages).toFixed(4)} a page; the product says US$${says.toFixed(2)} for these papers before the yes${says < read.cost.usd ? ', TOO LOW' : ''}` : ''}; seconds together ${read.cost.seconds.toFixed(0)}`,
    ...(person.notJudged ? [`not judged, because the sheet of a long paper does not say what stands there: ${person.notJudged}`] : []),
    ...(read.cost.stopped ? [`STOPPED: ${read.cost.stopped}`] : [])];
  if (counts) return lines.join('\n');
  lines.push(...Object.entries(read.notes).map(([id, note]) => `${id}: the product says "${note}" of it`));
  lines.push(...person.sure.map(({ id, fact, why }) => `${isWrong.has(keyOf(id, fact)) ? 'REALLY WRONG' : 'TO JUDGE'} ${id} ${fact.line_ref} ${fact.kind} "${fact.quote}" under "${fact.topic}": ${why}`));

  return [...lines, '', ...done.list].join('\n');
}

if (process.argv[1] && fileURLToPath(import.meta.url) === resolve(process.argv[1])) {
  const words = process.argv.slice(2);
  const [folder, at] = words.filter((word) => !word.startsWith('--'));
  const more = words.find((word) => word.startsWith('--more='))?.slice(7);
  if (!folder || !at) { console.error('papers.mjs <sheets folder> <read.json> [--counts] [--more=FILE]'); process.exit(2); }
  const known = more ? JSON.parse(readFileSync(more, 'utf8')) : {};
  const sheets = readdirSync(join(folder, 'open')).filter((name) => name.endsWith('.json')).sort()
    .map((name) => ({ part: 'open', ...JSON.parse(readFileSync(join(folder, 'open', name), 'utf8')) })).filter((sheet) => sheet.source === 'document')
    .map((sheet) => withHours({ ...sheet, main: sheet.main ?? known.main?.[sheet.id] }));
  console.log(report(sheets, JSON.parse(readFileSync(at, 'utf8')), { counts: words.includes('--counts'), isTrue: new Set(known.true ?? []), isWrong: new Set(known.wrong ?? []) }));
}
