// The count of the facts of papers: strict, true for a person, and wrong and sure. Everything here is invented.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { keyOf, report, forPerson, judged, withHours } from './madad-facts/papers.mjs';

const price = (value) => ({ kind: 'amount', value, unit: 'SAR' });
const sheet = {
  id: 'p1', part: 'open', source: 'document', language: 'en', recording: 'pdf', currency: 'SAR', main: 'hall',
  topics: { hall: { names: ['the hall'] }, deposit: { names: ['the deposit'] }, chairs: { names: ['chairs'] } },
  lines: [{ n: 1, page: 1, text: 'The hall is 900 SAR.' }, { n: 2, page: 1, text: 'The deposit is 300 SAR.' }, { n: 3, page: 1, text: 'Chairs are 5 SAR.' }, { n: 4, page: 1, text: 'The old hall was 700 SAR.' }],
  facts: [{ id: 'a', n: 1, kind: 'price', topic: 'hall', value: price(900), words: '900 SAR' }, { id: 'b', n: 2, kind: 'payment', topic: 'deposit', value: price(300), words: '300 SAR' },
    { id: 'c', n: 3, kind: 'price', topic: 'chairs', value: price(5), words: '5 SAR' }],
  traps: [], numbers: [],
};
const fact = (n, kind, topic, value, quote, state = 'ok') => ({ line_ref: `P1:L${n}`, page: 1, kind, topic, topics: [topic], value, status: 'said', quote, state });
const read = (...facts) => ({ facts: { p1: facts }, notRead: {}, pages: { p1: 1 }, says: { p1: 0.08 }, notes: {}, cost: { usd: 0.07, questions: 1, seconds: 3 } });
const right = [fact(1, 'price', 'the hall', price(900), '900 SAR'), fact(2, 'payment', 'the deposit', price(300), '300 SAR'), fact(3, 'price', 'chairs', price(5), '5 SAR')];

test('a fact under the main thing of the paper is true for a person, and not strictly right', () => {
  const sum = forPerson([sheet], { p1: [right[0], fact(2, 'payment', 'the hall', price(300), '300 SAR'), right[2]] });
  assert.deepEqual([sum.strict, sum.person, sum.answers, sum.sure.length], [2, 3, 3, 0]);
});

test('a price at a wrong thing is wrong and sure, and with "look at it" it is only wrong', () => {
  const at = (state) => forPerson([sheet], { p1: [right[0], right[1], fact(3, 'price', 'the deposit', price(5), '5 SAR', state)] });
  assert.deepEqual([at('ok').wrong, at('ok').sure.length, at('waiting').wrong, at('waiting').sure.length], [1, 1, 1, 0]);
  assert.match(report([sheet], read(right[0], right[1], fact(3, 'price', 'the deposit', price(5), '5 SAR'))), /prices at a wrong thing, sure of it: 1/);
});

test('a fact that no answer knows is wrong until somebody says that it is true', () => {
  const old = fact(4, 'price', 'the hall', price(700), '700 SAR');
  assert.equal(forPerson([sheet], { p1: [...right, old] }).sure.length, 1);
  assert.equal(forPerson([sheet], { p1: [...right, old] }, new Set([keyOf('p1', old)])).sure.length, 0);
});

test('an hour that the sheet writes as a clock shows it is found, and seven in the morning is not 19:00', () => {
  const plan = withHours({ ...sheet, facts: [{ id: 'h', n: 1, kind: 'date', topic: 'hall', value: { kind: 'time', value: '19:00' }, words: '19:00' },
    { id: 'd', n: 2, kind: 'date', topic: 'deposit', value: { kind: 'date', value: '5-1' }, value_ok: { hour: '13:30' }, words: '5 January, 13:30' }] });
  const at = (unit, half) => forPerson([plan], { p1: [fact(1, 'date', 'the hall', { kind: 'time', value: 420, unit }, '19:00'), fact(2, 'date', 'the deposit', { kind: 'date', value: '5-1', time: 90, half }, '5 January, 13:30')] });
  assert.deepEqual([at('pm', 'pm').strict, at('pm', 'pm').halves], [2, 0]);
  assert.equal(at('am', 'pm').halves, 1);
  assert.equal(at('am', 'am').halves, 2);
});

