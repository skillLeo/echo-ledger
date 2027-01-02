// A file on its way (resources/js/on-the-way-core.cjs), under Node: no number without a measure, none that jumps, and what a
// browser can know of an upload.
//   node --test tests/js/on-the-way-core.test.mjs
import { createRequire } from 'node:module';
import { test } from 'node:test';
import assert from 'node:assert/strict';

const core = createRequire(import.meta.url)('../../resources/js/on-the-way-core.cjs');
const S = 1000;
/** An upload of parts of [gain] percent, each after [ms]. */
const played = (parts, from = 0) => parts.reduce(({ pace, at, percent }, [gain, ms]) => ({ at: at + ms, percent: percent + gain, pace: core.nextPace(pace, percent + gain, at + ms) }),
    { pace: core.nextPace(null, from, 0), at: 0, percent: from });
const took = [{ sound: 10, words: 120, views: 60 }, { sound: 20, words: 260, views: 100 }];

test('says nothing of an upload before two parts, a tenth of it and ten seconds are measured', () => {
    assert.equal(core.secondsLeft(null, 0), null);
    const one = played([[20, 20 * S]]);
    assert.equal(core.secondsLeft(one.pace, one.at), null, 'one part');
    const little = played([[2, 8 * S], [2, 8 * S]]);
    assert.equal(core.secondsLeft(little.pace, little.at), null, 'less than a tenth');
    const quick = played([[10, 2 * S], [10, 2 * S]]);
    assert.equal(core.secondsLeft(quick.pace, quick.at), null, 'less than ten seconds');
    const enough = played([[10, 6 * S], [10, 6 * S]]);
    assert.equal(core.secondsLeft(enough.pace, enough.at), 48);
});

test('counts down between two parts, and goes once nothing came for three parts\' time', () => {
    const { pace, at } = played([[10, 10 * S], [10, 10 * S]]);
    assert.equal(core.secondsLeft(pace, at), 80);
    assert.equal(core.secondsLeft(pace, at + 5 * S), 75);
    assert.equal(core.secondsLeft(pace, at + 31 * S), null);
});

test('measures anew after a sleep, a pause or another network', () => {
    const slept = played([[10, 10 * S], [10, 10 * S], [10, 3600 * S]]);
    assert.equal(core.secondsLeft(slept.pace, slept.at), null);
    const faster = played([[10, 40 * S], [10, 40 * S], [10, 8 * S], [10, 8 * S]]);
    assert.equal(core.secondsLeft(faster.pace, faster.at), 48);
});

test('is ready after the rest of the upload, its words and its view, by what the newest recordings needed', () => {
    const film = { step: 'upload', upload: 100, sound: 10, eta: null, done: 0, since: 0, plain: false };
    // 12.5 s of words and 5.5 s of the view for a minute of sound.
    assert.equal(core.secondsToReady(film, took), 100 + 125 + 55);
    assert.equal(core.secondsToReady({ ...film, plain: true }, took), 100 + 125);
    assert.equal(core.secondsToReady({ ...film, step: 'words', eta: 30 }, took), 30 + 55, 'the server\'s own word of it comes first');
    assert.equal(core.secondsToReady({ ...film, step: 'views', done: 0.6, since: 2 }, took), 20);
});

test('says nothing while one of the numbers is not known', () => {
    const film = { step: 'upload', upload: 100, sound: 10, eta: null, done: 0, since: 0 };
    assert.equal(core.secondsToReady({ ...film, upload: null }, took), null, 'the speed');
    assert.equal(core.secondsToReady({ ...film, sound: null }, took), null, 'the length');
    assert.equal(core.secondsToReady(film, []), null, 'what a recording takes');
    assert.equal(core.secondsToReady({ ...film, sound: 90 }, took), null, 'only much shorter ones');
    assert.equal(core.secondsToReady({ ...film, step: 'words', since: 400 }, took), null, 'long over its time');
});

test('takes longer than usual after half as long again and a minute, never where nobody knows what is usual', () => {
    const words = { step: 'words', sound: 10, ran: 247, done: 0, since: 0 };
    assert.equal(core.isLong(words, took), false);
    assert.equal(core.isLong({ ...words, ran: 249 }, took), true);
    assert.equal(core.isLong({ ...words, ran: 9000 }, []), false);
    assert.equal(core.isLong({ ...words, ran: 200, usual: 60 }, []), true);
});

test('rounds up, and changes once a minute at most and never for a moment', () => {
    let said = core.nextSaid(null, 301, 0);
    assert.equal(said.minutes, 6);
    said = core.nextSaid(said, 239, 20 * S);
    assert.equal(said.minutes, 6, 'not at once');
    said = core.nextSaid(said, 295, 30 * S);
    said = core.nextSaid(said, 290, 61 * S);
    assert.equal(said.minutes, 5);
    assert.equal(core.nextSaid(said, 330, 200 * S).minutes, 5, 'a little later than it says it stays');
});

