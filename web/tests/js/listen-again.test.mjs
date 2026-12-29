// "Listen again" on the website's transcript (resources/views/filament/infolists/transcript-player.blade.php): the line once more,
// slower, with the same voice, and it stops at the line's end. The player's own script runs here. All words are invented.
// node --test tests/js/listen-again.test.mjs (Pest runs it: AdminTranscriptPlayerTest).
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/views/filament/infolists/transcript-player.blade.php', import.meta.url), 'utf8');
const part = (from, to) => {
    const a = source.indexOf(from), b = source.indexOf(to, a);
    assert.ok(a > 0 && b > a, 'the player still has ' + from);
    return source.slice(a, b);
};
const frames = [];
const methods = vm.runInNewContext('({' + part('tick() {', 'onTimeline(e) {') + part('unclear(i) {', '// Screen moments') + '})', {
    requestAnimationFrame: (f) => frames.push(f), cancelAnimationFrame: () => {},
});

function player(rate = 1) {
    const segments = [
        { start_ms: 1000, end_ms: 4000, text: 'Send the proforma', words: [{ s: 1000, t: 'proforma', u: true }] },
        { start_ms: 5000, end_ms: 9000, text: 'We will pay forty', words: [], uncertain: true },
        { start_ms: 10000, end_ms: 12000, text: 'Good', words: [{ s: 10000, t: 'Good' }] },
        { start_ms: 20000, end_ms: 20000, text: 'Yes', words: [], uncertain: true },
    ];
    const audio = { paused: true, currentTime: 0, playbackRate: rate, plays: 0, pauses: 0,
        play() { this.paused = false; this.plays++; return Promise.resolve(); },
        pause() { this.paused = true; this.pauses++; p.endSlow(); } };
    const p = Object.assign(Object.create(methods), { d: { segments }, rate, slowEnd: null, active: -1, word: -1, view: 'original', skipSilence: false, follow: false,
        find: '', $refs: { audio }, lineText: (i) => (p.view === 'roman' ? ['Send the [?proforma]', 'Pay forty', 'Good', 'Yes'][i] : segments[i].text), suggFor: () => [] });
    return { p, audio, at: (s) => { audio.currentTime = s; p.tick(); } };
}

test('it plays the line slower, stops at its end once and gives the speed back', () => {
    const { p, audio, at } = player(1.5);
    p.listenAgain(1);
    assert.deepEqual([audio.currentTime, audio.playbackRate, audio.preservesPitch, audio.plays], [5, 0.8, true, 1]);
    at(8.9);
    assert.equal(audio.pauses, 0);
    at(9.01);
    assert.deepEqual([audio.pauses, audio.playbackRate], [1, 1.5]);
    audio.play();
    at(9.5);
    assert.equal(audio.pauses, 1);
});

test('what is played after it is neither slow nor stopped', () => {
    for (const next of [(p) => p.seekTo(10000), (p) => p.jump(10), (p) => p.setRate(1)]) {
        const { p, audio, at } = player();
        p.listenAgain(0);
        next(p);
        assert.equal(audio.playbackRate, 1);
        at(11);
        assert.equal(audio.pauses, 0);
    }
});

test('a second press starts the line anew, still slower', () => {
    const { p, audio, at } = player();
    p.listenAgain(0);
    at(2);
    p.listenAgain(0);
    assert.deepEqual([audio.currentTime, audio.playbackRate], [1, 0.8]);
    at(4);
    assert.deepEqual([audio.pauses, audio.playbackRate], [1, 1]);
});

test('a line without a length still gets a moment', () => {
    const { p, audio, at } = player();
    p.listenAgain(3);
    at(20.5);
    assert.equal(audio.pauses, 0);
    at(21);
    assert.equal(audio.pauses, 1);
});

test('only a line with something unclear on it offers it, in every view', () => {
    const { p } = player();
    assert.deepEqual([0, 1, 2].map((i) => p.unclear(i)), [true, true, false]);
    p.view = 'roman';
    assert.deepEqual([0, 1, 2].map((i) => p.unclear(i)), [true, false, false]);
});
