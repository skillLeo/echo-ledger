// The measuring of a call, on messages written here: times, lines that are lost, doubled or cut, and what the bench counts.
//   node --test tools/madad-whole-call/measure.test.mjs       (MADAD_STARTER: with it the words and numbers are counted too)

import assert from 'node:assert/strict';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, test } from 'node:test';
import { readCall } from './call.mjs';
import { timesOf } from './checks.mjs';
import { count as byTheBench, groupsOf, measure, spread } from './measure.mjs';
import { readFolder, REAL_CALLS, samplesOf, scriptOf, together, wavOf } from './real.mjs';

const CALL = {
  sides: { me: { speaks: 'en', reads: 'en' }, them: { speaks: 'en', reads: 'ar' } },
  lines: [
    { n: 1, side: 'them', text: 'Good morning, can you hear me?', facts: [], start_ms: 1000, end_ms: 3000 },
    { n: 2, side: 'me', text: 'Yes, I hear you very well.', facts: [], start_ms: 4000, end_ms: 6000 },
    { n: 3, side: 'them', text: 'I pay fifteen percent today.', facts: [['percent', 15, null, null]], start_ms: 7000, end_ms: 10_000 },
    { n: 4, side: 'them', text: 'And the rest comes in March.', facts: [], start_ms: 10_500, end_ms: 13_000 },
  ],
};
/** What the ears made of each line; every caption takes 0.7 s to its first word, 1.2 s to be settled and 2 s to its translation. */
const HEARD = [
  { side: 'them', at: [1000, 3000], text: 'Good morning, can you hear me?' },
  { side: 'me', at: [4000, 6000], text: 'Yes, I hear you very well.' },
  { side: 'them', at: [7000, 10_000], text: 'I pay 15% today.', facts: [{ value: 15, state: 'clear', in_shown: [6, 9] }] },
  { side: 'them', at: [10_500, 13_000], text: 'And the rest comes in March.' },
];
function messagesOf(heard) {
  const rows = heard.flatMap(({ side, at: [start_ms, end_ms], text, facts = [], reds = [], late = 0, translated = true }, i) => {
    const line = (more = {}) => ({ id: `${side}-${i}`, side, n: i, start_ms, end_ms, shown: { text }, heard: { text }, facts, ...more });
    const settled = { state: 'settled', text: 'x' };
    return [
      { type: 'line.words', at_ms: start_ms + 700 + late, data: { line_id: `${side}-${i}` } },
      { type: 'line.final', at_ms: end_ms + 300, data: { line: line({ translation: { state: 'moving', text: 'x' } }) } },
      { type: 'line.settled', at_ms: end_ms + 1200 + late, data: { line: line({ translation: { state: 'moving', text: 'x' } }), changed: false } },
      ...reds.map(([at_ms, state]) => ({ type: 'line.changed', at_ms, data: { line: line({ facts: facts.map((fact) => ({ ...fact, state })), translation: { state: 'moving', text: 'x' } }) } })),
      ...(translated ? [{ type: 'line.translation', at_ms: end_ms + 2000 + late, data: { line: line({ translation: settled }) } }] : []),
    ];
  }).sort((a, b) => a.at_ms - b.at_ms);
  return Buffer.from([{ madad_call: '1.3.0' }, ...rows.map((row, seq) => ({ v: 1, seq, call: 'c', ...row }))].map((row) => `${JSON.stringify(row)}\n`).join(''));
}
/** Without the bench: no word is wrong and there is no number. The rows it was asked about are kept. */
const asked = [];
const nothing = (rows) => { asked.splice(0, asked.length, ...rows); return Promise.resolve(rows.map(() => ({ words: 1, wrong_words: 0, facts: [] }))); };
const of = (heard, count = nothing) => measure({ call: CALL, bytes: messagesOf(heard), count });
const but = (n, change) => HEARD.map((row, i) => (i === n - 1 ? { ...row, ...change } : row));

test('a call in which all is well', async () => {
  const all = await of(HEARD);
  assert.deepEqual([all.captions, all.lost, all.doubled, all.strange, all.untranslated], [4, [], [], 0, 0]);
  assert.deepEqual([all.first, all.settled, all.translated], [{ n: 4, middle: 700, most: 700 }, { n: 4, middle: 1200, most: 1200 }, { n: 3, middle: 2000, most: 2000 }]);
  assert.deepEqual(asked.map(({ truth }) => truth), CALL.lines.map(({ text }) => text));
});

