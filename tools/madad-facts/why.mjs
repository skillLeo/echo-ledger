// Why a fact of the sheet is not right in the file: one cause for each, from the kept answers, for nothing.
//   node tools/madad-facts/why.mjs <sheets folder> <read.json> [--list]
//
// read.json comes from real.php. The causes:
//   a  the model did not point at it
//   b  the model pointed at it and our code held it back (which rule)
//   c  the right fact stands in the file at another thing of the same call
//   d  another value, kind or person came
// Whether an answer of the sheet can be argued about says only a person who reads it: --list shows the line, what was claimed and what stands in the file.
// Only the open part is looked at.

import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
import { compare, readAnswers, samePlace } from './count.mjs';

export const CAUSES = { a: 'the model did not point at it', b: 'our code held it back', c: 'right, at another thing', d: 'another value, kind or person' };
const LANGUAGES = ['en', 'ar', 'ur', 'ur-Latn'];
const FALSE_YES = /^(a yes nobody gave|the yes stands in another line)$/;
const languageOf = ({ language }) => (LANGUAGES.includes(language) ? language : 'mixed');

/** @returns {{id: string, language: string, answer: object, cause: string, by: string, claims: object[], rows: object[]}[]} the facts of one call that are not right */
export function causes(source, rows, said = []) {
  const { answers, came } = compare(source, rows);
  const isKind = (answer, one) => [answer.kind, ...(answer.kind_ok ?? [])].includes(one.kind);

  return answers.filter(({ answer, is }) => !answer.optional && is !== 'right').flatMap(({ answer, is }) => {
    const places = [answer, ...(answer.again ?? [])];
    const isThere = (one) => places.some((place) => samePlace(source, place, one));
    const claims = said.filter((claim) => isThere({ quote: claim.quote, segment_index: Number(claim.ref.slice(1)) - 1 }));
    const there = came.filter((row) => isThere(row.fact));
    const mine = claims.filter((claim) => isKind(answer, claim));
    const wrong = there.filter((row) => row.is === 'wrong' && isKind(answer, row.fact));
    // Only the yes is not right: the fact itself is, and it is counted with the yes. The same rule as in end.mjs: the value has to be there as well.
    const isFact = ({ fact }) => fact.kind === answer.kind && samePlace(source, answer, fact) && fact.value?.value === answer.value?.value;
    if (is === 'wrong' && wrong.some((row) => FALSE_YES.test(row.why) && isFact(row))) return [];
    const at = (cause, by) => [{ id: source.id, language: languageOf(source), answer, cause, by, claims, rows: there.map((row) => ({ ...row.fact, is: row.is, why: row.why })) }];
    if (wrong.some((row) => row.why === 'another thing')) return at('c', 'another thing');
    if (wrong.length > 0) return at('d', wrong[0].why);
    if (mine.length > 0) return at('b', mine.find((claim) => claim.why)?.why ?? (is === 'elsewhere' ? 'at another line' : 'beside the others'));
    if (there.some((row) => row.is === 'wrong')) return at('d', `came as ${there.find((row) => row.is === 'wrong').fact.kind}`);
    if (claims.length > 0) return at('d', `claimed as ${claims[0].kind}`);

    return at('a', is === 'elsewhere' ? 'at another line' : 'nothing at its line');
  });
}

/** @returns {string} the table: cause, how many, for each language */
export function print(list) {
  const names = [...LANGUAGES, 'mixed'].filter((name) => list.some((one) => one.language === name));
  const row = (title, of) => `| ${[title, of.length, ...names.map((name) => of.filter((one) => one.language === name).length)].join(' | ')} |`;
  const out = [`| cause | all | ${names.join(' | ')} |`, `|${'---|'.repeat(names.length + 2)}`];
  for (const [cause, title] of Object.entries(CAUSES)) {
    const of = list.filter((one) => one.cause === cause);
    out.push(row(`${cause} ${title}`, of));
    const by = Map.groupBy(of, (one) => one.by);
    if (by.size > 1 || cause === 'b') for (const [why, some] of [...by].sort((a, b) => b[1].length - a[1].length)) out.push(row(`${cause}: ${why}`, some));
  }

  return [...out, row('all', list)].join('\n');
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const [folder, file] = process.argv.slice(2).filter((word) => !word.startsWith('--'));
  if (!folder || !file) { console.error('why.mjs <sheets folder> <read.json> [--list]'); process.exit(2); }
  const read = JSON.parse(readFileSync(file, 'utf8'));
  const sources = readAnswers(folder).filter((source) => source.part === 'open' && read.facts[source.id]);
  const list = sources.flatMap((source) => causes(source, read.facts[source.id], read.said?.[source.id]));
  if (process.argv.includes('--list')) {
    for (const { id, answer, cause, by, claims, rows } of list) {
      const { lines, topics } = sources.find((one) => one.id === id);
      console.log(`\n${id} ${answer.id} ${cause} (${by}) ${answer.kind} of "${answer.topic}" [${(topics[answer.topic]?.names ?? []).join(' / ')}]${answer.topic_ok ? ` or ${answer.topic_ok.join(', ')}` : ''} ${JSON.stringify(answer.value ?? null)}`);
      for (let n = Math.max(1, answer.n - 2); n <= Math.min(lines.length, answer.n + 1); n++) console.log(`   ${n === answer.n ? '>' : ' '} L${n} ${lines[n - 1].who}: ${lines[n - 1].text}`);
      console.log(`   sheet: ${answer.quote}`);
      for (const claim of claims) console.log(`   model: ${claim.kind} (${claim.use}) [${claim.topics.join(' / ')}]${claim.topic_kept ? '' : ' TOPIC NOT KEPT'}${claim.why ? ` DROPPED ${claim.why}` : ''}: ${claim.quote}`);
      for (const row of rows) console.log(`   file: ${row.kind} ${row.state} ${row.is} ${row.why} [${(row.topics ?? []).join(' / ')}] ${JSON.stringify(row.value ?? null)}: ${row.quote}`);
    }
    console.log('');
  }
  console.log(print(list));
}
