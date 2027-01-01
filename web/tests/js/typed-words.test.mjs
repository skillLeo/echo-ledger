// A line corrected on the recording page while somebody else corrects it too, or an Improve finishes: the script of a page Pest
// rendered (PLAYER_PAGE), against a server that answers as ViewCaptureSession::saveSegment does. The newer words stand in the
// line, and what was typed waits under it until the person decides. Run by tests/Feature/Admin/AdminTranscriptPlayerTest.php;
// without a page it does nothing. All words are invented.
import { readFileSync } from 'node:fs';
import { beforeEach, test } from 'node:test';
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

const clean = (text) => text.replace(/\s+/g, ' ').trim();
const line = (text, start, end) => ({ speaker: 'Me', channel: 1, start_ms: start, end_ms: end, text, words: [], uncertain: false, check: null, mended: null });
const plain = (value) => JSON.parse(JSON.stringify(value));
let server, p, seen;

/** The recording as the server has it, and the page of one person who reads it. */
beforeEach(() => {
    if (skip) return;
    server = {
        version: 'v1', answer: null, calls: [], offline: false,
        versions: { v1: [line('The price is 4,000.', 0, 4000), line('We need it by friday.', 4000, 9000), line('Good bye.', 9000, 10000)] },
        state() { return plain({ ...p.d, id: this.version, segments: this.versions[this.version] }); },
        async saveSegment(i, text, was, shown) {
            this.calls.push([i, text, was, shown]);
            if (this.answer) await this.answer;
            if (this.offline) throw new Error('offline');
            const lines = this.versions[this.version];
            if (shown !== this.version) return { ...this.state(), clash: true };
            if (! clean(text)) return { error: 'A segment cannot be empty.' };
            if (clean(was) !== clean(lines[i].text) && clean(text) !== clean(lines[i].text)) return { ...this.state(), clash: true };
            lines[i] = { ...lines[i], text: clean(text) };
            return { ...this.state(), learn: [{ from: was, to: text, client_name: 'Acme' }], vocab: [] };
        },
    };
    p = vm.runInNewContext('(' + playerSource() + ')', { $wire: server, window: { scrollBy() {} }, setTimeout() {}, cancelAnimationFrame() {}, console });
    seen = [];
    p.$refs = { list: { querySelector: (q) => ({ scrollIntoView: () => seen.push(q) }) } };
    // By the next tick the field it began in can be gone, and Alpine finds no $refs from there any more.
    p.$nextTick = (then) => { const refs = p.$refs; p.$refs = {}; then(); p.$refs = refs; };
    p.editing = true;
    p.load(server.state());
});

/** What somebody else does meanwhile, on another device or in another tab. */
const elsewhere = (i, text) => { server.versions[server.version][i].text = text; };
const improved = () => {
    server.version = 'v2';
    server.versions.v2 = [line('Hello.', 0, 1000), line('The price is four thousand.', 1000, 4200), line('We need it by Friday morning.', 4200, 6000), line('At the latest.', 6000, 9000), line('Goodbye.', 9000, 10000)];
};
/** The fields as the person sees them, and the box under each line. */
const fields = () => p.d.segments.map((s, i) => p.draft(i));
const waiting = () => p.d.segments.flatMap((s, i) => plain(p.waiting(i)).map((w) => [i, w.text]));
/** Types in a line and leaves it, as a person does. */
const edit = async (i, text) => { p.type(i, text); await p.save(i, text); };

test('a correction goes to the server with the words it was typed over, and the version they stand in', { skip }, async () => {
    await edit(0, 'The price is 5,000.');
    assert.deepEqual(server.calls, [[0, 'The price is 5,000.', 'The price is 4,000.', 'v1']]);
    assert.deepEqual([fields()[0], waiting(), p.learn.length, p.saving], ['The price is 5,000.', [], 1, null]);
    // The next one in the same line is over the first one: nobody else changed it.
    await edit(0, 'The price is 6,000.');
    assert.deepEqual(server.calls[1], [0, 'The price is 6,000.', 'The price is 5,000.', 'v1']);
    assert.deepEqual([fields()[0], waiting()], ['The price is 6,000.', []]);
});

