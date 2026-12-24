// The console's browser notifications (resources/views/filament/browser-notify-script.blade.php) run in Node on a small
// page: the server's answer every 30 seconds, what is there when the page opens stays in the bell, each new item shows
// once, quiet hours and the browser's permission hold them back, Play sounds is the notification's sound, and turned off
// the page stops asking. node --test tests/js/browser-notify.test.mjs (Pest runs it: BrowserNotificationsTest).
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/filament/browser-notify-script.blade.php', import.meta.url), 'utf8');
const source = blade.replace(/^\{\{--[\s\S]*?--\}\}\n/, '');
assert.ok(! /\{\{|\{!!|@js\(|@[a-z]+/.test(source), 'the script has no Blade in it');

const settle = () => new Promise((resolve) => setImmediate(resolve));

/** A page with the server's answers, a clock, a timer and the browser's Notification. */
function page({ permission = 'granted', hour = 12, minute = 0 } = {}) {
    const shown = [];
    const asked = [];
    const waiting = [];
    const listeners = {};
    let tick = null;
    class FakeNotification {
        static permission = permission;
        constructor(title, options) { this.title = title; this.options = options; shown.push(this); }
        close() { this.closed = true; }
    }
    class FakeDate extends Date {
        getHours() { return hour; }
        getMinutes() { return minute; }
    }
    const window = {
        Notification: FakeNotification,
        focus() { window.focused = true; },
        location: { assign(url) { window.went = url; } },
        setInterval(fn, ms) { tick = fn; window.every = ms; return 1; },
        clearInterval() { tick = null; },
    };
    const document = {
        documentElement: { lang: 'en' },
        visibilityState: 'visible',
        addEventListener(type, fn) { listeners[type] = fn; },
        removeEventListener(type) { delete listeners[type]; },
    };
    const fetch = (url, options) => { asked.push({ url, options }); return new Promise((resolve) => waiting.push(resolve)); };
    const context = { window, document, fetch, Notification: FakeNotification, Date: FakeDate, JSON, String, Array };
    vm.createContext(context);
    vm.runInContext(source, context);
    const answer = async (status, type, body) => {
        if (! waiting.length && tick) tick();
        const resolve = waiting.shift();
        if (! resolve) return false;
        resolve({ ok: status >= 200 && status < 300, status, headers: { get: (h) => (h.toLowerCase() === 'content-type' ? type : null) }, json: async () => JSON.parse(body) });
        await settle();
        await settle();
        return true;
    };
    return {
        shown,
        asked,
        window,
        listeners,
        /** The server's answer to this check (the first one is the page's own when it opens). */
        poll: (data) => answer(200, 'application/json', JSON.stringify(data)),
        /** Signed out: the sign-in page, not JSON. Too many checks: 429. */
        notJson: () => answer(200, 'text/html; charset=UTF-8', '<html>'),
        tooMany: () => answer(429, 'application/json', '{}'),
        /** Whether the page still asks every 30 seconds. */
        asking: () => tick !== null,
        /** Settings runs the script again when they are turned on. */
        again() { vm.runInContext(source, context); },
    };
}

const item = (n, at, more = {}) => ({ tag: `el-${n}-${at}`, at, kind: 'transcription', title: `Transcript ready: Call ${n}`, body: 'Open it to read.', url: `/app/notices/${n}`, ...more });

test('what is there when the page opens stays in the bell; each new item shows once', async () => {
    const p = page();
    await p.poll({ now: '2026-12-23T10:00:00Z', sounds: true, quiet: null, items: [item(1, '2026-12-23T09:58:00Z')] });
    assert.equal(p.shown.length, 0, 'the item from before the page opened');

    await p.poll({ now: '2026-12-23T10:00:30Z', sounds: true, quiet: null, items: [item(2, '2026-12-23T10:00:20Z'), item(1, '2026-12-23T09:58:00Z')] });
    assert.deepEqual(p.shown.map((n) => n.title), ['Transcript ready: Call 2']);
    assert.equal(p.shown[0].options.tag, 'el-2-2026-12-23T10:00:20Z');
    assert.equal(p.shown[0].options.silent, false);

    // The same answer again (nothing new) and an older one shows nothing.
    await p.poll({ now: '2026-12-23T10:01:00Z', sounds: true, quiet: null, items: [item(2, '2026-12-23T10:00:20Z'), item(1, '2026-12-23T09:58:00Z')] });
    assert.equal(p.shown.length, 1);

    // Two at once show oldest first; the same item made again (a new time) shows again.
    await p.poll({ now: '2026-12-23T10:01:30Z', sounds: false, quiet: null, items: [item(2, '2026-12-23T10:01:25Z'), item(3, '2026-12-23T10:01:10Z'), item(2, '2026-12-23T10:00:20Z')] });
    assert.deepEqual(p.shown.slice(1).map((n) => n.title), ['Transcript ready: Call 3', 'Transcript ready: Call 2']);
    assert.equal(p.shown[2].options.silent, true, 'Play sounds off');
});

test('a click opens the item where it is about, in the console tab', async () => {
    const p = page();
    await p.poll({ now: '2026-12-23T10:00:00Z', sounds: true, quiet: null, items: [] });
    await p.poll({ now: '2026-12-23T10:00:30Z', sounds: true, quiet: null, items: [item(7, '2026-12-23T10:00:10Z')] });
    p.shown[0].onclick();
    assert.equal(p.window.went, '/app/notices/7');
    assert.equal(p.window.focused, true);
    assert.equal(p.shown[0].closed, true);
});

test('quiet hours hold them back (across midnight too), and they stay in the bell, not shown later', async () => {
    const night = page({ hour: 23, minute: 30 });
    await night.poll({ now: '2026-12-23T18:00:00Z', sounds: true, quiet: { from: '22:00', to: '07:00' }, items: [] });
    await night.poll({ now: '2026-12-23T18:00:30Z', sounds: true, quiet: { from: '22:00', to: '07:00' }, items: [item(1, '2026-12-23T18:00:10Z')] });
    await night.poll({ now: '2026-12-23T18:01:00Z', sounds: true, quiet: null, items: [item(1, '2026-12-23T18:00:10Z')] });
    assert.equal(night.shown.length, 0);

    const morning = page({ hour: 7, minute: 0 });
    await morning.poll({ now: '2026-12-23T02:00:00Z', sounds: true, quiet: { from: '22:00', to: '07:00' }, items: [] });
    await morning.poll({ now: '2026-12-23T02:00:30Z', sounds: true, quiet: { from: '22:00', to: '07:00' }, items: [item(2, '2026-12-23T02:00:10Z')] });
    assert.equal(morning.shown.length, 1, '07:00 is past the end');

    const day = page({ hour: 13, minute: 0 });
    await day.poll({ now: '2026-12-23T08:00:00Z', sounds: true, quiet: { from: '12:00', to: '14:00' }, items: [] });
    await day.poll({ now: '2026-12-23T08:00:30Z', sounds: true, quiet: { from: '12:00', to: '14:00' }, items: [item(3, '2026-12-23T08:00:10Z')] });
    assert.equal(day.shown.length, 0, 'inside a daytime range');
});

test('nothing shows where the browser was not allowed', async () => {
    for (const permission of ['default', 'denied']) {
        const p = page({ permission });
        await p.poll({ now: '2026-12-23T10:00:00Z', sounds: true, quiet: null, items: [] });
        await p.poll({ now: '2026-12-23T10:00:30Z', sounds: true, quiet: null, items: [item(1, '2026-12-23T10:00:10Z')] });
        assert.equal(p.shown.length, 0, permission);
    }
});

test('asks its own address every 30 seconds, as the person, and at once when the tab comes back', async () => {
    const p = page();
    assert.equal(p.asked.length, 1, 'once when the page opens');
    assert.equal(p.asked[0].url, '/notices/browser');
    assert.equal(p.asked[0].options.credentials, 'same-origin');
    assert.equal(p.asked[0].options.cache, 'no-store');
    assert.equal(p.window.every, 30000);
    await p.poll({ now: '2026-12-23T10:00:00Z', sounds: true, quiet: null, items: [] });
    p.listeners.visibilitychange();
    assert.equal(p.asked.length, 2, 'back in the tab');
});

test('the script starts once per page; a sign-in page or too many checks change nothing', async () => {
    const p = page();
    const first = p.window.elBrowserNotify;
    p.again();
    assert.equal(p.window.elBrowserNotify, first, 'Settings running it again keeps the one there');
    assert.equal(p.asked.length, 1, 'and asks no more');
    await p.poll({ now: '2026-12-23T10:00:00Z', sounds: true, quiet: null, items: [] });
    await p.notJson();
    await p.tooMany();
    await p.poll({ now: '2026-12-23T10:00:30Z', sounds: true, quiet: null, items: [item(1, '2026-12-23T10:00:10Z')] });
    assert.equal(p.shown.length, 1, 'shown once, by one script');
    assert.ok(p.asking());
});

test('turned off, the page stops asking; turned on again in Settings, it starts afresh', async () => {
    const p = page();
    await p.poll({ now: '2026-12-23T10:00:00Z', sounds: true, quiet: null, items: [] });
    await p.poll(null);
    assert.equal(p.asking(), false);
    assert.equal(p.window.elBrowserNotify, null);
    assert.equal(p.listeners.visibilitychange, undefined);

    p.again();
    assert.ok(p.asking());
    await p.poll({ now: '2026-12-23T10:05:00Z', sounds: true, quiet: null, items: [item(1, '2026-12-23T10:04:00Z')] });
    assert.equal(p.shown.length, 0, 'what came while it was off stays in the bell');
    await p.poll({ now: '2026-12-23T10:05:30Z', sounds: true, quiet: null, items: [item(2, '2026-12-23T10:05:10Z'), item(1, '2026-12-23T10:04:00Z')] });
    assert.deepEqual(p.shown.map((n) => n.title), ['Transcript ready: Call 2']);
});
