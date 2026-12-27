// Every fault that the checks of an agreement must find, each played once with the messages of a call in short.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { keptOf, noYesOf, numbersIn } from './agreed.mjs';
import { CALLS, looksOf, readCall, TEST_CALL } from './call.mjs';

const TOPIC = { id: 'c-1', names: { en: 'mobile app', ar: 'mobile app', ur: 'mobile app' } };
const price = (value) => ({ kind: 'amount', value, unit: 'SAR' });
const deal = (value) => ({ state: 'agreed', agreed_at: '2026-12-25T18:33:29.049+00:00', items: [{ id: 'ag-1', version: 1, topic: TOPIC, deal: { value: price(value), proof: [] } }] });
const offer = (state) => ({ state, items: [{ id: 'ag-1', version: 0, topic: TOPIC, offer: { value: price(2_000), by: 'them', state: 'open', proof: [] } }] });
const says = (data) => ({ type: 'agreed.changed', data });
const late = (agreed) => `${JSON.stringify({ type: 'call.snapshot', data: { part: 1, last: true, agreed, lines: [] } })}\n`;
const point = (value) => `<div class="row"><span class="in"><span class="k">mobile app</span><span class="v">${value}</span></span></div>`;
const copy = (...values) => values.map((value) => `<dt>mobile app</dt><dd>${value}</dd>`).join('');
const shown = (en, ar) => ({ en: { points: [['mobile app', en]] }, ar: { points: [['mobile app', ar]] } });

const agreed = {
  call: { deal: { topic: 'mobile app', value: 2_000, unit: 'SAR', yes: 5 } },
  times: { messages: [says(offer('draft')), says(deal(2_000))] },
  late: late(deal(2_000)),
  kept: { status: 200, agreement: 'a1', version: 1, taken_back: false },
  server: { agreements_shown: [{ id: 'a1', version: 1, shown: shown('2,000 SAR', '2,000 ريال') }] },
  page: { shown: point('2,000 SAR'), copy: copy('2,000 SAR', '2,000 ريال') },
};

test('one price in every place is good', () => assert.deepEqual(keptOf(agreed), []));

for (const [name, wrong, says_it] of [
  ['the page shows another price', { page: { ...agreed.page, shown: point('2,500 SAR') } }, /client's page says 2500/],
  ['the page shows no price', { page: { ...agreed.page, shown: '' } }, /client's page says no price/],
  ['the copy has another price in one language', { page: { ...agreed.page, copy: copy('2,000 SAR', '٢٬٥٠٠ ريال') } }, /client's copy says 2000 and 2500/],
  ['the saved text has another price in one language', { server: { agreements_shown: [{ id: 'a1', version: 1, shown: shown('2,000 SAR', '20,000 ريال') }] } }, /saved agreement says 2000 and 20000/],
  ['the record after the call has another price', { late: late(deal(2_500)) }, /record after the call says 2500/],
  ['the record after the call has no agreement', { late: late(offer('draft')) }, /window that opens after the call/],
  ['a window after the call gets nothing', { late: '' }, /window that opens after the call has null/],
  ['the server does not know the agreement of the call', { kept: { status: 404 } }, /the server said 404/],
  ['the server names another agreement', { kept: { ...agreed.kept, agreement: 'a2' } }, /the agreement of the call is/],
]) test(`found: ${name}`, () => assert.match(keptOf({ ...agreed, ...wrong }).join('; '), says_it));

const waits = [says(offer('draft')), says(offer('reading_back')), says(offer('waiting_them')), says(offer('draft'))];
const will_see = {
  call: { deal: { topic: 'mobile app', value: 2_000, unit: 'SAR', no_yes: 5 } },
  times: { messages: waits, said: [{ line: { n: 5 }, row: { settled_at: 24_160 } }] },
  late: late(offer('draft')),
  kept: { status: 404 },
  server: { client_agreements: [] },
};

test('"I will see" leaves an offer and nothing else', () => assert.deepEqual(noYesOf(will_see), []));

const took_it = [...waits.slice(0, 3), says(deal(2_000))];
for (const [name, wrong, says_it] of [
  ['it was taken as a yes', { times: { ...will_see.times, messages: took_it }, late: late(deal(2_000)) }, /went draft,reading_back,waiting_them,agreed; it ends with/],
  ['a green card came', { times: { ...will_see.times, messages: [...waits, { type: 'check.card', data: { card: { check: 9 } } }] } }, /green card/],
  ['it was saved', { server: { client_agreements: [{}] } }, /the server has 1 versions/],
  ['the server knows an agreement of the call', { kept: { status: 200, agreement: 'a1' } }, /the server said 200/],
  ['the record after the call says it is agreed', { late: late(deal(2_000)) }, /window that opens after the call/],
  ['the line was never heard', { times: { ...will_see.times, said: [] } }, /line 5 was never settled/],
]) test(`found: ${name}`, () => assert.match(noYesOf({ ...will_see, ...wrong }).join('; '), says_it));

test('numbers are read in every writing', () => assert.deepEqual(['2,000 SAR', '٢٬٠٠٠ ريال', '۲۰۰۰', '1,250.50', 'none'].map(numbersIn), [[2_000], [2_000], [2_000], [1_250.5], []]));

/**
 * What the pretend checking model says about a topic that it cannot know. The relay gives it the topics of the file that have a
 * fact, and those that came up in the call (c-1, …), and throws the whole answer away when it names another one. A new topic has
 * the name that was spoken, in the language of the line.
 */
function unknownTopicsOf(call) {
  const known = new Set([call.file.agreed, ...(call.file.also ?? [])].map(({ topic }) => topic));
  const came_up = [];
  return call.lines.filter(({ look }) => look).flatMap(({ n, side, text, look }) => {
    const { facts, new_topics } = JSON.parse(looksOf({ ...call, lines: [{ side, text, look }] })[0].writes);
    const faults = new_topics.flatMap(({ names }) => {
      const [[language, name], ...more] = Object.entries(names);
      if (!came_up.includes(name)) known.add(`c-${came_up.push(name)}`);
      return more.length || language !== call.sides[side].speaks || !text.toLowerCase().includes(name.toLowerCase()) ? [`line ${n} calls a new topic ${JSON.stringify(names)}`] : [];
    });
    const keys = new_topics.map(({ key }) => key);
    return [...faults, ...facts.filter(({ topic }) => !known.has(topic) && !keys.includes(topic)).map(({ topic }) => `line ${n} names ${topic}`)];
  });
}

for (const name of [...CALLS, TEST_CALL].filter((one) => readCall(one).file)) {
  test(`the pretend model names only topics that it was given: ${name}`, () => assert.deepEqual(unknownTopicsOf(readCall(name)), []));
}
