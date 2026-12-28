// The first of two models is late: what anybody reads of a line as finished, played with the messages of a call in short. Each mistake
// that the check must find is made once.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { answersOf, EVERY_LINE, readCall } from './call.mjs';
import { finishedOf, readsOf, wordsIn, usedUpOf } from './checks.mjs';
import { ALL_FAULTS, FAULTS } from './faults.mjs';

const LATE = 'every-line-two-late';
const WRONG = 'every-line-two-late-wrong';
const TOO_LATE = 'every-line-two-too-late';
const CORRECTS = 'every-line-two-corrects';
const SECOND = 'claude-sonnet-5-6';
/** From the last word of a line: its end, the text of the second model at the end of the time, and that of the first one. */
const [FINAL_MS, IN_TIME_MS, BACK_MS] = [900, 1_960, 4_950];
const HAS_NUMBER = /\d/;

const theirsOf = (name) => readCall(FAULTS[name].of, FAULTS[name]).lines.filter(({ side }) => side === 'them');
const shows = (line, at_ms, text, { doubt = [], state = 'settled', was } = {}) => ({ type: 'line.translation', at_ms: line.end_ms + at_ms, data: { line: { id: `them-${line.n}`, end_ms: line.end_ms, translation: { text, state, doubt, was } } } });
/** What a right app says: what ear 1 wrote while the line is open, and then each text that is to be read, once. */
const right = (name) => (line) => [
  shows(line, FINAL_MS, line.translated, { state: 'moving' }),
  ...FAULTS[name].reads(line).map((text, i) => shows(line, [IN_TIME_MS, BACK_MS][i], text, { was: i === 1 ? FAULTS[name].tells?.(line) : undefined })),
];
const faultsOf = (name, says = right(name)) => {
  const lines = theirsOf(name).map((line) => ({ line, row: { id: `them-${line.n}`, line: { end_ms: line.end_ms } } }));
  const messages = lines.flatMap(({ line }) => says(line)).sort((a, b) => a.at_ms - b.at_ms);
  return readsOf({ lines: lines.map(({ line, row }) => ({ line, row, reads: FAULTS[name].reads(line), tells: FAULTS[name].tells?.(line) })), messages, within_ms: 2_000 });
};
/** The same call, and in the first line that `picks` something is different. */
const but = (name, picks, changes) => {
  const one = theirsOf(name).find(picks);
  return faultsOf(name, (line) => (line.n === one.n ? changes(line, right(name)(line)) : right(name)(line)));
};
const any = () => true;
const withNumber = ({ by_openai }) => HAS_NUMBER.test(by_openai);
const another = (text) => text.replace(/\d+/, '9000');

test('a right app is right in each of them', () => {
  for (const name of [LATE, WRONG, TOO_LATE, CORRECTS]) assert.deepEqual(faultsOf(name), [], name);
});

test('the three are played with all others, and ask of each line what the rule says', () => {
  for (const name of [LATE, WRONG, TOO_LATE]) assert.ok(ALL_FAULTS.includes(name), name);
  const reads = (name) => theirsOf(name).map((line) => FAULTS[name].reads(line).map((text) => Object.keys(line).find((key) => line[key] === text)));
  const [both, second] = [['by_openai', 'by_first'], ['by_openai']];
  assert.deepEqual(reads(LATE), [both, both, both, both]);
  assert.deepEqual(reads(WRONG), [both, second, second, both], 'a right price never gives way to another one');
  assert.deepEqual(reads(TOO_LATE), [second, second, second, second]);
  for (const name of [LATE, WRONG, TOO_LATE]) {
    for (const line of theirsOf(name)) assert.equal(FAULTS[name].stands(line), FAULTS[name].reads(line).at(-1), 'what stands there at the end is what was read last');
  }
});

