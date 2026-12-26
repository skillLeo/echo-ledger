// The paid measurement of a page (tools/madad-page): what it may cost, and where the key goes. The company is a stand-in on this computer.
//   node --test tools/madad-page.test.mjs

import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { existsSync, mkdtempSync, readdirSync, readFileSync, rmSync } from 'node:fs';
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
  const company = createServer((request, response) => {
    let body = '';
    request.on('data', (part) => (body += part)).on('end', () => {
      const question = JSON.parse(body);
      asked.push({ key: request.headers['x-api-key'], model: question.model });
      const ids = [...question.messages[0].content.matchAll(/^\{"id":"(p\d+)"/gm)].map(([, id]) => id);
      const languages = Object.keys(question.output_config.format.schema.properties.lines.items.properties).filter((name) => name.length === 2 && name !== 'id');
      const says = 'missing' in question.output_config.format.schema.properties
        ? { lines: ids.map((id) => ({ id, same: true })), missing: [], work: null, talked: [] }
        : { lines: ids.map((id) => ({ id, ...Object.fromEntries(languages.map((language) => [language, { label: 'It', text: '' }])) })) };
      response.writeHead(status, { 'Content-Type': 'application/json' });
      response.end(JSON.stringify(status === 200 ? { id: 'm', type: 'message', role: 'assistant', model: question.model, stop_reason: 'end_turn', stop_sequence: null,
        content: [{ type: 'text', text: JSON.stringify(says) }], usage: { input_tokens: 1000, output_tokens: 100 } } : { type: 'error', error: { type: 'billing_error', message: 'no' } }));
    });
  });
  const run = (most, key = KEY) => new Promise((resolve) => {
    const program = spawn('sh', [join(root, 'tools/madad-page/real.sh'), 'short', String(most), '--only=short-en-01,short-en-20,short-ar-1', `--server=http://127.0.0.1:${company.address().port}`],
      { env: { ...process.env, REAL_FOLDER: folder, MADAD_CLAUDE_TEST_KEY: key } });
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
  test('sends the key to the company only', () => {
    assert.ok(asked.every(({ key }) => key === KEY));
    for (const name of readdirSync(folder, { recursive: true })) {
      if (name.endsWith('.json')) assert.doesNotMatch(readFileSync(join(folder, name), 'utf8'), new RegExp(KEY));
    }
  });
});
