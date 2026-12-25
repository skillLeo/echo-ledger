// The request page's message decisions (resources/js/request/message-core.js), under Node.
//   node --test tests/js/request-message-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as core from '../../resources/js/request/message-core.js';

const text = (t, marks) => ({ type: 'text', text: t, ...(marks ? { marks } : {}) });
const p = (...content) => ({ type: 'paragraph', content });
const li = (...content) => ({ type: 'listItem', content });
const link = (href) => [{ type: 'link', attrs: { href } }];
const doc = (...content) => ({ type: 'doc', content });

test('counts the message as the server does: a break between blocks, none for markers or link addresses', () => {
    const message = doc(
        p(),
        { type: 'heading', attrs: { level: 2 }, content: [text('Invoices')] },
        p(text('Here are '), text('three', [{ type: 'bold' }]), text(' files.')),
        { type: 'bulletList', content: [li(p(text('March'))), li(p(text('April')), { type: 'bulletList', content: [li(p(text('late')))] })] },
        { type: 'orderedList', attrs: { start: 3 }, content: [li(p(text('Pay'))), li(p(text('File')))] },
        { type: 'blockquote', content: [p(text('As agreed'))] },
        { type: 'table', content: [{ type: 'tableRow', content: [{ type: 'tableHeader', content: [p(text('Month'))] }, { type: 'tableHeader', content: [p(text('Total'))] }] }, { type: 'tableRow', content: [{ type: 'tableCell', content: [p(text('May'))] }, { type: 'tableCell', content: [p(text('12'))] }] }] },
        p(),
        p(text('Line one'), { type: 'hardBreak' }, text('line two')),
        p(),
        p(),
    );
    assert.equal(core.countedText(message), ['Invoices', 'Here are three files.', 'March', 'April', 'late', 'Pay', 'File', 'As agreed', 'Month\tTotal', 'May\t12', '', 'Line one\nline two'].join('\n'));
});

test('a link counts only its words', () => {
    assert.equal(core.countedText(doc(p(text('the sheet', link('https://example.com/s')), text('.')))), 'the sheet.');
    assert.equal(core.countedText(doc(p(text('ahmed@example.com', link('mailto:ahmed@example.com'))))), 'ahmed@example.com');
});

test('an empty message counts nothing, and a space at an end still counts', () => {
    assert.equal(core.countedText(doc(p(), p())), '');
    assert.equal(core.countedText(doc(p(text(' ')))), ' ');
});

test('counts code points, as the server does: an emoji or an Urdu letter is one', () => {
    assert.equal(core.length('abc'), 3);
    assert.equal(core.length('😀'), 1);
    assert.equal(core.length('سلام'), 4);
    assert.equal(core.length('a\nb'), 3);
});

test('turns amber at 90 % and full at the limit', () => {
    assert.equal(core.countState(17999, 20000), 'ok');
    assert.equal(core.countState(18000, 20000), 'near');
    assert.equal(core.countState(20000, 20000), 'full');
});

test('keeps pasted sizes as small or large, normal text as it is', () => {
    assert.equal(core.sizeOf('11pt'), null);
    assert.equal(core.sizeOf('14.6667px'), null);
    assert.equal(core.sizeOf('8pt'), 'small');
    assert.equal(core.sizeOf('16pt'), 'large');
    assert.equal(core.sizeOf('24px'), 'large');
    assert.equal(core.sizeOf('x-small'), 'small');
    assert.equal(core.sizeOf('1.5em'), 'large');
    assert.equal(core.sizeOf('inherit'), null);
});

