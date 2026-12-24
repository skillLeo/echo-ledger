// The request page's voice-note decisions (resources/js/request/voice-core.js), under Node.
//   node --test tests/js/request-voice-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as core from '../../resources/js/request/voice-core.js';

test('records in Opus where it can, AAC in MP4 on Safari, else the browser picks', () => {
    assert.equal(core.pickType((t) => t.startsWith('audio/webm')), 'audio/webm;codecs=opus');
    assert.equal(core.pickType((t) => t === 'audio/mp4'), 'audio/mp4');
    assert.equal(core.pickType(() => false), '');
    assert.equal(core.pickType(() => { throw new Error('no'); }), '');
    // Safari and iPhones: AAC in MP4 first, even where WebM works too.
    assert.equal(core.pickType(() => true, true), 'audio/mp4;codecs=mp4a.40.2');
    assert.equal(core.pickType((t) => t.startsWith('audio/webm'), true), 'audio/webm;codecs=opus');
});

test('names the file with an ending the link takes', () => {
    assert.equal(core.extensionOf('audio/webm;codecs=opus'), 'webm');
    assert.equal(core.extensionOf('audio/mp4;codecs=mp4a.40.2'), 'm4a');
    assert.equal(core.extensionOf('audio/ogg;codecs=opus'), 'ogg');
    assert.equal(core.extensionOf(''), 'webm');
});

test('says a length as a clock', () => {
    assert.equal(core.clock(0), '0:00');
    assert.equal(core.clock(7.9), '0:07');
    assert.equal(core.clock(754), '12:34');
    assert.equal(core.clock(3723), '1:02:03');
    assert.equal(core.clock(Number.NaN), '0:00');
});

test('hears silence as nothing and speech as something', () => {
    assert.equal(core.level(new Uint8Array(256).fill(128)), 0);
    const loud = Uint8Array.from({ length: 256 }, (_, i) => (i % 2 ? 228 : 28));
    assert.ok(core.level(loud) > 0.9);
    assert.equal(core.level(new Uint8Array(0)), 0);
});

test('squeezes or spreads the levels to the bars a note shows', () => {
    assert.deepEqual(core.peaks([0.1, 0.5, 0.2, 0.9], 2), [0.5, 0.9]);
    assert.deepEqual(core.peaks([0.4], 3), [0.4, 0.4, 0.4]);
    assert.deepEqual(core.peaks([], 2), [0, 0]);
});

const at = (type, x, y, t, extra = {}) => ({ type, x, y, t, touch: true, ...extra });

test('a quick tap starts a note that goes on until Stop', () => {
    let step = core.gesture({ mode: 'idle' }, at('down', 100, 500, 0));
    assert.equal(step.act, 'start');
    step = core.gesture(step.state, at('up', 100, 500, 120));
    assert.equal(step.state.mode, 'tapped');
    assert.equal(step.act, null);
    step = core.gesture(step.state, at('down', 100, 500, 4000));
    assert.equal(step.act, null);
    step = core.gesture(step.state, at('up', 100, 500, 4100));
    assert.deepEqual([step.state.mode, step.act], ['idle', 'stop']);
});

test('held, letting go keeps the note', () => {
    const press = core.gesture({ mode: 'idle' }, at('down', 100, 500, 0)).state;
    const step = core.gesture(press, at('up', 100, 500, 2000));
    assert.deepEqual([step.state.mode, step.act], ['idle', 'stop']);
});

test('sliding up locks it on, and sliding to the line start throws it away (the other way in Urdu)', () => {
    const press = core.gesture({ mode: 'idle' }, at('down', 300, 500, 0)).state;
    const halfway = core.gesture(press, at('move', 260, 470, 300));
    assert.deepEqual([halfway.act, halfway.dx, halfway.dy], [null, 40, 30]);
    assert.deepEqual(core.gesture(press, at('move', 300, 430, 400)).act, 'lock');
    assert.deepEqual(core.gesture(press, at('move', 200, 500, 400)).act, 'cancel');
    assert.equal(core.gesture(press, at('move', 200, 500, 400, { rtl: true })).act, null);
    assert.equal(core.gesture(press, at('move', 400, 500, 400, { rtl: true })).act, 'cancel');
    // Locked, letting go keeps it recording; the next tap on the button keeps the note.
    const locked = core.gesture(press, at('move', 300, 430, 400)).state;
    const released = core.gesture(locked, at('up', 300, 430, 500));
    assert.deepEqual([released.state.mode, released.act], ['locked', null]);
    const tap = core.gesture(released.state, at('down', 300, 500, 3000)).state;
    assert.deepEqual(core.gesture(tap, at('up', 300, 500, 3100)).act, 'stop');
});

test('a mouse only taps, and a touch the browser takes keeps what was said', () => {
    const mouse = core.gesture({ mode: 'idle' }, at('down', 100, 500, 0, { touch: false })).state;
    assert.equal(core.gesture(mouse, at('move', 0, 300, 100, { touch: false })).act, null);
    assert.equal(core.gesture(mouse, at('up', 0, 300, 5000, { touch: false })).state.mode, 'tapped');
    const press = core.gesture({ mode: 'idle' }, at('down', 100, 500, 0)).state;
    assert.deepEqual(core.gesture(press, at('cancel', 100, 500, 900)).act, 'stop');
});

test('tells why the microphone did not start', () => {
    assert.equal(core.problemOf({ name: 'NotAllowedError' }), 'blocked');
    assert.equal(core.problemOf({ name: 'NotFoundError' }), 'missing');
    assert.equal(core.problemOf({ name: 'NotReadableError' }), 'busy');
    assert.equal(core.problemOf(new TypeError('x')), 'unsupported');
});

test('knows whose steps unblock the microphone', () => {
    assert.equal(core.browserOf('Mozilla/5.0 (iPhone; CPU iPhone OS 18_2 like Mac OS X) AppleWebKit/605.1.15 Version/18.2 Mobile/15E148 Safari/604.1'), 'iphone');
    assert.equal(core.browserOf('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/18.2 Safari/605.1.15', 5), 'iphone');
    assert.equal(core.browserOf('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/18.2 Safari/605.1.15'), 'safari');
    assert.equal(core.browserOf('Mozilla/5.0 (Linux; Android 15; SM-S931B) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36'), 'android');
    assert.equal(core.browserOf('Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0'), 'firefox');
    assert.equal(core.browserOf('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36 Edg/131.0'), 'chrome');
});

test('lets go of a microphone the browser gives after its recording was stopped or started again', () => {
    const asks = core.starts();
    assert.equal(asks.asking, false);

    // Asked and answered: that answer records.
    const first = asks.begin();
    assert.equal(asks.asking, true);
    assert.equal(asks.answered(first), true);
    assert.equal(asks.asking, false);

    // Stopped while the browser was still asking: its answer is let go.
    const stopped = asks.begin();
    asks.drop();
    assert.equal(asks.asking, false);
    assert.equal(asks.answered(stopped), false);

    // Stopped, then started again before the first answer: only the second records.
    const old = asks.begin();
    asks.drop();
    const again = asks.begin();
    assert.equal(asks.answered(old), false);
    assert.equal(asks.asking, true);
    assert.equal(asks.answered(again), true);

    // A stop with nothing being asked changes nothing for the next start.
    asks.drop();
    const next = asks.begin();
    assert.equal(asks.answered(next), true);
});
