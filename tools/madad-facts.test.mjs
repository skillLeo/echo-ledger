// Facts from old calls and papers beside the answers written by hand: what counts as right, wrong and missed.
//   node --test tools/madad-facts.test.mjs

import assert from 'node:assert/strict';
import { describe, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { compare, count, print, range, readAnswers, sameValue } from './madad-facts/count.mjs';
import { end, endOf, print as printEnd } from './madad-facts/end.mjs';
import { printTable, table } from './madad-facts/gates.mjs';
import { causes, print as printWhy } from './madad-facts/why.mjs';

const sources = readAnswers(fileURLToPath(new URL('./madad-facts/example', import.meta.url)));
const [call, paper, locked] = ['ex-call', 'ex-paper', 'ex-locked'].map((id) => sources.find((source) => source.id === id));

/** What a perfect reader gives for one answer, in the columns of a fact. */
const fact = (source, answer) => ({
  topic: source.topics[answer.topic].names[0], kind: answer.kind, value: answer.value, status: answer.status, quote: answer.quote, segment_index: source.source === 'document' ? null : answer.n - 1,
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
    const done = count(sources, more({ topic: 'gate', kind: 'price', value: { kind: 'amount', value: 77 }, status: 'offered', quote: 'see you', segment_index: 9 }));
    assert.deepEqual(short(done.groups.get('all')), [7, 7, 1, 0, 8, 1, 0]);
    assert.equal(done.reasons.get('no answer knows it'), 1);
  });
  test('facts of a call that has no answers stop the count, with their names', () => assert.throws(() => count(sources, { ...perfect(), 'ex-cal': [], other: [] }), /no answers for: ex-cal, other/));
  test('the same fact twice counts once', () => assert.deepEqual(short(all(more(fact(call, call.facts[0])))), [7, 7, 0, 0, 7, 1, 0]));
  test('a quote that does not stand in its line proves nothing', () => {
    const { answers } = compare(call, [{ ...fact(call, call.facts[3]), quote: 'My father decides' }]);
    assert.equal(answers.find(({ answer }) => answer.id === 'mother').is, 'missed');
  });
});

/** The one fact that came beside the call: what it is called, and what became of the answer it belongs to. */
const alone = (source, id, change) => {
  const { answers, came: [row] } = compare(source, [{ ...fact(source, source.facts.find((answer) => answer.id === id)), ...change }]);

  return [row.is, row.why, answers.find(({ answer }) => answer.id === id)?.is];
};
const looks = (results, from = sources) => Object.fromEntries([...count(from, results).looks].map(([what, n]) => [what, n.open]));

