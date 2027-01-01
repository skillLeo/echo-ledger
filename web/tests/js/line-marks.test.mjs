// The marks of a line on the recording page: a word the engine was not sure of, a suggested fix and a word that Find found stand
// in it at the same time, and its words stay the same, letter for letter. The script of a page Pest rendered (PLAYER_PAGE), run
// by tests/Feature/Admin/AdminTranscriptPlayerTest.php; without a page it does nothing. All words are invented.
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

let p;
beforeEach(() => {
    if (skip) return;
    p = vm.runInNewContext('(' + playerSource() + ')', { $wire: {}, window: {}, console });
    p.view = 'original';
});

/** A line as the server sends it: [doubt] are the places of the words (0, 1, …) the engine was not sure of; a word takes 100 ms. */
const line = (text, doubt = [], words = text.split(/\s+/)) => ({ speaker: 'Me', channel: 1, start_ms: 0, end_ms: 9000, text, uncertain: false,
    words: words.map((t, k) => ({ s: k * 100, e: k * 100 + 90, t, ...(doubt.includes(k) ? { u: true } : {}) })) });
const show = (segment, { fixes = [], find = '', views = null, view = 'original' } = {}) => {
    p.d.segments = [segment];
    p.d.suggestions = fixes.map((from, id) => ({ id, line: 0, from, to: 'x', reason: '' }));
    p.find = find;
    p.d.views = views;
    p.view = view;
    return p.lineParts(0);
};
/** Each piece with its marks: u a doubtful word, s a suggested fix, f found, c to check. */
const marks = (parts) => JSON.parse(JSON.stringify(parts.map((x) => [x.t, ['u', 's', 'f', 'c'].filter((m) => x[m] !== undefined && x[m] !== false).join('')])));
const words = (parts) => parts.map((x) => x.t).join('');

test('a doubtful word, an open fix and a word that Find found: all three show in one line', { skip }, () => {
    const text = 'We pay fifteen thousand for the website by Friday.';
    const parts = show(line(text, [2]), { fixes: ['website'], find: 'friday' });
    assert.deepEqual(marks(parts), [['We pay ', ''], ['fifteen', 'u'], [' thousand for the ', ''], ['website', 's'], [' by ', ''], ['Friday', 'f'], ['.', '']]);
    assert.equal(words(parts), text);
    assert.equal(p.useWords(0), false);
});

test('each of them alone beside the doubtful word', { skip }, () => {
    const text = 'We pay fifteen thousand by Friday.';
    assert.deepEqual(marks(show(line(text, [2]), { fixes: ['Friday'] })), [['We pay ', ''], ['fifteen', 'u'], [' thousand by ', ''], ['Friday', 's'], ['.', '']]);
    assert.deepEqual(marks(show(line(text, [2]), { find: 'pay' })), [['We ', ''], ['pay', 'f'], [' ', ''], ['fifteen', 'u'], [' thousand by Friday.', '']]);
    // One letter in Find looks for nothing yet: the doubt stays all the same.
    assert.deepEqual(marks(show(line(text, [2]), { find: 'p' })), [['We pay ', ''], ['fifteen', 'u'], [' thousand by Friday.', '']]);
});

test('a fix over a doubtful word, and a search over both: every piece has all its marks', { skip }, () => {
    const text = 'We pay fifteen thousand by Friday.';
    const parts = show(line(text, [2]), { fixes: ['fifteen thousand'], find: 'PAY FIFTEEN' });
    assert.deepEqual(marks(parts), [['We ', ''], ['pay ', 'f'], ['fifteen', 'usf'], [' thousand', 's'], [' by Friday.', '']]);
    assert.equal(words(parts), text);
    // Half a word found inside the doubtful one.
    assert.deepEqual(marks(show(line(text, [2]), { fixes: ['fifteen'], find: 'teen' })), [['We pay ', ''], ['fif', 'us'], ['teen', 'usf'], [' thousand by Friday.', '']]);
});

