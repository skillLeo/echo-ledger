// The facts that came out of papers (more.php papers), beside the sheets written by hand, with the rules of count.mjs.
//   node tools/madad-facts/papers.mjs <sheets folder> <read.json>
// Only the open part is read, and of it only the papers that were read.

import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { count, print } from './count.mjs';

const [folder, at] = process.argv.slice(2);
if (!folder || !at) { console.error('papers.mjs <sheets folder> <read.json>'); process.exit(2); }
const read = JSON.parse(readFileSync(at, 'utf8'));
const open = readdirSync(join(folder, 'open')).filter((name) => name.endsWith('.json')).sort().map((name) => ({ part: 'open', ...JSON.parse(readFileSync(join(folder, 'open', name), 'utf8')) }));
const papers = open.filter((sheet) => sheet.source === 'document');
const done = count(papers.filter((sheet) => read.facts[sheet.id]), read.facts);
const all = done.groups.get('all') ?? { right: 0, answers: 0 };
const pages = Object.keys(read.facts).reduce((sum, id) => sum + read.pages[id], 0);

console.log(print(done));
console.log(`\nfacts right: ${all.right} of ${all.answers} (${((100 * all.right) / Math.max(1, all.answers)).toFixed(1)} of 100, the goal is 95)`);
console.log(`papers read: ${Object.keys(read.facts).length} of ${papers.length}, ${pages} pages as the price counts them${Object.entries(read.notRead).map(([id, why]) => `; ${id} not read: ${why}`).join('')}`);
console.log(`paid: US$${read.cost.usd.toFixed(4)} for ${read.cost.questions} questions${pages && !Object.keys(read.notRead).length ? `, US$${(read.cost.usd / pages).toFixed(4)} a page (the product says 0.03)` : ''}; seconds together ${read.cost.seconds.toFixed(0)}`);
for (const [id, note] of Object.entries(read.notes)) console.log(`${id}: the product says "${note}" of it`);
if (read.cost.stopped) console.log(`STOPPED: ${read.cost.stopped}`);
console.log(`\n${done.list.join('\n')}`);