describe('mistakes that a customer would see', () => {
  test('"a month" that nobody said is another price', () => {
    assert.deepEqual(alone(call, 'price', { value: { kind: 'amount', value: 1800, unit: 'riyal', per: 'month' } }), ['wrong', 'a "per" nobody said', 'wrong']);
    assert.deepEqual(short(all(with_('price', { value: { kind: 'amount', value: 1800, unit: 'riyal', per: 'month' } }))), [7, 6, 1, 0, 7, 0, 0]);
  });
  test('"with tax" that nobody said is another price', () =>
    assert.deepEqual(alone(call, 'price', { value: { kind: 'amount', value: 1800, unit: 'riyal', tax: 'included' } }), ['wrong', 'a tax nobody said', 'wrong']));
  test('an hour that nobody said is another day', () =>
    assert.deepEqual(alone(call, 'monday', { value: { kind: 'weekday', value: 'monday', time: 540 } }), ['wrong', 'an hour nobody said', 'wrong']));
  test('in a table an invented "a month" is wrong too', () =>
    assert.deepEqual(alone(paper, 'gate', { value: { kind: 'amount', value: 1800, per: 'month' } }), ['wrong', 'a "per" nobody said', 'wrong']));
  test('the right number at the topic of another fact is another thing', () => {
    for (const topic of ['paint', 'colour', 'Colour ', 'the paint']) assert.deepEqual(alone(call, 'price', { topic }), ['wrong', 'another thing', 'wrong'], topic);
    assert.deepEqual(alone(paper, 'gate', { topic: 'القفل' }), ['wrong', 'another thing', 'wrong']);
    assert.deepEqual(short(all(with_('price', { topic: 'paint' }))), [7, 6, 1, 0, 7, 0, 0]);
  });
  test('another thing stays wrong when the right fact came as well, and at a line where the value is only repeated', () => {
    assert.deepEqual(short(all(more({ ...fact(call, call.facts[0]), topic: 'paint' }))), [7, 7, 1, 0, 8, 1, 0]);
    assert.deepEqual(alone(call, 'price', { topic: 'paint', segment_index: 9, quote: '1,800' }), ['wrong', 'another thing', 'missed']);
  });
  test('two prices in one line: the lock with the price of the gate is a wrong lock, not a missed one', () => {
    const line = { ...call, topics: { ...call.topics, lock: { names: ['lock'] } }, lines: [{ ...call.lines[0], text: 'The gate is 900 riyals, the lock 70 riyals.' }], traps: [],
      facts: [{ ...call.facts[0], again: [], value: { kind: 'amount', value: 900 }, quote: '900 riyals', status: 'offered', yes: undefined }, { id: 'lock', topic: 'lock', kind: 'price', value: { kind: 'amount', value: 70 }, status: 'offered', n: 1, quote: '70 riyals' }] };
    const came = [fact(line, line.facts[0]), { ...fact(line, line.facts[1]), value: { kind: 'amount', value: 900 }, quote: line.lines[0].text }];
    assert.deepEqual(compare(line, came).answers.map(({ is }) => is), ['right', 'wrong']);
  });
  test('each name of its own topic is right; a name nobody knows, or none, is right but has to be looked at', () => {
    assert.deepEqual(['gate', 'Garden gate', 'the gate'].map((topic) => looks(with_('price', { topic }))['topic to look at']), [0, 0, 0]);
    for (const topic of ['fence', '', undefined]) {
      const results = with_('price', { topic });
      assert.deepEqual([all(results).right, looks(results)['topic to look at']], [7, 1]);
      assert.match(print(count(sources, results)), /^topic to look at: 1, locked half 0$/m);
    }
  });
  test('`topic_ok`: another topic of the call that is right for this answer too, and only that one', () => {
    const wide = { ...call, facts: call.facts.map((answer) => (answer.id === 'price' ? { ...answer, topic_ok: ['paint'] } : answer)) };
    assert.deepEqual(['paint', 'colour', 'gate', 'day'].map((topic) => alone(wide, 'price', { topic })[0]), ['right', 'right', 'right', 'wrong']);
  });
  test('a person or a promise with one word of its quote proves nothing; half of the words do', () => {
    assert.deepEqual(alone(call, 'mother', { quote: 'My' }), ['wrong', 'too few of its words', 'wrong']);
    assert.deepEqual(alone(call, 'mother', { quote: 'My mother' }), ['right', '', 'right']);
    assert.deepEqual(alone(call, 'guard', { quote: 'a', value: null }), ['wrong', 'too few of its words', 'wrong']);
  });
  test('the value is as good as the words', () => assert.deepEqual(alone(call, 'guard', { quote: '12 months' }), ['right', '', 'right']));
  test('said once more: the words of that place count', () => {
    const twice = { ...call, facts: [{ ...call.facts[3], again: [{ n: 5, quote: 'only in green' }] }] };
    assert.deepEqual([alone(twice, 'mother', { segment_index: 4, quote: 'only in green' })[0], alone(twice, 'mother', { segment_index: 4, quote: 'only' })[0]], ['right', 'wrong']);
  });
  test('a trap stays that trap when something was invented on top', () => {
    const [row] = compare(call, [{ topic: 'gate', kind: 'price', value: { kind: 'amount', value: 1500, unit: 'riyal', per: 'month' }, status: 'offered', quote: '1,500 riyals', segment_index: 2 }]).came;
    assert.deepEqual([row.is, row.why], ['wrong', 'trap: past']);
  });
});

