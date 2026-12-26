// The script of "Your rules" (resources/views/livewire/madad/own-rules.blade.php, x-data) run in Node beside a server that
// answers when the test lets it, as on a slow net. node --test tests/js/own-rules.test.mjs (Pest runs it: OwnRulesPageTest).
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/livewire/madad/own-rules.blade.php', import.meta.url), 'utf8');
const source = blade.split('x-data="')[1].split('"\n')[0];
assert.ok(source.startsWith('{') && source.trimEnd().endsWith('}') && ! /\{\{|\{!!|@js\(/.test(source), 'the script stands in x-data, without Blade in it');

const WHOLE = { whole: true, op: true, kind: true, says: [] };

/** The part of the page, and its server: `answer()` gives the next press its answer, `calls` is what was sent. */
function rules() {
    const waiting = [];
    const calls = [];
    const $wire = new Proxy({}, { get: (_, name) => (...sent) => { calls.push([name, ...sent]); return new Promise((answer) => waiting.push(answer)); } });
    const part = vm.runInNewContext(`(${source})`);
    Object.assign(part, { $wire, $root: { dataset: { failed: 'NOT SAVED' } }, $refs: { field: { focus() {} } }, $nextTick: (then) => then() });
    const settle = () => new Promise((done) => setImmediate(done));

    return {
        part, calls,
        type(text) { part.text = text; part.typed(); },
        async answer(what) { waiting.shift()(what); await settle(); },
    };
}

test('a saved rule leaves an empty field', async () => {
    const { part, calls, type, answer } = rules();
    type(' Not below 4,500 SAR ');
    part.save();
    await answer(WHOLE);
    await answer({ done: true });
    assert.deepEqual(calls, [['read', 'Not below 4,500 SAR'], ['add', 'Not below 4,500 SAR', null, null]]);
    assert.deepEqual([part.text, part.wrong, part.busy], ['', '', false]);
});

test('the next rule, typed while the first one is saved, stays and is saved as one of its own', async () => {
    const { part, calls, type, answer } = rules();
    type('Not below 4,500 SAR');
    part.save();
    await answer(WHOLE);
    type('Never on a Friday');
    await answer({ done: true });
    assert.deepEqual([part.text, part.asks, part.wrong], ['Never on a Friday', null, '']);
    part.save();
    await answer(WHOLE);
    await answer({ done: true });
    assert.deepEqual(calls.at(-1), ['add', 'Never on a Friday', null, null]);
    assert.equal(part.text, '');
});

test('the same while its words are still being read', async () => {
    const { part, calls, type, answer } = rules();
    type('Not below 4,500 SAR');
    part.save();
    type('Never on a Friday');
    await answer(WHOLE);
    await answer({ done: true });
    assert.deepEqual(calls.at(-1), ['add', 'Not below 4,500 SAR', null, null]);
    assert.equal(part.text, 'Never on a Friday');
});

test('a question about the first rule is not asked about the words that were typed since', async () => {
    const { part, calls, type, answer } = rules();
    type('The garden');
    part.save();
    type('Never on a Friday');
    await answer({ whole: false, op: false, kind: false, says: ['WHAT IS IT?'] });
    assert.deepEqual([part.text, part.asks, part.wrong, calls.length], ['Never on a Friday', null, 'NOT SAVED', 1]);
});

test('the next rule, typed while a change is saved, is no second change of the same rule', async () => {
    const { part, calls, type, answer } = rules();
    part.fix('R1');
    await answer({ text: 'Not below 4,500 SAR', seen: 'S1' });
    type('Not below 4,800 SAR');
    part.save();
    await answer(WHOLE);
    type('Never on a Friday');
    await answer({ done: true });
    assert.deepEqual(calls.at(-1), ['change', 'R1', 'S1', 'Not below 4,800 SAR', null, null]);
    assert.deepEqual([part.text, part.fixes], ['Never on a Friday', null]);
});

test('a refused rule keeps its words and says why', async () => {
    const { part, type, answer } = rules();
    type('Not less than a fair price');
    part.save();
    await answer(WHOLE);
    await answer({ why: 'WRITE A NUMBER' });
    assert.deepEqual([part.text, part.wrong, part.busy], ['Not less than a fair price', 'WRITE A NUMBER', false]);
});

test('a rule that is gone is one line, and its new words can be added again', async () => {
    const gone = { why: 'GONE', gone: true };
    const { part, calls, type, answer } = rules();
    part.show('R1', 'S1');
    await answer(gone);
    assert.deepEqual([part.known('R1', 'S1'), Object.keys(part.seen), part.wrong], [null, [], 'GONE']);
    part.fix('R1');
    await answer(gone);
    assert.deepEqual([part.text, part.fixes, part.wrong], ['', null, 'GONE']);

    part.fix('R2');
    await answer({ text: 'Not below 4,500 SAR', seen: 'S2' });
    type('Not below 4,800 SAR');
    part.save();
    await answer(WHOLE);
    await answer(gone);
    assert.deepEqual([part.text, part.fixes, part.wrong], ['Not below 4,800 SAR', null, 'GONE']);
    part.save();
    await answer(WHOLE);
    assert.deepEqual(calls.at(-1), ['add', 'Not below 4,800 SAR', null, null]);
});
