// Accept and Dismiss of a suggested fix on the recording page, also when an Improve made another version in between: the script
// of a page Pest rendered (PLAYER_PAGE), against a server that answers as ViewCaptureSession::decideFix does. Run by
// tests/Feature/Admin/FixesOfAnEarlierVersionTest.php; without a page it does nothing. All words are invented.
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';

const file = process.env.PLAYER_PAGE;
const html = file ? readFileSync(file, 'utf8') : '';
const skip = ! file;

/** The player's x-data as the browser reads the attribute: up to its closing quote, entities decoded. */
function playerSource() {
    const from = html.indexOf('x-data="', html.indexOf('class="el-player"')) + 'x-data="'.length;
    const raw = html.slice(from, html.indexOf('"', from));
    return raw.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
}

const line = (text) => ({ speaker: 'Me', channel: 1, start_ms: 0, end_ms: 2000, text, words: [], uncertain: false, check: null, mended: null });
const fix = (from, to) => ({ id: 0, line: 0, from, to, reason: 'name' });
const plain = (value) => JSON.parse(JSON.stringify(value));

/** The page of a person who reads version v1, and what the server says when they decide. */
function player(answer) {
    const calls = [];
    const p = vm.runInNewContext('(' + playerSource() + ')', {
        $wire: { async decideFix(...sent) { calls.push(sent); return answer(p); } },
        window: { scrollBy() {} }, setTimeout() {}, cancelAnimationFrame() {}, console,
    });
    p.$refs = {};
    p.$nextTick = (then) => then();
    p.load({ ...plain(p.d), id: 'v1', segments: [line('Hello acme limited.')], suggestions: [fix('acme limited', 'Acme Ltd')] });
    return { p, calls };
}
const says = (p) => [p.d.segments[0].text, p.suggFor(0).map((s) => s.to), p.error, p.deciding];

test('Accept tells the server which version is on the screen, and shows what comes back', { skip }, async () => {
    const { p, calls } = player((p) => ({ ...plain(p.d), segments: [line('Hello Acme Ltd.')], suggestions: [] }));
    await p.decide(0, true);
    assert.deepEqual(plain(calls), [[0, true, 'v1']]);
    assert.deepEqual(plain(says(p)), ['Hello Acme Ltd.', [], null, null]);
});

test('with another version by now the page shows that one and why nothing was decided, and the next Accept is for it', { skip }, async () => {
    const { p, calls } = player((p) => ({ ...plain(p.d), id: 'v2', segments: [line('Hello Acme Ltd, fourteen thousand.')], suggestions: [fix('fourteen', 'forty')], error: 'That suggestion is no longer open.' }));
    await p.decide(0, true);
    assert.deepEqual(plain(says(p)), ['Hello Acme Ltd, fourteen thousand.', ['forty'], 'That suggestion is no longer open.', null]);
    await p.decide(0, false);
    assert.deepEqual(plain(calls), [[0, true, 'v1'], [0, false, 'v2']]);
});

test('a refusal without a state leaves the page as it is', { skip }, async () => {
    const { p } = player(() => ({ error: 'Only a finished transcript can be changed.' }));
    await p.decide(0, true);
    assert.deepEqual(plain(says(p)), ['Hello acme limited.', ['Acme Ltd'], 'Only a finished transcript can be changed.', null]);
});