test('the two models and the live engine write three different texts, so nobody is taken for another one', () => {
  for (const name of [LATE, WRONG, TOO_LATE]) {
    const call = readCall(FAULTS[name].of, FAULTS[name]);
    for (const line of theirsOf(name)) {
      const [first, second] = [EVERY_LINE, SECOND].map((model) => call.every_line(line, model));
      assert.equal(new Set([line.translated, first, second]).size, 3, `${name}, line ${line.n}`);
      assert.equal(second, line.by_openai);
      assert.equal(first === line.by_first, name !== WRONG || !withNumber(line), `${name}, line ${line.n}`);
      assert.ok(answersOf(call).some(({ engine, writes }) => engine === EVERY_LINE && writes === first), 'the pretend company says it');
    }
  }
  const [price] = theirsOf(WRONG).filter(withNumber).map((line) => FAULTS[WRONG].every_line(line, EVERY_LINE));
  assert.match(price, /9000/);
});

const corrected = (line) => FAULTS[CORRECTS].reads(line)[0] !== line.by_openai;

test('a line that is taken back tells what stood there, and one of them had another name', () => {
  assert.ok(ALL_FAULTS.includes(CORRECTS));
  const lines = theirsOf(CORRECTS);
  assert.deepEqual(lines.filter(corrected).map((line) => FAULTS[CORRECTS].tells(line)), ['هذا مناسب لخالد.']);
  // Into Arabic other words for the same are told as well.
  for (const name of [LATE, CORRECTS]) for (const line of theirsOf(name)) assert.equal(FAULTS[name].tells(line), FAULTS[name].reads(line)[0], name);
  for (const line of theirsOf(TOO_LATE)) assert.equal(FAULTS[TOO_LATE].tells(line), undefined, 'nobody took it back');
  const call = readCall(FAULTS[CORRECTS].of, FAULTS[CORRECTS]);
  for (const line of lines) assert.deepEqual([SECOND, EVERY_LINE].map((model) => call.every_line(line, model)), FAULTS[CORRECTS].reads(line));
});

for (const [name, says_it, find] of [
  ['a corrected name comes without a word', /line 7 tells on number 2 that undefined stood there before/, () => but(CORRECTS, corrected, (line, [live, second]) => [live, second, shows(line, BACK_MS, line.by_first)])],
  ['the line tells another text than the one that was read', /line 7 tells on number 2 that .* stood there before/, () => but(CORRECTS, corrected, (line, [live, second]) => [live, second, shows(line, BACK_MS, line.by_first, { was: line.by_openai })])],
  ['other words come without a word', /line 1 tells on number 2 that undefined stood there before/, () => but(LATE, any, (line, [live, second]) => [live, second, shows(line, BACK_MS, line.by_first)])],
  ['the text of the second model stays', /line 1 had 1 finished translations, and not 2/, () => but(LATE, any, (_, [live, second]) => [live, second])],
  ['a third text comes', /line 1 had 3 finished translations, and not 2/, (line = theirsOf(LATE)[0]) => but(LATE, any, (_, all) => [...all, shows(line, 5_500, line.translated)])],
  ['the second one takes it back again', /line 1 had 3 finished translations/, () => but(LATE, any, (line, all) => [...all, shows(line, 5_500, line.by_openai)])],
  ['nobody stands in, and only the first one comes', /line 1 had 1 finished translations.*after 4\.95 s/, () => but(LATE, any, (_, [live, , first]) => [live, first])],
  ['the live engine stands in and not the second model', /line 1 says as number 1 /, () => but(LATE, any, (line, [live, , first]) => [live, shows(line, IN_TIME_MS, line.translated), first])],
  ['the live engine takes the line back and not the first model', /line 1 says as number 2 /, () => but(LATE, any, (line, [live, second]) => [live, second, shows(line, BACK_MS, line.translated)])],
  ['the two come in the other order', /line 1 says as number 1 .*line 1 says as number 2 /, () => but(LATE, any, (line, [live]) => [live, shows(line, IN_TIME_MS, line.by_first), shows(line, BACK_MS, line.by_openai)])],
  ['one letter of the first model is another one', /line 1 says as number 2 /, () => but(LATE, any, (line, [live, second]) => [live, second, shows(line, BACK_MS, line.by_first.slice(0, -1))])],
  ['the second model stands in after the time of the server', /after 2\.40 s/, () => but(LATE, any, (line, [live, , first]) => [live, shows(line, 2_400, line.by_openai), first])],
  ['the first one takes it back after 6 s', /line 1 was taken back 6\.05 s after its last word/, () => but(LATE, any, (line, [live, second]) => [live, second, shows(line, 6_050, line.by_first)])],
  ['the right text of the first one has a mark', /line 1 has a mark on number 2/, () => but(LATE, any, (line, [live, second]) => [live, second, shows(line, BACK_MS, line.by_first, { doubt: [{}] })])],
  ['the text of the second one has a mark', /line 1 has a mark on number 1/, () => but(LATE, any, (line, [live, , first]) => [live, shows(line, IN_TIME_MS, line.by_openai, { doubt: [{}] }), first])],
  ['nothing is ever finished', /line 1 had 0 finished translations/, () => but(LATE, any, (_, [live]) => [live])],
  ['a wrong price takes the place of the right one without a mark', /line 3 had 2 finished translations, and not 1/, () => but(WRONG, withNumber, (line, all) => [...all, shows(line, BACK_MS, another(line.by_first))])],
  ['a wrong price takes the place of the right one with a mark', /line 3 had 2 finished translations, and not 1/, () => but(WRONG, withNumber, (line, all) => [...all, shows(line, BACK_MS, another(line.by_first), { doubt: [{}] })])],
  ['a wrong price only puts a mark on the right one', /line 3 had 2 finished translations, and not 1/, () => but(WRONG, withNumber, (line, all) => [...all, shows(line, BACK_MS, line.by_openai, { doubt: [{}] })])],
  ['a right text beside a wrong price is not taken either', /line 1 had 1 finished translations, and not 2/, () => but(WRONG, any, (_, [live, second]) => [live, second])],
  ['a first model that is much too late still takes the line', /line 1 had 2 finished translations, and not 1/, () => but(TOO_LATE, any, (line, all) => [...all, shows(line, 5_900, line.by_first)])],
]) test(`found: ${name}`, () => assert.match(find().join('; '), says_it));