test('over a restless upload no number is ever taken back', () => {
    for (let seed = 1; seed <= 60; seed++) {
        let x = seed * 7919;
        const random = () => (x = (x * 48271) % 2147483647) / 2147483647;
        let pace = core.nextPace(null, 0, 0), at = 0, percent = 0, said = null;
        const shown = [];
        while (percent < 100) {
            const gain = Math.min(2, 100 - percent), ms = (4 + random() * 8) * S;
            for (let t = 0; t < ms; t += 2 * S) {
                const left = core.secondsLeft(pace, at + t);
                const { line, said: next } = core.lineFor({ step: 'upload', upload: left, sound: 10, eta: null, done: 0, since: 0 }, took, said, at + t);
                said = next;
                if (line !== null && shown.at(-1) !== line) shown.push(line);
            }
            at += ms;
            percent += gain;
            pace = core.nextPace(pace, percent, at);
        }
        assert.ok(shown.length > 3, `seed ${seed}: ${shown}`);
        assert.ok(shown.every((n, i) => i === 0 || n <= shown[i - 1]), `seed ${seed}: ${shown}`);
    }
});

test('a page that asks every few seconds counts on between two words of the server', () => {
    const fact = { step: 'words', done: 0, left: null, ran: 30, sound: 10, plain: true };
    let step = core.nextStep(null, fact, 0);
    step = core.nextStep(step, { ...fact, ran: 35 }, 5 * S);
    assert.equal(core.secondsToReady(core.knownOf(step, 10 * S), took), 125 - 40);
    step = core.nextStep(step, { ...fact, done: 0.5, ran: 70 }, 40 * S);
    assert.equal(core.secondsToReady(core.knownOf(step, 50 * S), took), 62.5 - 10, 'half of it is done since 10 seconds');
    assert.equal(core.knownOf(step, 50 * S).ran, 80);
    const views = core.nextStep(step, { ...fact, step: 'views', done: 0, ran: 0 }, 90 * S);
    assert.equal(core.knownOf(views, 95 * S).ran, 5, 'the next step has a time of its own');
});

test('a page opened long after its time says that it takes longer, not for ever that it is almost ready', () => {
    const fact = { step: 'words', done: 0, left: 0, ran: 1500, sound: 7, plain: true };
    assert.equal(core.lineFor(core.knownOf(core.nextStep(null, fact, 0), 0), took, null, 0).line, 'long');
    // Where nobody knows what is usual it says so for a minute, and then nothing.
    let step = core.nextStep(null, fact, 0);
    for (let at = 5 * S; at <= 60 * S; at += 5 * S) step = core.nextStep(step, fact, at);
    assert.equal(core.secondsToReady(core.knownOf(step, 30 * S), [{ sound: 7, words: 3000, views: 0 }]), 0);
    assert.equal(core.secondsToReady(core.knownOf(step, 62 * S), [{ sound: 7, words: 3000, views: 0 }]), null);
});

test('leaves in sight the one that goes up and those that need the person; before the start the first few', () => {
    const rows = (...ats) => ats.map((at, key) => ({ key, at }));
    const keys = (list) => core.folded(list).map((r) => r.key);
    assert.deepEqual(keys(rows('chosen', 'chosen', 'chosen', 'chosen', 'chosen')), [0, 1, 2]);
    assert.deepEqual(keys(rows('server', 'server', 'up', 'up', 'waiting', 'waiting')), [2]);
    assert.deepEqual(keys(rows('server', 'waiting', 'stopped', 'stopped', 'stopped', 'stopped')), [0, 2, 3, 4]);
    assert.deepEqual(keys([]), []);
});

test('a film or a sound, by the browser\'s word, else by the name', () => {
    for (const [name, type, film] of [['a.mp4', 'video/mp4', true], ['a.mp4', 'audio/mp4', false], ['clip.webm', 'video/webm', true], ['note.webm', '', false],
        ['WhatsApp Video 2027-01-01 at 09.14.22.mp4', '', true], ['VID-20270101-WA0003.3gp', '', true], ['call.ogg', '', false], ['', '', false]]) {
        assert.equal(core.isFilm(name, type), film, `${name} ${type}`);
    }
});

test('what a browser can know of an upload whose file it does not have', () => {
    assert.equal(core.unfinished({ held: true, mine: true, quiet: 9000 }), 'up', 'another tab sends it');
    assert.equal(core.unfinished({ held: false, mine: true, quiet: 1 }), 'stopped', 'its tab was closed');
    assert.equal(core.unfinished({ held: false, mine: false, quiet: 30 }), 'quiet', 'it may go on elsewhere');
    assert.equal(core.unfinished({ held: false, mine: false, quiet: 600 }), 'stopped', 'nothing came for ten minutes');
});