test('from right to left too: the same letters in the same order', { skip }, () => {
    const text = 'ہم ویب سائٹ کے پندرہ ہزار روپے جمعے تک دیں گے۔';
    const parts = show(line(text, [4]), { fixes: ['پندرہ ہزار'], find: 'ہزار روپے' });
    assert.deepEqual(marks(parts), [['ہم ویب سائٹ کے ', ''], ['پندرہ', 'us'], [' ', 's'], ['ہزار', 'sf'], [' روپے', 'f'], [' جمعے تک دیں گے۔', '']]);
    assert.equal(words(parts), text);
    const arabic = 'السِّعرُ خمسةَ عشرَ ألفَ ريال، أليس كذلك؟';
    const marked = show(line(arabic, [1, 2]), { fixes: ['ألفَ'], find: 'ريال' });
    assert.deepEqual(marks(marked), [['السِّعرُ ', ''], ['خمسةَ', 'u'], [' ', ''], ['عشرَ', 'u'], [' ', ''], ['ألفَ', 's'], [' ', ''], ['ريال', 'f'], ['، أليس كذلك؟', '']]);
    assert.equal(words(marked), arabic);
});

test('the doubtful one of two equal words, and a click on it plays that one', { skip }, () => {
    const parts = show(line('the price of the shop and the price of the site', [7]), { fixes: ['shop'] });
    assert.deepEqual(marks(parts), [['the price of the ', ''], ['shop', 's'], [' and the ', ''], ['price', 'u'], [' of the site', '']]);
    assert.equal(parts.find((x) => x.u).at, 700);
    // The engine gave no time for a word, or wrote it another way than it stands in the line: the others are found all the same.
    assert.deepEqual(marks(show(line('So, the price is fifteen.', [2], ['the', 'prize', 'fifteen']), { find: 'so' })), [['So', 'f'], [', the price is ', ''], ['fifteen', 'u'], ['.', '']]);
});

test('an edited line has no doubt left, and a fix that does not stand in it marks nothing', { skip }, () => {
    const text = 'We pay fifteen thousand.';
    assert.deepEqual(marks(show(line(text, [], []), { fixes: ['fifty'], find: 'thousand' })), [['We pay fifteen ', ''], ['thousand', 'f'], ['.', '']]);
});

test('without a fix and without a search the words stay as they were: each one can be heard', { skip }, () => {
    show(line('We pay fifteen thousand.', [2]));
    assert.equal(!! p.useWords(0), true);
});

test('in a view the doubtful word keeps its mark too, and Find reads the line as it is shown', { skip }, () => {
    const views = { status: 'ready', roman: ['Hum [?pandrah] hazar dein ge.'], kept: {} };
    const parts = show(line('ہم پندرہ ہزار دیں گے۔', [1]), { views, view: 'roman', find: 'hum pandrah' });
    assert.deepEqual(marks(parts), [['Hum ', 'f'], ['pandrah', 'uf'], [' hazar dein ge.', '']]);
    assert.deepEqual([JSON.stringify(p.hits()), p.isHit(0)], ['[0]', true]);
    p.find = '[?';
    assert.deepEqual([p.hits().length, p.isHit(0)], [0, false]);
    // A line that could not be written in the view shows the words as transcribed, with their doubt.
    assert.deepEqual(marks(show(line('ہم پندرہ ہزار دیں گے۔', [1]), { views: { ...views, roman: [null] }, view: 'roman' })), [['ہم ', ''], ['پندرہ', 'u'], [' ہزار دیں گے۔', '']]);
});

test('whatever is marked, no letter is lost, doubled or moved', { skip }, () => {
    let seed = 7;
    const any = (n) => { seed = (seed * 16807) % 2147483647; return seed % n; };
    const pool = ['fifteen', 'the', 'a', 'I', '4,000', 'قیمت', 'پندرہ', 'می\u200Cخواہم', 'السِّعر', 'ہے۔', 'cafe\u0301', '👍🏽', 'a', 'the', '(see', 'notes)', '[unclear]', '$50', '.*'];
    for (let n = 0; n < 400; n++) {
        const list = Array.from({ length: 1 + any(9) }, () => pool[any(pool.length)]);
        const text = list.join(any(4) ? ' ' : '  ');
        const doubt = list.map((_, k) => k).filter(() => any(3) === 0);
        const piece = () => { const from = any(list.length); return list.slice(from, from + 1 + any(3)).join(' '); };
        const parts = show(line(text, doubt, list), { fixes: Array.from({ length: any(3) }, piece), find: any(3) ? piece() : '' });
        assert.equal(words(parts), text);
        assert.ok(parts.every((x) => x.t !== ''));
        // Every doubtful word is marked from its first letter to its last.
        assert.equal(parts.filter((x) => x.u).map((x) => x.t).join(''), doubt.map((k) => list[k]).join(''), JSON.stringify([text, doubt]));
    }
});