test('the same line on two devices: the newer words stand in it, the typed ones wait under it', { skip }, async () => {
    elsewhere(0, 'The price is 5,000.');
    p.learn = [{ from: 'a', to: 'b' }];
    await edit(0, 'The price is 6,000.');
    assert.equal(server.versions.v1[0].text, 'The price is 5,000.');
    assert.deepEqual([fields()[0], waiting(), p.error, p.saving], ['The price is 5,000.', [[0, 'The price is 6,000.']], null, null]);
    assert.equal(p.learn.length, 1, 'the question about an earlier line stays');
    assert.equal(seen.length, 1, 'the box comes into sight');
});

test('Try again goes over the newer words, and a third change in between is found again', { skip }, async () => {
    elsewhere(0, 'The price is 5,000.');
    await edit(0, 'The price is 6,000.');
    elsewhere(0, 'The price is 5,500.');
    await p.again(p.waiting(0)[0]);
    assert.deepEqual(server.calls.at(-1), [0, 'The price is 6,000.', 'The price is 5,000.', 'v1']);
    assert.deepEqual([server.versions.v1[0].text, fields()[0], waiting()], ['The price is 5,500.', 'The price is 5,500.', [[0, 'The price is 6,000.']]]);
    await p.again(p.waiting(0)[0]);
    assert.deepEqual([server.versions.v1[0].text, fields()[0], waiting(), server.calls.length], ['The price is 6,000.', 'The price is 6,000.', [], 3]);
});

test('Discard drops the typed words and sends nothing', { skip }, async () => {
    elsewhere(0, 'The price is 5,000.');
    await edit(0, 'The price is 6,000.');
    p.drop(p.waiting(0)[0]);
    assert.deepEqual([fields()[0], waiting(), server.calls.length], ['The price is 5,000.', [], 1]);
});

test('an untouched line follows the words of now, and leaving it sends nothing', { skip }, async () => {
    elsewhere(1, 'We need it by Friday.');
    await edit(0, 'The price is 5,000.');
    assert.equal(fields()[1], 'We need it by Friday.');
    // The field has the words as the browser keeps them; also those of an engine that begins a line with a space.
    await p.save(1, 'We need it by Friday.');
    elsewhere(2, ' Good\r\n bye.');
    p.load(server.state());
    await p.save(2, ' Good\n bye.');
    assert.deepEqual([server.calls.length, waiting()], [1, []]);
});

test('typed back, or typed as it stands by now: nothing to save', { skip }, async () => {
    await edit(0, 'The price is 4,000. ');
    p.type(0, 'The price is 5,000.');
    elsewhere(0, 'The price is 5,000.');
    p.load(server.state());
    await p.save(0, 'The price is 5,000.');
    assert.deepEqual([server.calls.length, fields()[0], waiting()], [0, 'The price is 5,000.', []]);
    // A double space taken out is a correction, as before.
    elsewhere(1, 'We  need it.');
    p.load(server.state());
    await edit(1, 'We need it.');
    assert.equal(server.versions.v1[1].text, 'We need it.');
});

test('what is typed in one line stays while the answer to another one comes', { skip }, async () => {
    let answer;
    server.answer = new Promise((done) => { answer = done; });
    const first = edit(0, 'The price is 5,000.');
    p.type(1, 'We need it by Fri');
    elsewhere(1, 'We need it today.');
    answer();
    await first;
    assert.deepEqual([fields(), waiting()], [['The price is 5,000.', 'We need it by Fri', 'Good bye.'], []]);
    // It was typed over the old words, so the new ones are found.
    await edit(1, 'We need it by Friday.');
    assert.deepEqual(server.calls.at(-1).slice(1, 3), ['We need it by Friday.', 'We need it by friday.']);
    assert.deepEqual([fields()[1], waiting()], ['We need it today.', [[1, 'We need it by Friday.']]]);
});

