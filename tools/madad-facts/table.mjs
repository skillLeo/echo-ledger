// One table of what a reader made of the old calls: right, missed, a wrong value, invented, the wrong person or thing, a yes nobody gave.
//   node tools/madad-facts/table.mjs <sheets folder> <read.json> [--worst=10]
//
// read.json comes from read.php. Behind the table stands who lost what was missed: the reader, who did not say it, or a rule, by its name. A wrong memory
// is worse than a missing one, so the lines that cost most come first. Of the locked part only numbers are printed.

import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
import { compare, range, readAnswers, samePlace } from './count.mjs';

const COLUMNS = ['truth', 'right', 'missed', 'value', 'invented', 'other', 'yes'];
const HEADS = ['true', 'right', 'missed', 'wrong value', 'invented', 'wrong person or thing', 'yes nobody gave'];
/** What a wrong line costs somebody who trusts it. */
const COSTS = { yes: 5, other: 4, invented: 4, value: 3 };
const VALUE = new Set(['another value', '"per" left out', 'a "per" nobody said', 'a tax nobody said', 'an hour nobody said', 'another kind', 'too few of its words']);

/** The column of a fact that is wrong, by the reason count.mjs gives. */
export function columnOf(why) {
  if (why === 'a yes nobody gave' || why === 'the yes stands in another line') return 'yes';
  if (why === 'another thing' || why === 'trap: other_person') return 'other';

  return VALUE.has(why) ? 'value' : 'invented';
}

const empty = () => Object.fromEntries(COLUMNS.map((name) => [name, 0]));
const languageOf = (source) => (source.language.includes('-') ? 'mixed' : source.language);

/** Where a claim points, as a fact would say it. */
function placeOf(source, claim) {
  const line = source.lines[Number(/^L(\d+)$/.exec(claim.ref)?.[1]) - 1];

  return { quote: claim.quote, segment_index: line ? line.n - 1 : null, line_ref: line?.ref ?? claim.ref, page: line?.page };
}

/** @returns {{rows: Map<string, object>, lost: Map<string, number>, worst: object[], sheets: number}} */
export function table(sources, read) {
  const [rows, lost, worst] = [new Map(), new Map(), []];
  const add = (names, column) => names.forEach((name) => { (rows.get(name) ?? rows.set(name, empty()).get(name))[column] += 1; });
  const done = sources.filter((source) => read.facts[source.id]);
  for (const source of done) {
    const { answers, came } = compare(source, read.facts[source.id]);
    const language = languageOf(source);
    for (const { answer, is, yes } of answers.filter(({ answer }) => !answer.optional)) {
      const names = ['all', `in ${language}`, answer.kind];
      add(names, 'truth');
      if (is === 'right') add(names, 'right');
      if (is === 'missed' || is === 'elsewhere') {
        add(names, 'missed');
        const claims = read.said[source.id].filter((claim) => claim.kind === answer.kind && samePlace(source, answer, placeOf(source, claim)));
        const why = claims.length === 0 ? 'the reader did not say it' : claims.find((claim) => claim.why)?.why ?? (claims[0].use === 'now' ? 'twice or another place' : `use ${claims[0].use}`);
        lost.set(why, (lost.get(why) ?? 0) + 1);
      }
      if (answer.status === 'accepted') {
        add(['agreed'], 'truth');
        if (yes === 'right') add(['agreed'], 'right');
        if (yes === 'missed') add(['agreed'], 'missed');
      }
    }
    for (const { fact, is, why } of came) {
      if (is !== 'wrong') continue;
      const column = columnOf(why);
      add(['all', `in ${language}`, column === 'yes' ? 'agreed' : fact.kind], column);
      if (source.part !== 'locked') worst.push({ id: source.id, fact, why, cost: COSTS[column] });
    }
  }
  worst.sort((a, b) => b.cost - a.cost || a.id.localeCompare(b.id));

  return { rows, lost, worst, sheets: done.length };
}

/** Prices, dates, names, promises, agreements first: they cost most when they are wrong. */
const ORDER = ['all', 'in ar', 'in ur', 'in en', 'in mixed', 'price', 'payment', 'date', 'person', 'promise', 'agreed', 'scope', 'condition', 'quantity', 'place', 'other'];
const percent = (part, all) => (all === 0 ? '' : `${Math.round((100 * part) / all)}%`);

export function print({ rows, lost, worst, sheets }, read, most = 10) {
  const line = (cells) => cells.map((cell, at) => String(cell).padStart(at === 0 ? 0 : HEADS[at - 1].length + 6).padEnd(at === 0 ? 10 : 0)).join('');
  const out = [`${read.reader}, question ${read.version}, ${sheets} calls and papers`, '', line(['', ...HEADS])];
  for (const name of ORDER.filter((one) => rows.has(one))) {
    const row = rows.get(name);
    out.push(line([name, row.truth, `${row.right} ${percent(row.right, row.truth)}`, row.missed, row.value, row.invented, row.other, row.yes]));
  }
  const all = rows.get('all') ?? empty();
  const wrong = all.value + all.invented + all.other + all.yes;
  const [low, high] = range(all.right, all.right + wrong).map((one) => Math.round(100 * one));
  out.push('', `Of what was written down, ${percent(all.right, all.right + wrong)} is true (${all.right} of ${all.right + wrong}; between ${low} and ${high} of 100).`);
  out.push(`Missed because: ${[...lost].sort((a, b) => b[1] - a[1]).map(([why, n]) => `${why} ${n}`).join(', ') || 'nothing'}`);
  const gone = Object.entries(read.notRead ?? {});
  if (gone.length) out.push(`Not read: ${gone.map(([id, why]) => `${id} (${why})`).join(', ')}`);
  if (read.stopped) out.push(`STOPPED: ${read.stopped}. Every answer so far is kept; the same command goes on.`);
  if (read.cost?.asked) out.push(`Asked ${read.cost.asked} times: ${read.cost.in} + ${read.cost.out} tokens, ${Math.round(read.cost.seconds)} s; this key may use ${read.limit ?? '?'} tokens a minute.`);
  if (worst.length && most > 0) out.push('', `The ${Math.min(most, worst.length)} worst of ${worst.length} wrong lines:`);
  for (const { id, fact, why } of worst.slice(0, most)) {
    const value = fact.value ? `${fact.value.value}${fact.value.unit ? ` ${fact.value.unit}` : ''}${fact.value.per ? ` a ${fact.value.per}` : ''}` : 'no value';
    out.push(`  ${id} line ${fact.segment_index === null || fact.segment_index === undefined ? fact.line_ref : fact.segment_index + 1}, ${fact.kind} ${value}, ${fact.status}, about ${fact.topic ?? 'nothing'}: ${why} | ${fact.quote}`);
  }

  return out.join('\n');
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const [folder, file, ...words] = process.argv.slice(2);
  if (!folder || !file) {
    console.error('table.mjs <sheets folder> <read.json> [--worst=10]');
    process.exit(2);
  }
  const read = JSON.parse(readFileSync(file, 'utf8'));
  console.log(print(table(readAnswers(folder), read), read, Number(words.find((word) => word.startsWith('--worst='))?.slice(8) ?? 10)));
}
