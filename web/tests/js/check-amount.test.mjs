// "Check amount" on the recording page (Madad MA-11a): the script of a page Pest rendered (CHECK_AMOUNT_PAGE), run as
// Alpine runs it. The parts of a line, the words beside it and what every copy carries. Run by
// tests/Feature/Madad/CheckAmountTest.php; without a page it does nothing.
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';

const file = process.env.CHECK_AMOUNT_PAGE;
const html = file ? readFileSync(file, 'utf8') : '';
const skip = ! file;

/** The player's x-data as the browser reads the attribute: up to its closing quote, entities decoded. */
function playerSource() {
    const player = html.indexOf('class="el-player"');
    const from = html.indexOf('x-data="', player) + 'x-data="'.length;
    const raw = html.slice(from, html.indexOf('"', from));
    return raw.replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
}

/** The player after its init(), with English shown. */
function player() {
    const clipboard = { text: null };
    const data = vm.runInNewContext('(' + playerSource() + ')', {
        $wire: { $set() {} }, window: { location: { search: '' } }, navigator: { clipboard: { writeText: async (t) => { clipboard.text = t; } } },
        setTimeout() {}, cancelAnimationFrame() {}, URLSearchParams, console,
    });
    data.$refs = {};
    data.$watch = () => {};
    data.init();
    data.view = 'english';
    return { data, clipboard };
}

const said = 'خمستعش ألف ريال';
const parts = (p, i) => p.lineParts(i).map((x) => [x.t, !! x.u, !! x.c]);

test('the number is underlined where it stands, also after an unsure word', { skip }, () => {
    const { data } = player();
    assert.deepEqual(JSON.parse(JSON.stringify(parts(data, 1))), [['The ', false, false], ['budget', true, false], [' is ', false, false], ['50,000 riyals', false, true]]);
    assert.deepEqual(JSON.parse(JSON.stringify(parts(data, 0))), [['Hello', false, false]]);
});

test('several numbers in one line are cut as the server cuts them (check-parts.json), and one inside an unsure mark', { skip }, () => {
    const { data } = player();
    const cases = JSON.parse(readFileSync(new URL('./check-parts.json', import.meta.url), 'utf8'));
    const cut = (line, at) => {
        data.d.views.english[1] = line;
        data.d.views.check.english[1] = { notes: [], text: '', at };
        return JSON.parse(JSON.stringify(parts(data, 1)));
    };
    for (const [name, { line, at, parts: expected }] of Object.entries(cases)) assert.deepEqual(cut(line, at), expected, name);
    assert.deepEqual(cut('The budget is [?50,000] riyals', [[16, 22]]), [['The budget is ', false, false], ['50,000', true, true], [' riyals', false, false]]);
});

test('Find still marks its words inside the number', { skip }, () => {
    const { data } = player();
    data.find = '50,000';
    const hit = data.lineParts(1).find((x) => x.f);
    assert.equal(hit.t, '50,000');
    assert.equal(hit.c, true);
});

test('the words beside the line, by kind; none in the original words', { skip }, () => {
    const { data } = player();
    const notes = (i) => JSON.parse(JSON.stringify((data.checkFor(i) || {}).notes || []));
    assert.deepEqual(notes(1), [{ say: 'Check amount', heard: said }]);
    assert.deepEqual(notes(2), [{ say: 'Check date', heard: 'خمستعش يناير' }]);
    assert.deepEqual(notes(3), [{ say: 'Check amount', heard: 'ثلاثين بالمية' }]);
    assert.deepEqual(notes(0), []);
    data.view = 'original';
    assert.equal(data.checkFor(1), null);
});

test('every copy carries the mark; for an AI without the invisible direction marks', { skip }, async () => {
    const { data, clipboard } = player();
    await data.copy(false);
    assert.ok(clipboard.text.includes('Habib: The [?budget] is 50,000 riyals [Check amount: \u2068' + said + '\u2069]\n'), clipboard.text);
    await data.copy(true);
    assert.ok(clipboard.text.includes('[0:10] Habib: The delivery date is 15 February [Check date: \u2068'), clipboard.text);
    await data.copy(false, true);
    assert.ok(clipboard.text.includes('Habib: The [?budget] is 50,000 riyals [Check amount: ' + said + ']\n'), clipboard.text);
    assert.ok(! /[\u2068\u2069]/.test(clipboard.text));
    data.view = 'original';
    await data.copy(false);
    assert.ok(! clipboard.text.includes('Check amount'));
});

test('the mark is inside the line\'s own button, so a tap plays the line and a screen reader reads both', { skip }, () => {
    const button = html.slice(html.indexOf('class="el-line"'), html.indexOf('</button>', html.indexOf('class="el-line"')));
    assert.ok(button.includes('class="el-check-mark"'));
    assert.ok(button.includes('x-text="n.heard"'));
});
