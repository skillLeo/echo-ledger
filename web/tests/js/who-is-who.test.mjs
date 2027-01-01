// "Who is who?" on the recording page, after another version of the text took the place of the one with the names: the script
// of a page Pest rendered (PLAYER_PAGE), against a server that answers as ViewCaptureSession::nameVoice does. Run by
// tests/Feature/Admin/WhoIsWhoTest.php; without a page it does nothing. All words are invented.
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

const plain = (value) => JSON.parse(JSON.stringify(value));

/**
 * The page as it was served, and what the server says to each press. Once it is drawn anew, the keyboard is given to what is
 * there: the next voice's button, which takes it only when it is not disabled any more, or the transcript.
 */
function player(answer) {
    const calls = [], focused = [];
    const p = vm.runInNewContext('(' + playerSource() + ')', {
        $wire: { async nameVoice(...sent) { calls.push(sent); return answer(p, sent); } },
        window: { scrollBy() {} }, setTimeout() {}, cancelAnimationFrame() {}, console,
    });
    const open = () => (p.d.who ? p.d.who.voices.map((v) => v.label) : []);
    const button = (voice) => ({ focus: () => { if (! p.naming) focused.push(voice); } });
    p.$root = { querySelector: () => (open().length ? button(open()[0]) : null), focus: () => focused.push('the transcript') };
    p.$refs = {};
    p.$nextTick = (then) => then();
    const press = p.nameVoice;
    /** The button that is pressed stays on the page while its voice has no name. */
    p.nameVoice = function (voice, name) {
        const there = open().includes(voice);
        this.$el = { get isConnected() { return there && open().includes(voice); }, focus: () => focused.push('the same button') };
        return press.call(this, voice, name);
    };
    return { p, calls, focused };
}
/** As the server: the voice has its name, and only the others are asked about. */
const named = (p, [voice, name]) => {
    const voices = p.d.who.voices.filter((v) => v.label !== voice);
    const next = { ...plain(p.d), speaker_names: { ...p.d.speaker_names, [voice]: name }, who: { ...p.d.who, voices } };
    if (! voices.length) delete next.who;
    return next;
};
const reads = (p) => p.d.segments.map((s) => p.name(s));

test('the page opens with the question: every voice without a name, the names of the version before beside it', { skip }, () => {
    const { p } = player(named);
    assert.deepEqual(plain(p.d.who.voices.map((v) => v.label)), ['Speaker 2', 'Speaker 1']);
    assert.deepEqual(plain(p.d.who.names), ['Ahmed', 'Sara']);
    assert.deepEqual(plain(reads(p)), ['Speaker 2', 'Speaker 2', 'Speaker 1']);
});

test('one press names one voice, in the version on the screen; the keyboard goes on with the next one, and then with the transcript', { skip }, async () => {
    const { p, calls, focused } = player(named);
    await p.nameVoice('Speaker 2', 'Ahmed');
    assert.deepEqual(plain(calls), [['Speaker 2', 'Ahmed', p.d.id]]);
    assert.deepEqual(plain(reads(p)), ['Ahmed', 'Ahmed', 'Speaker 1']);
    assert.deepEqual(focused, ['Speaker 1']);

    await p.nameVoice('Speaker 1', 'Sara');
    assert.deepEqual(plain(reads(p)), ['Ahmed', 'Ahmed', 'Sara']);
    assert.equal(p.d.who, undefined);
    assert.deepEqual(focused, ['Speaker 1', 'the transcript']);
    assert.equal(p.naming, false);
});

test('Not sure sends no voice and no name', { skip }, async () => {
    const { p, calls } = player((p) => { const next = plain(p.d); delete next.who; return next; });
    await p.nameVoice(null, null);
    assert.deepEqual(plain(calls), [[null, null, p.d.id]]);
    assert.deepEqual(plain(reads(p)), ['Speaker 2', 'Speaker 2', 'Speaker 1']);
});

test('a second press waits for the first one: two fast ones do not name two voices by accident', { skip }, async () => {
    const { p, calls } = player(named);
    await Promise.all([p.nameVoice('Speaker 2', 'Ahmed'), p.nameVoice('Speaker 1', 'Ahmed')]);
    assert.equal(calls.length, 1);
});

test('with another version by now the page shows that one and why nothing was saved', { skip }, async () => {
    const { p } = player((p) => { const next = { ...plain(p.d), id: 'v1', speaker_names: { 'Speaker 2': 'Ahmed' }, error: 'Nothing was changed.' }; delete next.who; return next; });
    await p.nameVoice('Speaker 1', 'Sara');
    assert.deepEqual([p.d.id, p.error, p.d.who], ['v1', 'Nothing was changed.', undefined]);
});

test('without an answer the question stays, and says that it was not saved', { skip }, async () => {
    const { p, focused } = player(() => { throw new Error('offline'); });
    await p.nameVoice('Speaker 2', 'Ahmed');
    assert.deepEqual(focused, ['the same button']);
    assert.match(p.error, /could not be saved/);
    assert.equal(p.d.who.voices.length, 2);
    assert.equal(p.naming, false);
});
