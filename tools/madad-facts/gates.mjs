// The gates alone: what they do with true facts and with traps. No model, no key.
//   php tools/madad-facts/gates.php <vendor/autoload.php> <web folder> <answers folder> > gates.json
//   node tools/madad-facts/gates.mjs <answers folder> <gates.json> [--list]
//
// A true fact has to come out with its value, and with its yes when somebody said one. A trap has to stay in; of a false yes only the yes.
// Of the locked part only numbers are printed.

import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
import { compare, count, print, range, readAnswers } from './count.mjs';

const FALSE_YES = new Set(['yes_but', 'inshallah', 'echo', 'late_yes', 'other_yes', 'no_answer']);
const empty = () => ({ facts: 0, kept: 0, other: 0, dropped: 0, yes: 0, yesKept: 0, traps: 0, held: 0 });

/** @returns {{groups: Map<string, object>, why: Map<string, number>, lockedWhy: Map<string, number>, through: Map<string, number>, list: string[]}} */
export function table(sources, gates) {
  const groups = new Map();
  const [why, lockedWhy, through, list] = [new Map(), new Map(), new Map(), []];
  const add = (map, name) => map.set(name, (map.get(name) ?? 0) + 1);
  for (const source of sources) {
    const isLocked = source.part === 'locked';
    const language = source.language.includes('-') ? 'mixed' : source.language;
    const names = isLocked ? ['locked'] : ['open', `open, ${language}`, source.source === 'document' ? 'open, papers' : 'open, calls and voice notes'];
    const into = (change) => names.forEach((name) => change(groups.get(name) ?? groups.set(name, empty()).get(name)));
    const { facts, traps } = gates[source.id];
    for (const answer of source.facts.filter((one) => !one.optional)) {
      const { facts: came, dropped } = facts[answer.id];
      const reasons = Object.keys(dropped).join(' ') || 'nothing came';
      const seen = came.length ? compare({ ...source, facts: [answer], traps: [] }, came) : null;
      const row = seen?.answers[0] ?? null;
      const isKept = row?.is === 'right';
      into((sum) => { sum.facts += 1; sum.kept += isKept; sum.other += Boolean(row) && !isKept; sum.dropped += !row; sum.yes += answer.status === 'accepted'; sum.yesKept += row?.yes === 'right'; });
      const isYesGone = isKept && answer.status === 'accepted' && row.yes !== 'right';
      if (isKept && !isYesGone) continue;
      const word = row && !isKept ? seen.came[0].why : `${isYesGone ? 'yes: ' : ''}${reasons}`;
      add(isLocked ? lockedWhy : why, word);
      if (!isLocked) list.push(`${source.id} ${answer.id} ${source.lines[answer.n - 1].ref ?? `line ${answer.n}`} ${answer.kind}: ${word}`);
    }
    for (const trap of source.traps) {
      const came = traps[trap.id].facts;
      const isThrough = FALSE_YES.has(trap.reason) ? came.some((fact) => fact.status === 'accepted') : came.length > 0;
      into((sum) => { sum.traps += 1; sum.held += !isThrough; });
      if (!isThrough || isLocked) continue;
      add(through, trap.reason);
      list.push(`${source.id} ${trap.id} ${source.lines[trap.n - 1].ref ?? `line ${trap.n}`} ${trap.kind}: TRAP let through (${trap.reason})`);
    }
  }

  return { groups, why, lockedWhy, through, list };
}

const share = (part, all) => (all === 0 ? '-' : `${part} of ${all} (${range(part, all).map((p) => Math.round(p * 100)).join(' to ')}%)`);
const words = (map) => [...map].sort((a, b) => b[1] - a[1]).map(([word, n]) => `${word} ${n}`).join(', ');

export function printTable({ groups, why, lockedWhy, through }) {
  const lines = ['| | true facts kept | another value | dropped | yes kept | traps held |', '|---|---|---|---|---|---|'];
  for (const [name, s] of [...groups].sort(([a], [b]) => a.localeCompare(b))) lines.push(`| ${name} | ${share(s.kept, s.facts)} | ${s.other} | ${s.dropped} | ${share(s.yesKept, s.yes)} | ${share(s.held, s.traps)} |`);
  lines.push(`open, dropped by: ${words(why)}`, `open, traps let through: ${words(through) || 'none'}`);
  if (lockedWhy.size) lines.push(`locked, dropped by: ${words(lockedWhy)}`);

  return lines.join('\n');
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const [folder, file] = process.argv.slice(2).filter((arg) => !arg.startsWith('--'));
  if (!folder || !file) { console.error('gates.mjs <answers folder> <gates.json> [--list]'); process.exit(2); }
  const [sources, gates] = [readAnswers(folder), JSON.parse(readFileSync(file, 'utf8'))];
  const done = table(sources, gates);
  if (process.argv.includes('--list')) console.log(`${done.list.join('\n')}\n`);
  console.log(printTable(done));
  console.log(`\nAll true facts of a source claimed together:\n${print(count(sources, Object.fromEntries(Object.entries(gates).map(([id, one]) => [id, one.together.facts]))))}`);
}
