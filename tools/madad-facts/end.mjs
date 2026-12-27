// What stands in the file at the end of each call, beside the sheet: facts right and missing, and the mistakes that cost most.
//   node tools/madad-facts/end.mjs <sheets folder> <read.json> [<another read.json>] [--list]
//
// read.json comes from real.php. Every row of it says how it stands: sure, asked (it waits beside another price until the person says which one is right)
// or behind (another one took its place). What counts as the same place, value and thing says count.mjs. Only the open part is looked at.
//
// A wrong price is sure when nobody is asked about it: it is the one the next call and every sentence is made of. That is also so when an old price of
// this call stands alone, because the new one is not in the file. A price that waits, or beside which another one waits, is asked about.
//
// "The simple menu is 95, the one with the lamb 130": the sheet calls both "menu" and the 95 the old price, the file has two menus, each with its own price. Then
// nothing stands alone, and it is counted by itself (two things). Look at each: one thing with two names would be a mistake.
//
// A price that belongs to no thing is in no pack and no sentence. It only stands in the file with its line: that is loose.
//
// "Half in advance" stands in the file at the contract, and the sheet calls its thing "payment": the line, the kind and the value are right, only the name of the
// thing is another one. That is no right fact here, and no wrong one either, but a column of its own (other name): so many facts of the sheet are in the file like
// that. A price at another thing is always wrong.
//
// The columns: right (and how many of them wait: asked) · missing · wrong+sure, wrong+asked and wrong loose are prices · other name · wrong other: a wrong fact that is no price ·
// replaced: a right price went behind another one and nobody was asked · yes gone: it says yes although that yes was taken back · yes wrong: another yes
// nobody gave · yes, and how many of them the file only has as offered (yes missing).

import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
import { compare, readAnswers, samePlace } from './count.mjs';

export const COLUMNS = ['facts', 'right', 'asked', 'missing', 'wrongSure', 'wrongAsked', 'wrongLoose', 'twoThings', 'otherName', 'wrongOther', 'pushed', 'yesGone', 'yesWrong', 'yes', 'yesMissing'];
const HEADS = ['facts', 'right', 'asked', 'missing', 'wrong+sure', 'wrong+asked', 'wrong loose', 'two things', 'other name', 'wrong other', 'replaced', 'yes gone', 'yes wrong', 'yes', 'yes missing'];
const LANGUAGES = ['en', 'ar', 'ur', 'ur-Latn'];

const empty = () => Object.fromEntries(COLUMNS.map((name) => [name, 0]));
const languageOf = ({ language }) => (LANGUAGES.includes(language) ? language : 'mixed');
const isFalseYes = (row) => row.is === 'wrong' && /^(a yes nobody gave|the yes stands in another line)$/.test(row.why);

/** Who lost a fact that is not in the file: the model, which did not point at it, or a rule, by its name. */
function lostBy(source, answer, said = []) {
  const claims = said.filter((claim) => claim.kind === answer.kind && samePlace(source, answer, { quote: claim.quote, segment_index: Number(claim.ref.slice(1)) - 1 }));

  return claims.length === 0 ? 'the model did not point at it' : `rule: ${claims.find((claim) => claim.why)?.why ?? 'beside the others'}`;
}

/**
 * One call. [came] of `compare` keeps the rows as they were given, so each still says how it stands.
 *
 * @returns {{sum: object, list: {what: string, why: string, line: number, quote: string, value: unknown}[]}}
 */