test('a text that is sent once more is no new one, and a line has only its own', () => {
  const [line] = theirsOf(LATE);
  const [live, second, first] = right(LATE)(line);
  const again = { ...second, at_ms: second.at_ms + 300, type: 'line.settled' };
  assert.deepEqual(finishedOf([live, second, again, first], 'them-1').map(({ text }) => text), [line.by_openai, line.by_first]);
  assert.deepEqual(finishedOf([live, second, first], 'them-3'), [], 'of another line');
});

test('what the late first model writes is looked for in every log', () => {
  for (const name of [LATE, WRONG, TOO_LATE]) {
    const words = wordsIn(readCall(FAULTS[name].of, FAULTS[name]));
    for (const line of theirsOf(name)) assert.ok([line.text, line.translated, line.by_first].every((text) => words.includes(text)), `${name}, line ${line.n}`);
  }
  assert.ok(wordsIn(readCall('ten-lines')).every((text) => typeof text === 'string' && text), 'a call without such a text has no empty word');
});

test('a call tells once that a simpler translator goes on, and only when it is so', () => {
  const USED_UP = 'every-line-two-used-up';
  assert.ok(ALL_FAULTS.includes(USED_UP));
  const call = readCall(FAULTS[USED_UP].of, FAULTS[USED_UP]);
  assert.equal(call.translator_cents, 1);
  // The other model would write something else: so the call shows who translated.
  for (const line of theirsOf(USED_UP)) assert.notEqual(call.every_line(line, FAULTS[USED_UP].used_up), FAULTS[USED_UP].stands(line));
  const said = (...all) => all.map((from, i) => ({ type: 'call.state', at_ms: 1_000 * (i + 1), data: from === undefined ? {} : { translator_used_up_ms: from } }));
  assert.deepEqual([usedUpOf(said(undefined, 1_900, 1_900), true), usedUpOf(said(undefined, undefined), false)], [[], []]);
  assert.match(usedUpOf(said(undefined), true).join(), /nobody is told/);
  assert.match(usedUpOf(said(undefined, 1_900), false).join(), /used up at/);
  assert.match(usedUpOf(said(undefined, 1_900, 2_900), true).join(), /2 times/);
  assert.match(usedUpOf(said(undefined, 1_900, undefined), true).join(), /taken back/);
  assert.match(usedUpOf(said(5_000), true).join(), /later than it is told/);
});