test('a better version by now: the typed words wait under its line at the same moment', { skip }, async () => {
    improved();
    await edit(1, 'We need it by Monday.');
    assert.deepEqual(server.calls, [[1, 'We need it by Monday.', 'We need it by friday.', 'v1']]);
    assert.equal(p.d.id, 'v2');
    // The old line went from 0:04 to 0:09, its middle is 0:06.5: "At the latest." began last before it.
    assert.deepEqual(waiting(), [[3, 'We need it by Monday.']]);
    assert.deepEqual(fields(), server.versions.v2.map((s) => s.text));
    assert.equal(seen.length, 1);
    // Nothing goes by itself. Try again sends it to that version and that line, over what stands there.
    assert.equal(server.calls.length, 1);
    await p.again(p.waiting(3)[0]);
    assert.deepEqual(server.calls.at(-1), [3, 'We need it by Monday.', 'At the latest.', 'v2']);
    assert.deepEqual([server.versions.v2[3].text, server.versions.v2[1].text, waiting()], ['We need it by Monday.', 'The price is four thousand.', []]);
});

test('a better version comes while a line is typed in: the words move to the same moment there', { skip }, async () => {
    p.type(0, 'The price is 5,0');
    improved();
    p.load(server.state());
    assert.deepEqual([waiting(), fields()[0], server.calls.length, seen.length], [[[1, 'The price is 5,0']], 'Hello.', 0, 1]);
    // Leaving the field, which shows another sentence by now, sends nothing.
    await p.save(0, 'Hello.');
    assert.equal(server.calls.length, 0);
    // And back again ("Use this version"): under the same moment of the first one.
    server.version = 'v1';
    p.load(server.state());
    assert.deepEqual(waiting(), [[0, 'The price is 5,0']]);
});

test('a better version comes while a line has the keyboard: nothing changes under the hands, all that is typed waits after it', { skip }, async () => {
    p.field = 0;
    p.type(0, 'The price is 7');
    improved();
    p.load(server.state());
    assert.deepEqual([p.d.id, fields()[0], waiting()], ['v1', 'The price is 7', []]);
    // The person types on, in the same field; then another line gets the keyboard at once.
    p.type(0, 'The price is 7,000 and not a rupee more.');
    const left = p.leave(0, 'The price is 7,000 and not a rupee more.');
    p.field = 2;
    await left;
    assert.deepEqual(server.calls, [[0, 'The price is 7,000 and not a rupee more.', 'The price is 4,000.', 'v1']]);
    assert.deepEqual([p.d.id, waiting()], ['v1', [[0, 'The price is 7,000 and not a rupee more.']]]);
    await p.leave(2, 'Good bye.');
    assert.deepEqual([p.d.id, fields(), waiting()], ['v2', server.versions.v2.map((s) => s.text), [[1, 'The price is 7,000 and not a rupee more.']]]);
    assert.deepEqual([server.calls.length, server.versions.v2[0].text, p.held], [1, 'Hello.', null]);
});

test('a line that is only looked at holds a better version back no longer than it has the keyboard', { skip }, async () => {
    p.field = 1;
    improved();
    p.load(server.state());
    assert.equal(p.d.id, 'v1');
    await p.leave(1, 'We need it by friday.');
    assert.deepEqual([p.d.id, server.calls.length, waiting()], ['v2', 0, []]);
    // The own version's news are shown at once; and when it is the recording's again meanwhile, the other one comes no more.
    p.field = 1;
    server.version = 'v1';
    p.load(server.state());
    server.version = 'v2';
    elsewhere(0, 'Hello there.');
    p.load(server.state());
    assert.deepEqual([p.d.id, fields()[0]], ['v2', 'Hello there.']);
    await p.leave(1, 'The price is four thousand.');
    assert.equal(p.d.id, 'v2');
    // Without the fields ("Done editing") there is nothing to hold it for.
    p.field = 1; p.editing = false;
    server.version = 'v1';
    p.load(server.state());
    assert.equal(p.d.id, 'v1');
});