test('names a pasted colour by the nearest safe one, and leaves black and white alone', () => {
    assert.equal(core.colorOf('black'), null);
    assert.equal(core.colorOf('#000000'), null);
    assert.equal(core.colorOf('windowtext'), null);
    assert.equal(core.colorOf('#ffffff'), null);
    assert.equal(core.colorOf('#7f7f7f'), 'gray');
    assert.equal(core.colorOf('#C00000'), 'red');
    assert.equal(core.colorOf('rgb(255, 192, 0)'), 'amber');
    assert.equal(core.colorOf('#00B050'), 'green');
    assert.equal(core.colorOf('#0070C0'), 'blue');
    assert.equal(core.colorOf('#7030A0'), 'purple');
    assert.equal(core.colorOf('red'), 'red');
});

test('reads a Word list paragraph: its level and whether it is numbered', () => {
    assert.equal(core.msoLevel("text-indent:-.25in;mso-list:l0 level1 lfo1"), 1);
    assert.equal(core.msoLevel('mso-list: l2 level3 lfo4'), 3);
    assert.equal(core.msoLevel('margin-left:.5in'), 0);
    assert.equal(core.markerKind('1.'), 'ordered');
    assert.equal(core.markerKind('a)'), 'ordered');
    assert.equal(core.markerKind('iv.'), 'ordered');
    assert.equal(core.markerKind('·'), 'bullet');
    assert.equal(core.markerKind('o'), 'bullet');
    assert.equal(core.markerKind('§'), 'bullet');
});

test('keeps an Urdu file name\'s ending in place, and leaves other names alone', () => {
    assert.equal(core.shownName('کرایہ نامہ.pdf'), 'کرایہ نامہ\u2066.pdf\u2069');
    assert.equal(core.shownName('Lease agreement.pdf'), 'Lease agreement.pdf');
    assert.equal(core.shownName('نوٹ'), 'نوٹ');
    // A number just before the ending stays with it ("1.png", not ".png1").
    assert.equal(core.shownName('اسکرین شاٹ 1.png'), 'اسکرین شاٹ \u20661.png\u2069');
    assert.equal(core.shownName('وائس نوٹ 12.webm'), 'وائس نوٹ \u206612.webm\u2069');
});

test('fills the words, isolating each value only on a right-to-left page', () => {
    assert.equal(core.fill(':owner has your :count files.', { owner: 'Zainab', count: 3 }), 'Zainab has your 3 files.');
    assert.equal(core.fill(':owner کو :count فائلیں', { owner: 'Zainab', count: 3 }, true), '\u2068Zainab\u2069 کو \u20683\u2069 فائلیں');
});

test('reads out what is left in words that fit the number', () => {
    const words = { nearLimit: ':left characters left.', nearLimitOne: '1 character left.', atLimit: 'The message is at its limit of :limit characters.' };
    const number = (n) => n.toLocaleString('en-US');
    assert.equal(core.countSaid(words, 18000, 20000, number), '2,000 characters left.');
    assert.equal(core.countSaid(words, 59, 60, number), '1 character left.');
    assert.equal(core.countSaid(words, 60, 60, number), 'The message is at its limit of 60 characters.');
    assert.equal(core.countSaid(words, 61, 60, number), 'The message is at its limit of 60 characters.');
});

test('a draft stays 7 days in the browser: older ones of any link go, and nothing else there does', () => {
    const now = 1_800_000_000_000;
    const day = 24 * 3600 * 1000;
    const kept = new Map([
        ['el-request-draft:/r/today', JSON.stringify({ html: '<p>a</p>', at: now })],
        ['el-request-draft:/r/almost', JSON.stringify({ html: '<p>b</p>', at: now - 7 * day + 1 })],
        ['el-request-draft:/r/old', JSON.stringify({ html: '<p>c</p>', at: now - 7 * day })],
        ['el-request-draft:/r/older', JSON.stringify({ html: '<p>d</p>', at: now - 90 * day })],
        ['el-request-draft:/r/undated', JSON.stringify({ html: '<p>e</p>' })],
        ['el-request-draft:/r/ahead', JSON.stringify({ html: '<p>f</p>', at: now + 400 * day })],
        ['el-request-draft:/r/broken', '{"html":'],
        ['el-theme', 'dark'],
    ]);
    const storage = { get length() { return kept.size; }, key: (i) => [...kept.keys()][i] ?? null, getItem: (k) => kept.get(k) ?? null, removeItem: (k) => kept.delete(k) };

    core.dropOldDrafts(storage, now);
    assert.deepEqual([...kept.keys()], ['el-request-draft:/r/today', 'el-request-draft:/r/almost', 'el-theme']);
    assert.equal(core.draftOf(kept.get('el-request-draft:/r/today'), now).html, '<p>a</p>');
    // A clock set back a little since the draft was kept.
    assert.equal(core.draftOf(JSON.stringify({ html: '<p>g</p>', at: now + 1000 }), now).html, '<p>g</p>');
    for (const none of [null, '', 'null', '{"at":1}', JSON.stringify({ html: '', at: now })]) assert.equal(core.draftOf(none, now), null);
    assert.doesNotThrow(() => core.dropOldDrafts({ get length() { throw new Error('blocked'); } }, now));
});

