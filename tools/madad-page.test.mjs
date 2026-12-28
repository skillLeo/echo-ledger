// The paid measurement of a page (tools/madad-page): what it may cost, and where the key goes. The company is a stand-in on this computer.
//   node --test tools/madad-page.test.mjs

import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createHash } from 'node:crypto';
import { copyFileSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { after, before, describe, test } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));
const KEY = 'sk-pretend-0123456789';
const canRun = existsSync(join(root, 'web/vendor/autoload.php'));

describe('the paid measurement of a page', { skip: canRun ? false : 'the packages of web/ are not here' }, () => {
  const asked = [];
  const folder = mkdtempSync(join(tmpdir(), 'madad-page-'));
  let status = 200;
  let saysOfBoth = () => 'yes';
  const company = createServer((request, response) => {
    let body = '';
    request.on('data', (part) => (body += part)).on('end', () => {
      const question = JSON.parse(body);
      asked.push({ key: request.headers['x-api-key'], model: question.model });
      const ids = [...question.messages[0].content.matchAll(/^\{"id":"(p\d+)"/gm)].map(([, id]) => id);
      const languages = Object.keys(question.output_config.format.schema.properties.lines.items.properties).filter((name) => name.length === 2 && name !== 'id');
      const says = 'missing' in question.output_config.format.schema.properties
        ? { lines: ids.map((id) => ({ id, is: 'same', both: saysOfBoth(question.messages[0].content, id) })), missing: [], work: null, talked: [] }
        : { lines: ids.map((id) => ({ id, ...Object.fromEntries(languages.map((language) => [language, { label: 'It', text: '' }])) })) };
      response.writeHead(status, { 'Content-Type': 'application/json' });
      response.end(JSON.stringify(status === 200 ? { id: 'm', type: 'message', role: 'assistant', model: question.model, stop_reason: 'end_turn', stop_sequence: null,
        content: [{ type: 'text', text: JSON.stringify(says) }], usage: { input_tokens: 1000, output_tokens: 100 } } : { type: 'error', error: { type: 'billing_error', message: 'no' } }));
    });
  });
  const closed = join(folder, 'closed-set');
  const run = (most, key = KEY, which = 'short') => new Promise((resolve) => {
    const program = spawn('sh', [join(root, 'tools/madad-page/real.sh'), which, String(most), '--only=short-en-01,short-en-20,short-ar-1', `--server=http://127.0.0.1:${company.address().port}`],
      { env: { ...process.env, REAL_FOLDER: folder, CLOSED_CALLS: closed, MADAD_CLAUDE_TEST_KEY: key } });
    let text = '';
    for (const pipe of [program.stdout, program.stderr]) pipe.on('data', (part) => (text += part));
    program.on('close', () => resolve(text));
  });
  const answers = () => join(folder, 'page/short/answers');
  before(() => new Promise((resolve) => company.listen(0, '127.0.0.1', resolve)));
  after(() => { company.close(); rmSync(folder, { recursive: true, force: true }); });

  test('asks nothing when the next question could cost more than is allowed', async () => {
    assert.match(await run(0.05), /STOPPED: The highest cost is near/);
    assert.equal(asked.length, 0);
  });
  test('leaves nothing in the books of a question that was refused, and stops at once', async () => {
    status = 402;
    const text = await run(3);
    status = 200;
    assert.match(text, /STOPPED: The company says 402 \(billing_error\)/);
    assert.equal(asked.length, 1);
    assert.deepEqual(readdirSync(answers()).filter((name) => name.endsWith('.json')), []);
  });
  test('asks each question once, and counts it again for nothing and without a key', async () => {
    asked.length = 0;
    const first = await run(3);
    const questions = asked.length;
    assert.ok(questions >= 4, first);
    assert.match(first, /calls +3\n/);
    assert.doesNotMatch(first, /STOPPED/);
    assert.match(await run(3), /calls +3\n/);
    assert.match(await run(0, ''), /calls +3\n/);
    assert.equal(asked.length, questions);
  });
  test('asks nothing about a sealed set with another sheet in it, and prints only numbers of a whole one', async () => {
    mkdirSync(join(closed, 'open'), { recursive: true });
    const name = readdirSync(join(root, 'tools/madad-facts/short/open')).find((file) => file.startsWith('short-en-01'));
    copyFileSync(join(root, 'tools/madad-facts/short/open', name), join(closed, 'open', name));
    writeFileSync(join(closed, 'SEAL'), `${'0'.repeat(64)}  open/${name}\n`);
    asked.length = 0;
    assert.match(await run(3, KEY, 'closed'), /not those of their SEAL: nothing was asked/);
    assert.equal(asked.length, 0);

    writeFileSync(join(closed, 'SEAL'), `${createHash('sha256').update(readFileSync(join(closed, 'open', name))).digest('hex')}  open/${name}\n`);
    const text = await run(3, KEY, 'closed');
    assert.match(text, /^Sealed: [0-9a-f]{64}$/m);
    assert.match(text, /calls +1\n/);
    assert.match(text, /one tap +\d+\n/);
    // What its owner has to do: every tap, how much that is in one call, and what went to the list because nobody said yes.
    const [taps, middle, most, talk] = [/^taps +(\d+)$/m, /^taps, a call +middle (\d+\.\d), most \d+$/m, /^taps, a call +middle \d+\.\d, most (\d+)$/m, /^nobody said yes +(\d+)$/m].map((one) => Number(text.match(one)?.[1]));
    assert.deepEqual([middle, most], [taps, taps], text);
    assert.ok(taps >= Number(text.match(/^questions +(\d+)$/m)[1]) && talk === 0, text);
    assert.match(text, /^lines with a question, a call +middle \d+\.\d, most \d+$/m);
    assert.match(text, /^agreed, only there +0$/m);
    assert.doesNotMatch(text, /short-en|left out:|LOOK|\.json/);
  });
  test('counts which lines in two languages the second reader holds back, and that a yes of it is no cover', async () => {
    const count = (text, group) => text.match(new RegExp(`^${group} +(\\d+) of (\\d+) held back(.*)$`, 'm'))?.slice(1);
    asked.length = 0;
    const all = await run(3, KEY, 'both');
    const questions = asked.length;
    assert.ok(questions >= 2 && questions <= 4, all);
    assert.deepEqual(count(all, 'code sees nothing, and they differ').slice(0, 2), ['0', '12'], all);
    assert.match(count(all, 'code sees nothing, and they differ')[2], /not as it should be: R01 /);
    assert.deepEqual(count(all, 'more that are right'), ['0', '20', '']);
    assert.match(await run(0, '', 'both'), /0 of 12 held back/);
    assert.equal(asked.length, questions);
    // The same answers are kept, so another way to answer needs an empty folder.
    rmSync(join(folder, 'page/both'), { recursive: true });
    saysOfBoth = () => 'no';
    const none = await run(3, KEY, 'both');
    saysOfBoth = () => 'yes';
    assert.deepEqual(count(none, 'more that differ'), ['12', '12', '']);
    assert.match(none, /^US\$0\.\d+ in this folder\.$/m);
  });
  test('sends the key to the company only', () => {
    assert.ok(asked.every(({ key }) => key === KEY));
    for (const name of readdirSync(folder, { recursive: true })) {
      if (name.endsWith('.json')) assert.doesNotMatch(readFileSync(join(folder, name), 'utf8'), new RegExp(KEY));
    }
  });
});