test('the slowest line is in the number for 95 of 100', async () => {
  const all = await of(but(4, { late: 900 }));
  assert.deepEqual([all.first.middle, all.first.most, all.settled.most, all.translated.most], [700, 1600, 2100, 2900]);
  assert.deepEqual(spread(Array.from({ length: 100 }, (_, i) => 100 - i)), { n: 100, middle: 50, most: 95 });
  assert.deepEqual(spread([]), { n: 0, middle: undefined, most: undefined });
});

test('a line that nobody heard is lost, and one from the other side does not stand for it', async () => {
  assert.deepEqual((await of(HEARD.filter((_, i) => i !== 2))).lost, [3]);
  const other = await of(but(3, { side: 'me' }));
  assert.deepEqual([other.lost, other.strange], [[3], 1]);
});

test('a line that stands there twice is doubled, one that was cut is not', async () => {
  assert.deepEqual((await of([...HEARD, { side: 'them', at: [7100, 9900], text: 'I pay 15% today.' }])).doubled, [3]);
  assert.deepEqual((await of([...HEARD, { side: 'them', at: [7100, 9900], text: 'I play fifteen for sent.' }])).doubled, [3]);
  const again = [...but(3, { at: [7000, 8600] }), { side: 'them', at: [8700, 10_000], text: 'I pay 15% today.' }];
  assert.deepEqual((await of(again)).doubled, [3]);
  const cut = await of([...but(3, { at: [7000, 8200], text: 'I pay', facts: [] }), { side: 'them', at: [8300, 10_000], text: '15% today.' }]);
  assert.deepEqual([cut.captions, cut.doubled, cut.lost], [5, [], []]);
  assert.equal(asked[2].heard, 'I pay 15% today.');
});

test('the first words of a line that the next stream writes again are those that stood there first', () => {
  const line = (id, more) => ({ id, side: 'me', n: 1, start_ms: 4000, shown: { text: 'Yes,' }, facts: [], ...more });
  const again = (gone_ms, start_ms = 4000) => timesOf(CALL, Buffer.from([
    { type: 'line.words', at_ms: 4600, data: { line: line('me-1') } },
    { type: 'line.settled', at_ms: 6100, data: { line: line('me-1', { end_ms: 5800, cut: true }) } },
    { type: 'line.gone', at_ms: gone_ms, data: { line_id: 'me-1', reason: 'empty' } },
    { type: 'line.words', at_ms: 9000, data: { line: line('me-2', { start_ms }) } },
    { type: 'line.settled', at_ms: 10_000, data: { line: line('me-2', { start_ms, end_ms: 6000 }) } },
  ].map((one) => `${JSON.stringify(one)}\n`).join(''))).said[1].row;
  assert.deepEqual([again(9000).id, again(9000).words_at, again(9000).settled_at], ['me-2', 4600, 10_000]);
  // Another line, or one that came long after the first had gone: nothing of the first counts for it.
  const others = [again(7000), again(9000, 4100)].map(({ id, words_at }) => [id, words_at]);
  assert.deepEqual(others, [['me-1', 4600], ['me-1', 4600]]);
});

test('two lines in one caption are both there', async () => {
  const joined = await of([HEARD[0], HEARD[1], { side: 'them', at: [7000, 13_000], text: 'I pay 15% today. And the rest comes in March.' }]);
  assert.deepEqual([joined.captions, joined.lost, joined.doubled, asked.length], [3, [], [], 3]);
  assert.equal(asked[2].truth, 'I pay fifteen percent today. And the rest comes in March.');
  assert.deepEqual(groupsOf(CALL.lines, []).groups.length, 4);
});

test('how long a line was red, and where', async () => {
  const facts = [{ value: 50, state: 'ask', in_shown: [6, 9] }];
  const went = await of(but(3, { text: 'I pay 50% today.', facts: [{ ...facts[0], state: 'clear' }], reds: [[12_100, 'checking'], [13_200, 'clear']] }));
  assert.deepEqual([went.red.n, went.red.middle, went.red.still], [1, 1100, 0]);
  const stays = await of([...but(3, { at: [7000, 8000], text: 'I pay', facts: [] }), { side: 'them', at: [8100, 10_000], text: '50% today.', facts: [{ ...facts[0], in_shown: [0, 3] }] }]);
  assert.deepEqual([stays.red.n, stays.red.still, asked[2].marked], [0, 1, [[6, 9]]]);
});