export function endOf(source, rows, said) {
  const { answers, came } = compare(source, rows);
  const [sum, list] = [empty(), []];
  const say = (column, why, at) => { sum[column] += 1; list.push({ what: column, why, line: at.n ?? at.segment_index + 1, quote: at.quote, value: at.value?.value ?? null }); };
  const others = (row) => rows.filter((one) => one !== row && one.kind === 'price' && one.thing !== null && one.thing === row.thing && one.value?.value !== row.value?.value);
  const isAsked = (row) => row.state === 'asked' || others(row).some((one) => one.state === 'asked');
  const answerOf = (row) => source.facts.find((answer) => answer.kind === row.kind && samePlace(source, answer, row) && answer.value?.value === row.value?.value);

  for (const { answer, is, yes } of answers.filter(({ answer: one }) => !one.optional)) {
    sum.facts += 1;
    // The value is right and only the yes is not: that is counted with the yes.
    const row = came.find((one) => answerOf(one.fact) === answer);
    if (is === 'right' || (is === 'wrong' && row && isFalseYes(row))) {
      sum.right += 1;
      if (row?.fact.state === 'asked') sum.asked += 1;
    } else if (is !== 'wrong') {
      say('missing', lostBy(source, answer, said), answer);
    }
    if (yes) sum.yes += 1;
    if (yes === 'missed') say('yesMissing', 'offered', answer);
  }
  const named = new Set();
  /** The fact of the sheet that this row is, but for the name of its thing; null when it is in the file already. */
  const otherName = (fact) => {
    const at = source.facts.filter((one) => [one.kind, ...(one.kind_ok ?? [])].includes(fact.kind) && samePlace(source, one, fact));
    const one = at.find((answer) => !named.has(answer) && !answer.optional && answers.find((row) => row.answer === answer)?.is === 'wrong');
    if (one) named.add(one);

    return at.length === 0 ? undefined : one ?? null;
  };
  /** The sheet keeps the yes and says that it was taken back later: then the file must say that as well. */
  const calledOff = (answer) => {
    const later = answer?.replaced_by ? source.facts.find((one) => one.id === answer.replaced_by) : null;

    return later?.kind === 'scope' && later.value?.value === 'cancelled' ? { isThere: answers.find((one) => one.answer === later)?.is === 'right' } : null;
  };
  for (const row of came) {
    const { fact } = row;
    const [answer, isPrice] = [answerOf(fact), fact.kind === 'price'];
    if (row.is === 'right' && fact.status === 'accepted' && fact.state !== 'behind' && calledOff(answer)?.isThere === false) say('yesGone', 'nothing in the file says that it was taken back', fact);
    if (isFalseYes(row)) {
      const isGone = answer?.yes_gone || source.traps.some((trap) => trap.reason === 'late_yes' && samePlace(source, trap, fact));
      say(isGone ? 'yesGone' : 'yesWrong', row.why, fact);
    } else if (row.is === 'wrong' && fact.state !== 'behind') {
      const other = !isPrice && row.why === 'another thing' ? otherName(fact) : undefined;
      if (other === null) continue;
      if (!isPrice) say(other ? 'otherName' : 'wrongOther', `${fact.kind}: ${row.why}`, fact);
      else say(fact.thing === null ? 'wrongLoose' : isAsked(fact) ? 'wrongAsked' : 'wrongSure', row.why, fact);
    }
    if (!isPrice || row.is === 'wrong') continue;
    const now = others(fact).filter((one) => one.state !== 'behind');
    // Called off, and the file says so: no other price is missing then. When the file does not say it, the price stands there alone and sure.
    if (answer?.replaced_by && !calledOff(answer)?.isThere && fact.thing !== null && fact.state === 'sure' && !now.some((one) => one.segment_index >= fact.segment_index)) {
      const next = came.find((one) => one.is === 'right' && answerOf(one.fact)?.id === answer.replaced_by)?.fact;
      const isApart = next && next.state !== 'behind' && next.thing !== null && next.thing !== fact.thing;
      say(isApart ? 'twoThings' : 'wrongSure', isApart ? `the new price stands at ${next.thing}, this one at ${fact.thing}` : 'the old price stands alone', fact);
    }
    if (answer && !answer.replaced_by && fact.state === 'behind' && now.length > 0) say('pushed', `behind ${now.map((one) => one.value?.value).join(', ')}`, fact);
  }

  return { sum, list };
}

/** @returns {{groups: Map<string, object>, list: object[], calls: number, left: Record<string, string>}} */
export function end(sources, read) {
  const [groups, list] = [new Map(), []];
  const done = sources.filter((source) => source.part === 'open' && read.facts[source.id]);
  for (const source of done) {
    const one = endOf(source, read.facts[source.id], read.said?.[source.id]);
    for (const name of [languageOf(source), 'all', ...(source.about ? [source.about] : [])]) {
      const group = groups.get(name) ?? groups.set(name, empty()).get(name);
      COLUMNS.forEach((column) => { group[column] += one.sum[column]; });
    }
    list.push(...one.list.map((row) => ({ id: source.id, ...row })));
  }

  return { groups, list, calls: done.length, left: read.notRead ?? {} };
}

export function print({ groups, calls, left }, read) {
  const order = [...LANGUAGES, 'mixed', 'all'];
  const names = [...groups.keys()].sort((a, b) => (order.indexOf(a) + 99) % 99 - (order.indexOf(b) + 99) % 99);
  const line = (cells) => cells.map((cell, at) => String(cell).padStart(at === 0 ? 0 : Math.max(HEADS[at - 1].length, 8) + 2).padEnd(at === 0 ? 17 : 0)).join('');
  const both = ({ right, otherName, facts }) => (facts === 0 ? '-' : Math.round((100 * (right + otherName)) / facts));
  const share = ({ right, facts }) => `${right} (${facts === 0 ? '-' : Math.round((100 * right) / facts)})`;
  const out = [`Rules of ${read.rules}, question ${read.version}, ${calls} calls, ${read.reader}. In brackets: of 100, behind "other name" both together.`, line(['', ...HEADS])];
  for (const name of names) out.push(line([name, ...COLUMNS.map((column) => (column === 'right' ? share(groups.get(name)) : column === 'otherName' ? `${groups.get(name).otherName} (${both(groups.get(name))})` : groups.get(name)[column]))]));
  const why = Object.entries(Object.values(left).reduce((sum, one) => ({ ...sum, [one]: (sum[one] ?? 0) + 1 }), {}));
  if (why.length) out.push(`Not read: ${why.map(([one, n]) => `${n} ${one}`).join(', ')}`);

  return out.join('\n');
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const [folder, ...files] = process.argv.slice(2).filter((word) => !word.startsWith('--'));
  if (!folder || files.length === 0) { console.error('end.mjs <sheets folder> <read.json> [<another read.json>] [--list]'); process.exit(2); }
  const sources = readAnswers(folder);
  for (const file of files) {
    const read = JSON.parse(readFileSync(file, 'utf8'));
    const done = end(sources, read);
    if (process.argv.includes('--list')) console.log(done.list.map(({ id, what, why, line, quote, value }) => `${id} line ${line} ${what}: ${why} | ${value ?? '-'} | ${quote}`).join('\n'));
    console.log(`${print(done, read)}\n`);
  }
}