test('a chosen file goes on with a stopped upload only when its sound is the same, and for the same place', () => {
    const upload = { sha: 'AB12', project: 'P1', language: 'ur', name: 'REC0001.wav', size: 10 };
    assert.equal(core.restOf(upload, { sha: 'ab12', project: 'P1', language: 'ur' }), 'goes');
    // A recorder gives every file the same name, and two can have the same size.
    assert.equal(core.restOf(upload, { sha: 'cd34', project: 'P1', language: 'ur', name: 'REC0001.wav', size: 10 }), 'other');
    assert.equal(core.restOf(upload, { sha: 'ab12', project: 'P2', language: 'ur' }), 'same');
    assert.equal(core.restOf(upload, { sha: 'ab12', project: '', language: 'ur' }), 'same');
    assert.equal(core.restOf(upload, { sha: 'ab12', project: 'P1', language: 'en' }), 'same');
    // No project, and Automatic in the server's word (none) and in the page's.
    assert.equal(core.restOf({ sha: 'ab12', project: '', language: null }, { sha: 'ab12', project: null, language: 'auto' }), 'goes');
    // Without a hash nothing is proven.
    assert.equal(core.restOf({ sha: null, project: '', language: null }, { sha: 'ab12' }), 'other');
    assert.equal(core.restOf({ sha: 'ab12', project: '' }, { sha: null }), 'other');
});

test('an upload the server was told of has stopped for every browser, until a page sends it again', () => {
    assert.equal(core.unfinished({ held: false, mine: false, quiet: 5, said: true }), 'stopped');
    assert.equal(core.unfinished({ held: true, mine: true, quiet: 5, said: true }), 'up');
    assert.equal(core.unfinished({ held: false, mine: false, quiet: 5 }), 'quiet');
});

test('a long file name keeps its end, which tells it from the next one', () => {
    // The same as in tests/Feature/V2/OnTheWayTest.php.
    for (const [name, head, tail] of [
        ['WhatsApp Video 2027-01-01 at 09.14.22 (1)', 'WhatsApp Video 2027-01-01 at ', '09.14.22 (1)'],
        ['WhatsApp Video 2027-01-01 at 09.14.22', 'WhatsApp Video 2027-01-01 at ', '09.14.22'],
        ['AUD-20270101-WA00123456789012', 'AUD-20270101-WA0012', '3456789012'],
        ['Interview', 'Interview', ''],
        ['میٹنگ' + 'ا'.repeat(30), 'میٹنگ' + 'ا'.repeat(30), ''],
    ]) assert.deepEqual(core.halves(name), [head, tail]);
});

test('a file chosen while another stopped stands over it, the newest first, and keeps its place', () => {
    const file = (key, front) => ({ key, front });
    // In the order they were chosen: two before anything stopped, then two at once, then one.
    const files = [file('a', 0), file('b', 0), file('c', 1), file('d', 1), file('e', 2)];
    assert.deepEqual(core.inOrder(files).first.map((f) => f.key), ['e', 'c', 'd']);
    assert.deepEqual(core.inOrder(files).rest.map((f) => f.key), ['a', 'b']);
});

test('a file that was sent in full and that the server threw away afterwards is not uploaded any more', () => {
    const sentAt = 1_000_000;
    // [at]: when the page read it, [quiet]: the seconds since the server last wrote of it then.
    const word = (more) => ({ step: 'upload', stopped: true, at: sentAt + 30_000, quiet: 5, ...more });
    assert.equal(core.thrownAway(word(), sentAt), true);
    // An hour later it still is, and in the same second (the server writes whole seconds).
    assert.equal(core.thrownAway(word({ at: sentAt + 3_600_000, quiet: 3_595 }), sentAt), true);
    assert.equal(core.thrownAway(word({ at: sentAt + 400, quiet: 1 }), sentAt), true);
    // What was said before it was sent counts for nothing: an earlier try had failed, and that answer came late.
    assert.equal(core.thrownAway(word({ at: sentAt + 300, quiet: 20 }), sentAt), false);
    // It is put together, or transcribed, or this page is still sending it.
    assert.equal(core.thrownAway(word({ stopped: false }), sentAt), false);
    assert.equal(core.thrownAway(word({ step: 'words' }), sentAt), false);
    assert.equal(core.thrownAway(word(), 0), false);
    assert.equal(core.thrownAway(null, sentAt), false);
});

test('a page that looks again goes on when an answer is missed, and ends when nothing waits or it is left', () => {
    let now = 0, due = [], asked = 0, waits = true;
    const set = (run, ms) => { const timer = { run, at: now + ms }; due.push(timer); return timer; };
    const clear = (timer) => { due = due.filter((t) => t !== timer); };
    const pass = (ms) => { for (const end = now + ms; now < end;) { now += 1_000; for (const t of due.filter((t) => t.at <= now)) { clear(t); t.run(); } } };
    const look = core.lookAgain(() => { asked++; }, () => waits, 5_000, set, clear);
    look.start();
    // No answer comes at all: it asks all the same, every five seconds.
    pass(20_000);
    assert.equal(asked, 4);
    // An answer begins the five seconds anew, and never makes two of them.
    pass(3_000); look.start(); pass(4_000);
    assert.equal(asked, 4);
    pass(1_000);
    assert.equal(asked, 5);
    waits = false; pass(20_000);
    assert.deepEqual([asked, due.length], [5, 0]);
    waits = true; look.start(); look.stop(); pass(20_000);
    assert.equal(asked, 5);
});