test('a place that asks shows two spellings, and is counted as said once', async () => {
  const readings = [{ value: 15, text: '15%' }, { value: 50, text: '50%' }];
  await of(but(3, { text: 'I pay 15% or 50%? today.', facts: [{ value: 15, state: 'ask', in_shown: [6, 17], readings }] }));
  assert.deepEqual([asked[2].heard, asked[2].marked], ['I pay 15% today.', [[6, 9]]]);
  // One that is only looked at again stands there once, whatever else was heard; a place inside another one is that one.
  await of(but(3, { text: 'I pay 15% today.', facts: [{ value: 15, state: 'checking', in_shown: [6, 9], readings }, { value: 15, state: 'ask', in_shown: [6, 8], readings }] }));
  assert.deepEqual([asked[2].heard, asked[2].marked], ['I pay 15% today.', [[6, 9]]]);
});

test('a translation that never stands', async () => {
  const all = await of(but(1, { translated: false }));
  assert.deepEqual([all.untranslated, all.translated.n], [1, 2]);
});

describe('with the bench', { skip: process.env.MADAD_STARTER ? false : 'MADAD_STARTER is not set' }, () => {
  test('a wrong number is one only without its red line', async () => {
    const fact = (state) => ({ text: 'I pay 50% today.', facts: [{ value: 50, state, in_shown: [6, 9] }] });
    const [right, wrong, red, gone] = [await of(HEARD, byTheBench), await of(but(3, fact('clear')), byTheBench), await of(but(3, fact('ask')), byTheBench), await of(but(3, { text: 'I pay today.', facts: [] }), byTheBench)];
    assert.deepEqual([right, wrong, red, gone].map(({ facts }) => [facts.said, facts.right, facts.marked, facts.wrong.length, facts.gone.length]), [[1, 1, 0, 0, 0], [1, 0, 0, 1, 0], [1, 0, 1, 0, 0], [1, 0, 0, 0, 1]]);
    assert.deepEqual([right.words.them.wrong, wrong.words.them.wrong, right.words.me.wrong], [0, 1, 0]);
    assert.deepEqual(wrong.facts.wrong, [{ kind: 'percent', verdict: 'wrong', line: 3 }]);
  });
  test('a name counts like a number: another one, one that is gone, and one that nobody said', async () => {
    const call = { ...CALL, lines: CALL.lines.map((line) => (line.n === 2 ? { ...line, text: 'Thank you very much, Tariq.', facts: [['name', 'tariq', 'listed', 'Tariq']] } : line)) };
    const names = async (text, facts = []) => (await measure({ call, bytes: messagesOf(but(2, { text, facts })), count: byTheBench })).kinds.names;
    const red = [{ value: 'x', state: 'ask', in_shown: [21, 28] }];
    assert.deepEqual(await names('Thank you very much, Tarik.'), { said: 1, right: 1, marked: 0, wrong: 0, gone: 0 });
    assert.deepEqual(await names('Thank you very much, Patrick.'), { said: 1, right: 0, marked: 0, wrong: 1, gone: 0 });
    assert.deepEqual(await names('Thank you very much, Patrick.', red), { said: 1, right: 0, marked: 1, wrong: 0, gone: 0 });
    assert.deepEqual(await names('Thank you very much.'), { said: 1, right: 0, marked: 0, wrong: 0, gone: 1 });
    assert.deepEqual(await names('Thank you Bilal, very much, Tariq.'), { said: 1, right: 1, marked: 0, wrong: 1, gone: 0 });
  });
  test('a line that is heard wrong on purpose is right once the true value stands there', async () => {
    const call = { ...CALL, lines: CALL.lines.map((line) => (line.n === 3 ? { ...line, again: 'I pay fifty percent today.', red: { value: 50 }, facts: null } : line)) };
    const { kinds, facts } = await measure({ call, bytes: messagesOf(but(3, { text: 'I pay 50% today.', facts: [{ value: 50, state: 'clear', in_shown: [6, 9] }] })), count: byTheBench });
    assert.deepEqual([kinds['prices and numbers'], facts.wrong], [{ said: 1, right: 1, marked: 0, wrong: 0, gone: 0 }, []]);
  });
  test('a number behind a place that asks is not lost', async () => {
    const said = { n: 3, side: 'them', text: 'جی بالکل، پندرہ ہزار تین سو۔', facts: [['number', 15_300, null, null]], start_ms: 7000, end_ms: 10_000 };
    const call = { sides: { ...CALL.sides, them: { speaks: 'ur', reads: 'en' } }, lines: [said] };
    const shown = { side: 'them', at: [7000, 10_000], text: 'جی بالکل یا جی بلکل؟، 15,300۔', facts: [{ value: 'yes', state: 'ask', in_shown: [0, 20], readings: [{ text: 'جی بالکل' }, { text: 'جی بلکل' }] }, { value: 15_300, state: 'clear', in_shown: [22, 28] }] };
    const { facts } = await measure({ call, bytes: messagesOf([shown]), count: byTheBench });
    assert.deepEqual([facts.said, facts.right, facts.wrong, facts.gone], [1, 1, [], []]);
  });
  test('each fact is in one kind, and together they are all of them', async () => {
    const { kinds, facts } = await of(HEARD, byTheBench);
    assert.deepEqual([kinds['prices and numbers'].right, Object.values(kinds).reduce((sum, { said }) => sum + said, 0)], [1, facts.said]);
  });
  test('the words of a lost line are all wrong', async () => {
    const { words, facts } = await of(HEARD.filter((_, i) => i !== 2), byTheBench);
    assert.deepEqual([words.them.wrong > 3, facts.gone.length], [true, 1]);
  });
});