describe('what the call says in another line', () => {
  const known = { ...call, facts: call.facts.map((answer) => (answer.id === 'price' ? { ...answer, value_ok: { per: 'month', tax: 'plus' } } : answer)) };
  const came = (more_) => alone(known, 'price', { value: { kind: 'amount', value: 1800, unit: 'riyal', ...more_ } })[0];

  test('right when it comes, right when it does not', () => assert.deepEqual([came({}), came({ per: 'month' }), came({ tax: 'plus' }), came({ per: 'month', tax: 'plus' })], ['right', 'right', 'right', 'right']));
  test('another part is still wrong', () => assert.deepEqual([came({ per: 'year' }), came({ tax: 'included' }), came({ per: 'month', time: 540 })], ['wrong', 'wrong', 'wrong']));
});

describe('right, but with something left out: a line of its own', () => {
  test('the day, the coin, the tax, and a value the answer does not have', () => {
    const taxed = [{ ...call, facts: [{ ...call.facts[0], value: { ...call.facts[0].value, tax: 'plus' } }] }];
    assert.deepEqual(looks(perfect()), { 'topic to look at': 0, 'the day left out': 0, 'the coin left out': 0, 'the tax left out': 0, 'a value the answer does not have': 0 });
    assert.equal(looks(with_('guard', { value: null }))['the day left out'], 1);
    assert.equal(looks(with_('price', { value: { kind: 'number', value: 1800 } }))['the coin left out'], 1);
    assert.equal(looks({ 'ex-call': [fact(call, call.facts[0])] }, taxed)['the tax left out'], 1);
    assert.equal(looks(with_('mother', { value: { kind: 'number', value: 3 } }))['a value the answer does not have'], 1);
  });
  test('the locked part has its number beside it, and no line in the list', () => {
    const done = count(sources, { ...perfect(), 'ex-locked': [{ ...fact(locked, locked.facts[0]), topic: 'دروازہ' }] });
    assert.match(print(done), /^topic to look at: 0, locked half 1$/m);
    assert.deepEqual(done.list, []);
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
    ['"a month" that only one side says', riyals(350), riyals(350, { per: 'month' }), false],
    ['a tax that nobody said', riyals(5), riyals(5, { tax: 'included' }), false],
    ['an hour that nobody said', { kind: 'date', value: '5-2' }, { kind: 'date', value: '5-2', time: 720 }, false],
    ['the hour was not seen', { kind: 'date', value: '5-2', time: 1080 }, { kind: 'date', value: '5-2' }, true],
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

describe('the 40 short calls', () => {
  const calls = readAnswers(fileURLToPath(new URL('./madad-facts/short', import.meta.url)));

  test('20 English, 7 Arabic, 7 Urdu, 6 Urdu in our letters, of 4 to 12 lines, and each has its place in the row', () => {
    const of = (language) => calls.filter((one) => one.language === language);
    assert.deepEqual(['en', 'ar', 'ur', 'ur-Latn'].map((language) => of(language).length), [20, 7, 7, 6]);
    for (const one of calls) assert.ok(one.lines.length >= 4 && one.lines.length <= 12 && one.order > 0, one.id);
  });
  test('every quote stands in its line, every fact and trap has its thing, and only an accepted one has a yes of the other side', () => {
    for (const one of calls) {
      const says = (at) => one.lines[at.n - 1].text.includes(at.quote);
      for (const at of [...one.facts, ...one.traps]) assert.ok(says(at) && one.topics[at.topic], `${one.id} ${at.id}`);
      for (const answer of one.facts) {
        assert.equal(answer.status === 'accepted', Boolean(answer.yes), `${one.id} ${answer.id}`);
        if (answer.yes) assert.ok(says(answer.yes) && one.lines[answer.yes.n - 1].who !== one.lines[answer.n - 1].who && answer.yes.n > answer.n, `${one.id} ${answer.id}`);
        if (answer.yes_gone) assert.equal(answer.status, 'offered', `${one.id} ${answer.id}`);
      }
    }
  });
});

describe('what stands in the file at the end', () => {
  const riyals = (value) => ({ kind: 'amount', value, unit: 'riyal' });
  const talk = {
    id: 'talk', part: 'open', source: 'call', recording: 'two_channels', language: 'en', about: 'made up', currency: 'SAR', topics: { printer: { names: ['printer'] }, ink: { names: ['ink'] } },
    lines: ['The printer is 1,200 riyals.', 'Okay, agreed.', 'Sorry, the ink is 340 riyals.', 'Now the printer is 1,000 riyals.', 'No, I do not agree.'].map((text, at) => ({ n: at + 1, who: at % 2 ? 'them' : 'me', text })),
    facts: [{ id: 'printer', topic: 'printer', kind: 'price', value: riyals(1200), status: 'offered', n: 1, quote: '1,200 riyals' }, { id: 'ink', topic: 'ink', kind: 'price', value: riyals(340), status: 'offered', n: 3, quote: '340 riyals' }],
    traps: [],
  };
  const row = (value, line, more = {}) => ({ kind: 'price', topic: 'printer', topics: ['printer'], thing: 'printer-price', value: riyals(value), status: 'offered', state: 'sure', segment_index: line - 1, quote: talk.lines[line - 1].text, answer: null, ...more });
  const ink = (more = {}) => row(340, 3, { topic: 'ink', topics: ['ink'], thing: 'ink-price', ...more });
  /** The numbers that are not nothing. */
  const sum = (rows, source = talk) => Object.fromEntries(Object.entries(endOf(source, rows, []).sum).filter(([name, n]) => n > 0 && name !== 'facts'));
  const changed = { ...talk, facts: [{ ...talk.facts[0], replaced_by: 'new' }, { id: 'new', topic: 'printer', kind: 'price', value: riyals(1000), status: 'offered', n: 4, quote: '1,000 riyals' }] };

  test('both prices at their things: right', () => assert.deepEqual(sum([row(1200, 1), ink()]), { right: 2 }));
  test('the price of the ink at the printer is wrong: asked while it waits, sure when it took the place', () => {
    assert.deepEqual(sum([row(1200, 1), row(340, 3, { state: 'asked' })]), { right: 1, wrongAsked: 1 });
    assert.deepEqual(sum([row(1200, 1, { state: 'behind' }), row(340, 3)]), { right: 1, wrongSure: 1, pushed: 1 });
  });
  test('without a thing it is in no sentence: loose', () => assert.deepEqual(sum([row(1200, 1), row(99, 5, { thing: null, topic: null, topics: [] })]), { right: 1, missing: 1, wrongLoose: 1 }));
  const half = { ...talk, facts: [...talk.facts, { id: 'half', topic: 'ink', kind: 'payment', value: { kind: 'percent', value: 50 }, status: 'offered', n: 4, quote: 'Now the printer', kind_ok: ['condition'] }] };
  const paid = (more = {}) => row(0, 4, { kind: 'payment', value: { kind: 'percent', value: 50 }, topic: 'ink', topics: ['ink'], ...more });
  test('the right line, kind and value under another name: a column of its own, no right fact and no wrong one', () => {
    assert.deepEqual(sum([row(1200, 1), ink(), paid()], half), { right: 3 });
    assert.deepEqual(sum([row(1200, 1), ink(), paid({ topic: 'printer', topics: ['printer'] })], half), { right: 2, otherName: 1 });
    // Another line, or another value, is no matter of the name.
    assert.deepEqual(sum([row(1200, 1), ink(), paid({ topic: 'printer', topics: ['printer'], segment_index: 4, quote: 'No, I do not agree.' })], half), { right: 2, missing: 1, wrongOther: 1 });
    assert.deepEqual(sum([row(1200, 1), ink(), paid({ topic: 'printer', topics: ['printer'], value: { kind: 'percent', value: 40 } })], half).otherName, undefined);
  });
  test('one fact of the sheet counts one time under another name, and not at all when it is in the file already', () => {
    const other = () => paid({ topic: 'printer', topics: ['printer'] });
    assert.deepEqual(sum([row(1200, 1), ink(), other(), other()], half), { right: 2, otherName: 1 });
    assert.deepEqual(sum([row(1200, 1), ink(), paid(), other()], half), { right: 3 });
  });
  test('a price under another name is always wrong', () => assert.equal(sum([row(340, 3)]).otherName, undefined));
  test('a kind that the sheet allows too and that has no value is right by its words', () => {
    const words = (more = {}) => paid({ kind: 'condition', value: null, ...more });
    assert.deepEqual(sum([row(1200, 1), ink(), words()], half), { right: 3 });
    // A kind that the sheet does not allow, and the kind itself without its value, stay wrong.
    assert.deepEqual(sum([row(1200, 1), ink(), words({ kind: 'promise' })], half).right, 2);
    assert.deepEqual(sum([row(1200, 1), ink(), words({ kind: 'payment' })], half).right, 2);
  });
  test('the old price beside the new one that waits is no mistake; alone it is sure and wrong', () => {
    assert.deepEqual(sum([row(1200, 1), row(1000, 4, { state: 'asked' })], changed), { right: 2, asked: 1 });
    assert.deepEqual(sum([row(1200, 1, { state: 'behind' }), row(1000, 4)], changed), { right: 2 });
    assert.deepEqual(sum([row(1200, 1)], changed), { right: 1, missing: 1, wrongSure: 1 });
  });
  test('the old price at a thing of its own and the new one at another: two things, not a price that stands alone', () => {
    const two = { ...changed, topics: { ...talk.topics, printer: { names: ['printer', 'small printer', 'big printer'] } } };
    const small = (more = {}) => row(1200, 1, { topic: 'small printer', topics: ['small printer'], thing: 'small-printer-price', ...more });
    const big = (more = {}) => row(1000, 4, { topic: 'big printer', topics: ['big printer'], thing: 'big-printer-price', ...more });
    assert.deepEqual(sum([small(), big()], two), { right: 2, twoThings: 1 });
    // Missing, without a thing, behind another price: then nobody hears of the new one.
    assert.deepEqual(sum([small()], two), { right: 1, missing: 1, wrongSure: 1 });
    assert.equal(sum([small(), big({ thing: null })], two).wrongSure, 1);
    assert.equal(sum([small(), big({ state: 'behind' })], two).wrongSure, 1);
    assert.equal(sum([small(), big({ value: riyals(900) })], two).twoThings, undefined);
  });
  test('a yes that was taken back, and a yes nobody gave: the price stays right', () => {
    const yes = { status: 'accepted', answer: { segment_index: 1, quote: 'Okay, agreed.' } };
    const gone = { ...talk, facts: [{ ...talk.facts[0], yes_gone: true }, talk.facts[1]] };
    assert.deepEqual(sum([row(1200, 1, yes), ink()], gone), { right: 2, yesGone: 1 });
    assert.deepEqual(sum([row(1200, 1, yes), ink()]), { right: 2, yesWrong: 1 });
    // The sheet keeps the yes and has a line of its own that takes it back: both must be in the file.
    const off = { id: 'off', topic: talk.facts[0].topic, kind: 'scope', value: { kind: 'scope', value: 'cancelled' }, status: 'said', n: 3, quote: talk.lines[2].text };
    const back = { ...talk, facts: [{ ...talk.facts[0], status: 'accepted', yes: { n: 2, quote: talk.lines[1].text }, replaced_by: 'off' }, talk.facts[1], off] };
    assert.deepEqual(sum([row(1200, 1, yes), ink()], back), { right: 2, missing: 1, wrongSure: 1, yes: 1, yesGone: 1 });
    assert.deepEqual(sum([row(1200, 1, yes), ink(), { ...row(1200, 1), kind: 'scope', value: off.value, status: 'said', segment_index: 2, quote: off.quote }], back), { right: 3, yes: 1 });
    assert.deepEqual(sum([row(1200, 1), ink()], { ...talk, facts: [{ ...talk.facts[0], status: 'accepted', yes: { n: 2, quote: 'Okay, agreed.' } }, talk.facts[1]] }), { right: 2, yes: 1, yesMissing: 1 });
  });
  test('who lost a missing fact: the model, or a rule by its name', () => {
    const why = (said) => endOf(talk, [row(1200, 1)], said).list.map((one) => one.why);
    assert.deepEqual(why([]), ['the model did not point at it']);
    assert.deepEqual(why([{ ref: 'L3', quote: '340 riyals', kind: 'price', why: 'use' }]), ['rule: use']);
  });
  test('the table: a row for each language and all of them, and nothing of the locked part', () => {
    const read = { rules: 'abc', version: 'facts-2', reader: 'nobody', facts: { talk: [row(1200, 1), ink()], shut: [] }, said: {}, notRead: { other: 'not asked yet' } };
    const text = printEnd(end([talk, { ...talk, id: 'shut', part: 'locked' }], read), read);
    assert.match(text, /1 calls/);
    assert.match(text, /\nen +2 +2 \(100\)/);
    assert.match(text, /\nall +2 +2 \(100\)/);
    assert.match(text, /Not read: 1 not asked yet/);
  });
  describe('why a fact is not right: one cause for each', () => {
    const claim = (more = {}) => ({ ref: 'L3', quote: '340 riyals', kind: 'price', use: 'now', topics: ['ink'], topic_kept: true, why: null, ...more });
    const why = (rows, said = [], source = talk) => causes(source, rows, said).map((one) => `${one.answer.id} ${one.cause} ${one.by}`);
    test('nobody pointed at it, or a rule held it back', () => {
      assert.deepEqual(why([row(1200, 1)]), ['ink a nothing at its line']);
      assert.deepEqual(why([row(1200, 1)], [claim({ why: 'if' })]), ['ink b if']);
      // Another line is no claim of it.
      assert.deepEqual(why([row(1200, 1)], [claim({ ref: 'L4', quote: '1,000 riyals' })]), ['ink a nothing at its line']);
    });
    test('the right fact at another thing, and another value', () => {
      assert.deepEqual(why([row(1200, 1), ink(), paid({ topic: 'printer', topics: ['printer'] })], [], half), ['half c another thing']);
      assert.deepEqual(why([row(1200, 1), ink(), paid({ value: { kind: 'percent', value: 40 } })], [], half), ['half d another value']);
    });
    test('a yes nobody gave takes a fact away only when its value is missing too, so there are as many causes as facts that are not right', () => {
      const yes = { status: 'accepted', answer: { segment_index: 4, quote: 'No, I do not agree.' } };
      const rows = [[row(1200, 1), ink()], [row(1200, 1), ink(yes)], [row(1200, 1), ink(), paid({ value: null, kind: 'condition', ...yes })], [row(1200, 1)], []];
      assert.deepEqual(why(rows[1], [], half), ['half a nothing at its line']);
      assert.deepEqual(why(rows[2], [], half), ['half d a yes nobody gave']);
      for (const some of rows) {
        const { sum: { facts, right } } = endOf(half, some, []);
        assert.equal(causes(half, some).length, facts - right);
      }
    });
    test('the table has a row for each cause and no sentence of a call', () => {
      const text = printWhy(causes(talk, [row(1200, 1)], [claim({ why: 'if' })]));
      assert.match(text, /\| b: if \| 1 \| 1 \|/);
      assert.match(text, /\| all \| 1 \| 1 \|$/);
      assert.doesNotMatch(text, /riyals|ink/);
    });
  });
});