test('the answer got lost, and the old words are typed back: they are sent too, for the server may have saved the first ones', { skip }, async () => {
    server.offline = true;
    await edit(0, 'The price is 5,000.');
    server.offline = false;
    elsewhere(0, 'The price is 5,000.'); // It had been saved.
    await edit(0, 'The price is 4,000.');
    assert.deepEqual(server.calls.at(-1), [0, 'The price is 4,000.', 'The price is 4,000.', 'v1']);
    assert.deepEqual([fields()[0], waiting()], ['The price is 5,000.', [[0, 'The price is 4,000.']]]);
    await p.again(p.waiting(0)[0]);
    assert.deepEqual([server.versions.v1[0].text, fields()[0], waiting()], ['The price is 4,000.', 'The price is 4,000.', []]);
    // It had not been saved: the old words stand there, and nothing waits.
    server.offline = true;
    await edit(0, 'The price is 5,000.');
    server.offline = false;
    await edit(0, 'The price is 4,000.');
    assert.deepEqual([server.calls.length, fields()[0], waiting(), p.typed.length, p.error], [5, 'The price is 4,000.', [], 0, null]);
});

test('before the first line of a version the words wait under that line', { skip }, async () => {
    p.type(0, 'The price is 5,000.');
    server.version = 'v3';
    server.versions.v3 = [line('Later.', 8000, 9000)];
    p.load(server.state());
    assert.deepEqual(waiting(), [[0, 'The price is 5,000.']]);
});

test('no connection: the words stay in the field with those they were typed over, and go out once more', { skip }, async () => {
    server.offline = true;
    await edit(0, 'The price is 5,000.');
    assert.ok(p.error);
    assert.deepEqual([fields()[0], waiting(), p.saving], ['The price is 5,000.', [], null]);
    server.offline = false;
    elsewhere(0, 'The price is 7,000.');
    // Another line brings the newer words; the person's own ones are still theirs.
    await edit(1, 'We need it by Friday.');
    assert.equal(fields()[0], 'The price is 5,000.');
    await p.save(0, 'The price is 5,000.');
    assert.deepEqual(server.calls.at(-1), [0, 'The price is 5,000.', 'The price is 4,000.', 'v1']);
    assert.deepEqual([fields()[0], waiting(), p.error], ['The price is 7,000.', [[0, 'The price is 5,000.']], null]);
    // Try again without a connection: they wait on.
    server.offline = true;
    await p.again(p.waiting(0)[0]);
    assert.ok(p.error);
    assert.deepEqual([fields()[0], waiting()], ['The price is 7,000.', [[0, 'The price is 5,000.']]]);
    // The reason stands in the box, for the page's own line is at the top; the next try begins without it.
    assert.equal(p.waiting(0)[0].why, p.error);
    server.offline = false;
    elsewhere(0, 'The price is 7,500.');
    await p.again(p.waiting(0)[0]);
    assert.deepEqual([waiting(), p.waiting(0)[0].why, p.error], [[[0, 'The price is 5,000.']], null, null]);
});

test('words that stand in their line by now do not wait any more', { skip }, async () => {
    elsewhere(0, 'The price is 5,000.');
    await edit(0, 'The price is 6,000.');
    elsewhere(0, 'The price is 6,000.');
    p.load(server.state());
    assert.deepEqual([fields()[0], waiting()], ['The price is 6,000.', []]);
});

test('an empty line is refused as before, and leaves nothing waiting in another version', { skip }, async () => {
    await edit(0, '  ');
    assert.equal(p.error, 'A segment cannot be empty.');
    assert.equal(fields()[0], '  ');
    improved();
    p.load(server.state());
    assert.deepEqual([fields()[0], waiting()], ['Hello.', []]);
});

test('typed in again while older words wait: both are kept', { skip }, async () => {
    elsewhere(0, 'The price is 5,000.');
    await edit(0, 'The price is 6,000.');
    await edit(0, 'The price is 5,000 rupees.');
    assert.deepEqual([server.versions.v1[0].text, waiting()], ['The price is 5,000 rupees.', [[0, 'The price is 6,000.']]]);
    elsewhere(0, 'The price is 9,000.');
    await edit(0, 'The price is 8,000.');
    assert.deepEqual([fields()[0], waiting()], ['The price is 9,000.', [[0, 'The price is 6,000.'], [0, 'The price is 8,000.']]]);
    await p.again(p.waiting(0)[1]);
    assert.deepEqual([server.versions.v1[0].text, waiting()], ['The price is 8,000.', [[0, 'The price is 6,000.']]]);
});