describe('the calls with voices', () => {
  for (const name of REAL_CALLS) {
    test(name, () => {
      const { sides, names, lines, title, project } = scriptOf(name);
      assert.ok(title && project && names.length >= 2 && lines.length >= 30);
      assert.ok(['me', 'them'].every((side) => sides[side].voice.voice && lines.some((line) => line.side === side)));
      assert.ok(lines.flatMap(({ facts }) => facts).length >= 20);
      // Each side says a person and the company.
      for (const side of ['me', 'them']) assert.ok(new Set(lines.filter((line) => line.side === side).flatMap(({ facts }) => facts).filter(([kind]) => kind === 'name').map(([, id]) => id)).size >= 2);
      // One of the voices knows no digits, and a digit would be a hint for whoever reads the script.
      assert.deepEqual(lines.filter(({ text }) => /\d/.test(text)), []);
      for (const { text, facts } of lines) for (const [, , , words] of facts) assert.ok(!words || text.includes(words), text);
    });
  }
  test('a time says its half of the day, and a number that is said twice counts twice', () => {
    const { lines } = scriptOf('en-ur');
    const factsOf = (words) => lines.find(({ text }) => text.includes(words)).facts;
    assert.deepEqual(factsOf('seven in the morning').slice(0, 2), [['time', 420, 'am', 'seven in the morning'], ['time', 360, 'pm', 'six in the evening']]);
    assert.deepEqual(factsOf('One five'), [['number', 15, null, 'Fifteen'], ['number', 15, null, 'One five']]);
  });
  test('the two sides are laid beside each other, also where they talk at the same time', () => {
    const script = { lines: [{ n: 1, side: 'them', before_ms: 1000, text: 'a' }, { n: 2, side: 'me', before_ms: -500, text: 'b' }] };
    const { call, tapes } = together(script, [Int16Array.from({ length: 16_000 }, () => 100), Int16Array.from({ length: 16_000 }, () => -200)]);
    assert.deepEqual(call.lines.map(({ start_ms, end_ms }) => [start_ms, end_ms]), [[1000, 2000], [1500, 2500]]);
    assert.deepEqual([call.duration_ms, tapes.me.length, tapes.them[15_999], tapes.them[16_000], tapes.them[32_000], tapes.me[24_000]], [9000, 144_000, 0, 16_000, 0, -16_000]);
    assert.deepEqual(samplesOf(wavOf(tapes.me), 'me'), tapes.me);
    assert.throws(() => samplesOf(Buffer.from('no sound at all, only words'), 'x'), /no WAV/);
  });
  test('a call out of its folder tells the app all that a call with tones does', () => {
    const folder = mkdtempSync(join(tmpdir(), 'madad-whole-call-'));
    try {
      const script = scriptOf(REAL_CALLS[0]);
      const { call, tapes } = together(script, script.lines.map(() => new Int16Array(1_600).fill(100)));
      writeFileSync(join(folder, 'call.json'), JSON.stringify(call));
      for (const side of ['me', 'them']) writeFileSync(join(folder, `${side}.wav`), wavOf(tapes[side]));
      const [read, tones] = [readFolder(folder), readCall('ten-lines')];
      // The app refuses a plan in which one of these is missing (desktop/src-tauri/tests/madad_whole_call.rs, `Plan`).
      for (const name of ['name', 'title', 'project', 'sides', 'names', 'commands', 'duration_ms']) assert.equal(typeof read[name], typeof tones[name], name);
      assert.deepEqual(read.commands, []);
      assert.equal(read.tapes.me.length, tapes.me.byteLength);
    } finally {
      rmSync(folder, { recursive: true });
    }
  });
});