const stopWords = {
    steps: { offline: 'offline', storageFull: 'full', rateLimited: 'later', tooLong: 'longer than :limit', voiceTooLong: 'over :minutes min', humanCheck: 'check',
        voiceUnreadable: 'unreadable', reopen: 'reopen', gone: 'gone', nothing: 'nothing', alreadySent: 'already sent', serverTrouble: 'server', failed: 'failed' },
    files: { tooMany: 'up to :count files', notTaken: 'not taken' },
};
const stopped = (status, json = {}) => core.stoppedWords({ status, code: json.code ?? (status === 0 ? 'offline' : ''), json }, stopWords, { maxFiles: 5, messageMaxChars: 300 });

test('a stopped send says the page\'s own words, never the server\'s', () => {
    // An address the server does not know answers with the framework's text and no code.
    assert.equal(stopped(404, { message: 'The route r/abc/submissions could not be found.' }), 'gone');
    assert.equal(stopped(410, { message: 'Gone.' }), 'gone');
    assert.equal(stopped(409, { message: 'Conflict.' }), 'already sent');
    assert.equal(stopped(429, { message: 'Too Many Attempts.' }), 'later');
    assert.equal(stopped(422, { message: 'The given data was invalid.' }), 'failed');
    assert.equal(stopped(403, { message: 'This action is unauthorized.' }), 'failed');
    assert.equal(stopped(500, { message: 'Server Error' }), 'server');
    assert.equal(stopped(0), 'offline');
});

test('a known refusal keeps its own words, filled from the server\'s numbers or the page\'s settings', () => {
    assert.equal(stopped(422, { code: 'too_many_files', message: 'This link takes at most 5 files.' }), 'up to 5 files');
    assert.equal(stopped(422, { code: 'message_too_long', limit: 1200 }), 'longer than 1,200');
    assert.equal(stopped(422, { code: 'message_too_long' }), 'longer than 300');
    assert.equal(stopped(403, { code: 'send_token_invalid' }), 'reopen');
    assert.equal(stopped(404, { code: 'not_found' }), 'gone');
    assert.equal(stopped(422, { code: 'unsupported_type' }), 'not taken');
    assert.equal(core.stoppedWords({ status: 422, code: 'too_many_files', json: {} }, stopWords, { maxFiles: 5 }, true), 'up to \u20685\u2069 files');
});

test('waits a little longer each time while the server finishes a large file, and gives up after about 15 minutes', () => {
    assert.deepEqual([0, 1, 2, 3, 4, 5, 6].map(core.assemblyPause), [2000, 3000, 4500, 6750, 10125, 15000, 15000]);
    let waited = 0;
    let round = 0;
    for (let pause = core.assemblyPause(round); pause !== null; pause = core.assemblyPause(++round)) waited += pause;
    assert.ok(waited > 14 * 60 * 1000 && waited < 16 * 60 * 1000);
    assert.equal(core.assemblyPause(64), null);
});