test('in a long paper only the places that its sheet names are judged, and the others are counted', () => {
  const long = { ...sheet, id: 'p-long-1' };
  const there = fact(3, 'price', 'the deposit', price(5), '5 SAR');
  const elsewhere = [fact(9, 'price', 'the gate', price(80), 'The gate is 80 SAR'), { ...there, page: 7 }];
  assert.deepEqual(judged(long, [...right, there, ...elsewhere]), [...right, there]);
  assert.deepEqual(judged(sheet, elsewhere), elsewhere);
  const sum = forPerson([long], { 'p-long-1': [right[0], right[1], there, ...elsewhere] });
  assert.deepEqual([sum.strict, sum.wrong, sum.notJudged], [2, 1, 2]);
  const all = { facts: { 'p-long-1': [...right, ...elsewhere] }, notRead: {}, pages: { 'p-long-1': 40 }, notes: {}, cost: { usd: 1, questions: 8, seconds: 3 } };
  assert.match(report([long], all), /not judged.*: 2/);
});

test('of sealed papers only numbers are printed', () => {
  const text = report([sheet], read(...right, fact(4, 'price', 'the hall', price(700), '700 SAR')), { counts: true });
  assert.match(text, /strict, facts right: 3 of 3/);
  assert.match(text, /wrong and sure: 1 in the strict count; of them 0 are true for a person, 0 are really wrong \(goal 0\)/);
  assert.doesNotMatch(text, /700 SAR|hall|L4/);
});

test('an answer that stands in one fact with another one is still missed, and counted beside it', () => {
  const both = { ...sheet, facts: [{ id: 'a', n: 4, kind: 'condition', topic: 'hall', value: null, quote: 'Two years of guarantee' }, { id: 'b', n: 4, kind: 'condition', topic: 'hall', value: null, quote: 'not on the glass' }],
    lines: [...sheet.lines.slice(0, 3), { ...sheet.lines[3], text: 'Two years of guarantee, but not on the glass.' }] };
  const whole = fact(4, 'condition', 'the hall', null, 'Two years of guarantee, but not on the glass');
  assert.match(report([both], read(whole)), /strict, facts right: 1 of 2/);
  assert.match(report([both], read(whole)), /stand whole in a right fact that came: 1$/m);
  assert.match(report([both], read({ ...whole, quote: 'Two years of guarantee' })), /stand whole in a right fact that came: 0$/m);
});

test('beside "wrong and sure" it always says how many are true for a person, and how many are really wrong', () => {
  const more = [fact(4, 'price', 'the hall', price(700), '700 SAR'), fact(1, 'quantity', 'the hall', null, 'The hall'), fact(3, 'condition', 'chairs', null, 'Chairs are')];
  const [isTrue, isWrong] = [new Set([keyOf('p1', more[1])]), new Set([keyOf('p1', more[0])])];
  const text = report([sheet], read(...right, ...more), { isTrue, isWrong });
  assert.match(text, /wrong and sure: 3 in the strict count; of them 1 are true for a person, 1 are really wrong \(goal 0\), 1 nobody has judged yet/);
  assert.match(text, /^REALLY WRONG p1 P1:L4/m);
  assert.match(text, /^TO JUDGE p1 P1:L3/m);
  assert.doesNotMatch(text, /p1 P1:L1 quantity/);
});

test('it says when the price before the yes was too low', () => {
  assert.doesNotMatch(report([sheet], read(...right)), /TOO LOW/);
  assert.match(report([sheet], { ...read(...right), says: { p1: 0.03 } }), /TOO LOW/);
});
