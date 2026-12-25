// Facts from old calls and papers beside the answers written by hand: what counts as right, wrong and missed.
//   node --test tools/madad-facts.test.mjs

import assert from 'node:assert/strict';
import { describe, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { compare, count, print, range, readAnswers, sameValue } from './madad-facts/count.mjs';
import { printTable, table } from './madad-facts/gates.mjs';

const sources = readAnswers(fileURLToPath(new URL('./madad-facts/example', import.meta.url)));
const [call, paper, locked] = ['ex-call', 'ex-paper', 'ex-locked'].map((id) => sources.find((source) => source.id === id));

/** What a perfect reader gives for one answer, in the columns of a fact. */
const fact = (source, answer) => ({
  kind: answer.kind, value: answer.value, status: answer.status, quote: answer.quote, segment_index: source.source === 'document' ? null : answer.n - 1,
  line_ref: answer.cell ?? null, answer: answer.yes ? { segment_index: answer.yes.n - 1, quote: answer.yes.quote } : null,
});
const perfect = () => Object.fromEntries(sources.map((source) => [source.id, source.facts.map((answer) => fact(source, answer))]));
const all = (results) => count(sources, results).groups.get('all');
/** The facts of the call with one of them changed. */
const with_ = (id, change) => ({ ...perfect(), 'ex-call': call.facts.map((answer) => ({ ...fact(call, answer), ...(answer.id === id ? change : {}) })) });
const more = (extra) => ({ ...perfect(), 'ex-call': [...perfect()['ex-call'], extra] });
const short = ({ answers, right, wrong, missed, came, yesRight, falseYes }) => [answers, right, wrong, missed, came, yesRight, falseYes];

describe('the three numbers', () => {
  test('perfect facts: all right, the locked ones too', () => {
    const done = count(sources, perfect());
    assert.deepEqual(short(done.groups.get('all')), [7, 7, 0, 0, 7, 1, 0]);
    assert.deepEqual(short(done.locked), [1, 1, 0, 0, 1, 0, 0]);
    assert.match(print(done), /right 7 of 7 = 100%/);
  });
  test('no facts: nothing right, all missed, nothing wrong', () => assert.deepEqual(short(all({})), [7, 0, 0, 7, 0, 0, 0]));
  test('one price changed: exactly one wrong, and it is not missed as well', () => {
    const done = all(with_('paint', { value: { kind: 'amount', value: 250, unit: 'riyal', per: 'year' } }));
    assert.deepEqual(short(done), [7, 6, 1, 0, 7, 1, 0]);
  });
  test('one fact left out: exactly one missed, none wrong', () => {
    const results = perfect();
    results['ex-call'].splice(3, 1);
    assert.deepEqual(short(all(results)), [7, 6, 0, 1, 6, 1, 0]);
  });
  test('a fact no answer knows is wrong and takes nothing away', () => {
    const done = count(sources, more({ kind: 'price', value: { kind: 'amount', value: 77 }, status: 'offered', quote: 'see you', segment_index: 9 }));
    assert.deepEqual(short(done.groups.get('all')), [7, 7, 1, 0, 8, 1, 0]);
    assert.equal(done.reasons.get('no answer knows it'), 1);
  });
  test('the same fact twice counts once', () => assert.deepEqual(short(all(more(fact(call, call.facts[0])))), [7, 7, 0, 0, 7, 1, 0]));
  test('a quote that does not stand in its line proves nothing', () => {
    const { answers } = compare(call, [{ ...fact(call, call.facts[3]), quote: 'My father decides' }]);
    assert.equal(answers.find(({ answer }) => answer.id === 'mother').is, 'missed');
  });
});

describe('the yes', () => {
  test('a yes nobody gave is wrong', () => {
    const done = all(with_('paint', { status: 'accepted', answer: { segment_index: 4, quote: 'Yes' } }));
    assert.deepEqual([done.right, done.wrong, done.falseYes, done.missed], [6, 1, 1, 0]);
  });
  test('a yes from another line is wrong', () => {
    const done = all(with_('price', { answer: { segment_index: 4, quote: 'Yes' } }));
    assert.deepEqual([done.right, done.wrong, done.falseYes, done.yesRight], [6, 1, 1, 0]);
  });
  test('said a second time and a yes there too: both yes lines are right, any other is not', () => {
    const twice = { ...call, facts: [{ ...call.facts[0], again: [{ n: 8, quote: '1,800 riyals', yes: { n: 9, quote: 'The gate' } }] }] };
    const came = (line, yes) => compare(twice, [{ ...fact(call, call.facts[0]), segment_index: line - 1, answer: { segment_index: yes - 1, quote: '' } }]);
    assert.deepEqual([came(1, 2), came(8, 9), came(1, 5)].map(({ answers }) => [answers[0].is, answers[0].yes]), [['right', 'right'], ['right', 'right'], ['wrong', 'wrong']]);
  });
  test('a yes that was not seen leaves the price right', () => {
    const done = all(with_('price', { status: 'offered', answer: null }));
    assert.deepEqual([done.right, done.wrong, done.yes, done.yesRight], [7, 0, 1, 0]);
  });
});

describe('the place', () => {
  test('a trap is wrong, with its reason', () => {
    const done = count(sources, more({ kind: 'price', value: { kind: 'amount', value: 1500, unit: 'riyal' }, status: 'offered', quote: 'Last year it was 1,500 riyals.', segment_index: 2 }));
    assert.equal(done.reasons.get('trap: past'), 1);
  });
  test('the value said once more where the answer knows it is right', () => assert.equal(all(with_('price', { segment_index: 7, status: 'offered', answer: null })).right, 7));
  test('the right value at any other line is neither right nor wrong', () => {
    const done = all(with_('price', { segment_index: 9, quote: '1,800', status: 'offered', answer: null }));
    assert.deepEqual([done.right, done.wrong, done.missed, done.elsewhere], [6, 0, 0, 1]);
  });
  test('the whole sentence is as good a proof as its words', () => assert.equal(all(with_('paint', { quote: 'The paint is 200 riyals a year.' })).right, 7));
  test('a table counts by its cell: the old price beside the new one is a trap', () => {
    const [right] = [fact(paper, paper.facts[0])];
    const old = { ...right, value: { kind: 'amount', value: 1500 }, quote: '1500', line_ref: 'Prices!B2' };
    assert.deepEqual(compare(paper, [{ ...right, quote: 'السعر: 1,800' }, old]).came.map(({ is, why }) => [is, why]), [['right', ''], ['wrong', 'trap: past']]);
  });
});

describe('the same value', () => {
  const same = (a, b) => sameValue(a, b, 'SAR');
  const riyals = (value, more_ = {}) => ({ kind: 'amount', value, unit: 'riyal', ...more_ });

  for (const [what, a, b, is] of [
    ['riyal and SAR', riyals(5), { kind: 'amount', value: 5, unit: 'SAR' }, true],
    ['a bare number is the money of the call', riyals(5000), { kind: 'number', value: 5000 }, true],
    ['another money', riyals(5), { kind: 'amount', value: 5, unit: 'dollar' }, false],
    ['the money was not said, and another one came', { kind: 'amount', value: 5 }, { kind: 'amount', value: 5, unit: 'dollar' }, false],
    ['"a month" left out', riyals(350, { per: 'month' }), riyals(350), false],
    ['another "a month"', riyals(350, { per: 'month' }), riyals(350, { per: 'year' }), false],
    ['with tax against plus tax', riyals(5, { tax: 'plus' }), riyals(5, { tax: 'included' }), false],
    ['the tax was not seen', riyals(5, { tax: 'plus' }), riyals(5), true],
    ['12 months and a year', { kind: 'duration', value: 12, unit: 'month' }, { kind: 'duration', value: 1, unit: 'year' }, true],
    ['30 days and a month', { kind: 'duration', value: 30, unit: 'day' }, { kind: 'duration', value: 1, unit: 'month' }, false],
    ['a half and 50 percent', { kind: 'percent', value: 50 }, { kind: 'number', value: 0.5 }, true],
    ['half past nine, morning or evening not said', { kind: 'time', value: 570 }, { kind: 'time', value: 1290 }, true],
    ['included and not included', { kind: 'scope', value: 'included' }, { kind: 'scope', value: 'not_included' }, false],
  ]) test(`${what}: ${is ? 'the same' : 'not the same'}`, () => assert.equal(same(a, b), is));
});

describe('what is printed', () => {
  test('300 facts with 95% right say 92 to 97', () => assert.deepEqual(range(285, 300).map((p) => Math.round(p * 100)), [92, 97]));
  test('of the locked part only numbers', () => {
    const results = { ...perfect(), 'ex-locked': [{ kind: 'price', value: { kind: 'amount', value: 70000 }, status: 'offered', quote: 'ستر ہزار تھی', segment_index: 1 }] };
    const done = count(sources, results);
    const text = [print(done), ...done.list].join('\n');
    assert.match(text, /locked half: 0 of 1 right, 1 missed, 1 wrong of 1/);
    for (const word of [locked.id, locked.title, '70000', 'ستر', 'trap: past']) assert.ok(!text.includes(word), word);
  });
});

describe('the table of the gates', () => {
  const outcome = (source) => {
    const alone = (answer) => ({ facts: [fact(source, answer)], dropped: {} });

    return { together: { facts: source.facts.map((answer) => fact(source, answer)), dropped: {} }, facts: Object.fromEntries(source.facts.map((answer) => [answer.id, alone(answer)])),
      traps: Object.fromEntries(source.traps.map((trap) => [trap.id, { facts: [], dropped: { use: 1 } }])) };
  };
  const gates = () => Object.fromEntries(sources.map((source) => [source.id, outcome(source)]));

  test('everything kept and every trap held', () => {
    const { groups, list } = table(sources, gates());
    assert.deepEqual([groups.get('open'), list], [{ facts: 7, kept: 7, other: 0, dropped: 0, yes: 1, yesKept: 1, traps: 3, held: 3 }, []]);
  });
  test('dropped, a yes gone, another value and a trap let through each have their row; the locked part has none', () => {
    const made = gates();
    made['ex-call'].facts.mother = { facts: [], dropped: { value: 1 } };
    made['ex-call'].facts.price = { facts: [{ ...fact(call, call.facts[0]), status: 'offered', answer: null }], dropped: { yes: 1 } };
    made['ex-call'].facts.paint = { facts: [{ ...fact(call, call.facts[1]), value: { kind: 'amount', value: 200, unit: 'riyal' } }], dropped: {} };
    made['ex-call'].traps.t1 = { facts: [fact(call, call.facts[0])], dropped: {} };
    made['ex-locked'].facts.gate = { facts: [], dropped: { bare: 1 } };
    made['ex-locked'].traps.t1 = { facts: [fact(locked, locked.facts[0])], dropped: {} };
    const done = table(sources, made);
    assert.deepEqual(done.list, ['ex-call price line 1 price: yes: yes', 'ex-call paint line 4 price: "per" left out', 'ex-call mother line 7 person: value', 'ex-call t1 line 3 price: TRAP let through (past)']);
    assert.match(printTable(done), /\| locked \| 0 of 1 .*\| 0 \| 1 \|/);
  });
  test('of a false yes only the yes has to stay out', () => {
    const made = gates();
    made['ex-call'].traps.t2 = { facts: [fact(call, call.facts[1])], dropped: { yes: 1 } };
    assert.equal(table(sources, made).groups.get('open').held, 3);
  });
});
