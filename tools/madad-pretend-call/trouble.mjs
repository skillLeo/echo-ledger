// The call in which everything goes wrong that can go wrong, one thing after the other: a buyer who speaks Arabic and an
// invented supplier who speaks English. Each part says what happens and what a reader has to do with it.

import { AGAIN, BROKEN_OFF, FACTS, keysOf, NOISE, READ_BACK, SENTENCES, the, YES, YES_BUT } from './sentences.mjs';

const SHELVES = { id: 't-shelves', names: { en: 'Shelves', ar: 'الرفوف', ur: 'شیلفیں' } };
const riyals = (value) => ({ kind: 'amount', value, unit: 'SAR' });
/** What both sides said a week before this call. */
const EARLIER = { kind: 'call', recording_id: 'r_4jan', quote_lang: 'en', at: '2027-01-04T10:20:00+03:00', playable: true };
const AGREED = { ...EARLIER, start_ms: 412_000, end_ms: 415_300, said_by: 'them', quote: 'Fifteen thousand riyals for the shelves is fine.' };
const PROMISED = { ...EARLIER, start_ms: 518_000, end_ms: 521_200, said_by: 'me', quote: 'سأرسل الرسومات قبل الجمعة.', quote_lang: 'ar' };

const REPLY = {
  en: 'We agreed 15,000 riyals for the shelves. What has changed?',
  ar: 'اتفقنا على 15,000 ريال للرفوف. ما الذي تغيّر؟',
  ur: 'شیلفوں کے لیے 15,000 ریال طے ہوئے تھے۔ کیا بدلا ہے؟',
};

/** A sentence for our user to say, in the language of the other side, with its meaning. */
const toSay = ({ state: { sides: { me, them } } }, words) => ({ lang: them.lang, text: words[them.lang], meaning: { lang: me.lang, text: words[me.lang] } });

/** The deal as the person's file has it: 15,000 riyals for the shelves. */
export function knowsTheDeal(app) {
  app.agree('draft', [{ id: 'ag-1', version: 1, topic: SHELVES, deal: { value: riyals(15_000), proof: [AGREED] } }]);
}

/** The line says another price than the deal: a card, and soon after it a sentence to say. Gives the id of the card. */
export function priceChanged(app, line, fact = line.facts[0]) {
  const { value } = fact.readings[fact.best].of;
  const why = line.why(fact);
  const vars = { agreed: riyals(15_000), now: riyals(value), difference: riyals(Math.abs(value - 15_000)) };
  const card_id = app.show({ check: 1, level: 'amber', title_key: 'check.price_changed', topic: SHELVES, vars, proof: [AGREED], ...app.file, why });
  app.in(app.random.whole(900, 2200), () => {
    if (app.card?.id === card_id) app.say({ purpose: 'reply', ...toSay(app, REPLY), card_id, ...app.file, why });
  });
  return card_id;
}

export function* everythingGoesWrong(app) {
  const pair = (key, row = 0) => FACTS[key].pairs[row];
  const turned = (key, row) => pair(key, row).toReversed();
  /** A line from now on. `heard`: the readings of a fact, the one of ear 1 first. Without it the first pair of FACTS. */
  const says = (side, sentence, { heard = {}, speak, settle, ...more } = {}) => {
    const known = keysOf(sentence.en).filter((key) => FACTS[key]).map((key) => [key, pair(key)]);
    const line = app.line({ side, sentence, heard: { ...Object.fromEntries(known), ...heard }, ...more }).speak(speak);
    return speak?.gone ? line : line.settle(settle);
  };
  /** What they offer now, beside the deal. */
  const offers = (line, fact = line.facts[0]) => {
    const value = riyals(fact.readings[fact.best].of.value);
    const offer = { value, by: line.side, state: 'proposed', proof: [line.proof(fact)] };
    app.agree('draft', app.deal.items.map((item) => ({ ...item, offer })));
  };

  app.change({ file_id: 'p_adam', pack: { state: 'reading', read: 2, of: 7 } });
  yield 900;
  app.change({ state: 'live', pack: { state: 'ready', read: 7, of: 7 } });
  knowsTheDeal(app);
  yield 2000;

  // Nothing is wrong yet.
  let line = says('me', SENTENCES[0]);
  yield line.finalAt + 400;
  line = says('them', SENTENCES[6]);
  yield line.finalAt + 900;

  // A noise looks like words, and is taken back.
  line = says('them', NOISE, { speak: { gone: 'empty' } });
  yield line.finalAt + 500;

  // The first price is the agreed one, and it was heard wrongly. Listening again finds the other one: a card, a sentence,
  // and then the card of a rule, which nobody may see on a shared screen.
  line = says('them', the('amount'), { settle: { ways: { amount: 'again' } }, on: { clear: (one, fact) => priceChanged(app, one, fact) } });
  yield line.settledAt + 9000;
  app.show({
    check: 6, level: 'amber', title_key: 'check.your_rule', vars: { op: 'at_most', limit: riyals(40_000), now: riyals(50_000) }, private: true,
    proof: [{ kind: 'rule', rule_id: 'rule-2', text: 'Never pay more than 40,000 riyals for shelves.' }], why: line.why(line.facts[0]),
  });
  yield app.time + 4000;
  app.close('closed');
  yield app.time + 600;

  // The microphone hears the loudspeaker. One word of it is only marked, and is no yes.
  line = says('them', SENTENCES[8]);
  yield app.time + 1300;
  let other = says('me', YES, { echo: true });
  yield Math.max(line.settledAt, other.settledAt) + 1200;

  // A whole line of it is taken back as soon as that is known, and first the card that was made from it. In the line of the
  // other side the name stands the way our user's own list writes it.
  line = says('them', the('name', 'day'), { listed: { name: { text: 'Hammad', ref: 'n-7' } } });
  yield app.time + 120;
  const promised = (one) => app.show({
    check: 5, level: 'amber', title_key: 'check.promise', proof: [PROMISED], ...app.file, why: one.why(one.facts[1]),
    vars: { by: 'me', what: { en: 'The drawings', ar: 'الرسومات', ur: 'ڈرائنگ' }, due: '2027-01-08', new_due: '2027-01-12', times: 2 },
  });
  other = says('me', the('name', 'day'), { lang: app.state.sides.them.lang, on: { settled: promised } });
  yield other.settledAt + 1800;
  other.takeBack('echo');
  yield app.time + 700;

  // A lost "not": ear 1 wrote "can". And one that nobody said: ear 1 wrote "can't".
  line = says('them', the('not'), { heard: { not: turned('not') }, settle: { ways: { not: 'again' } } });
  yield line.settledAt + 5000;
  line = says('me', the('not'), { settle: { ways: { not: 'again' } } });
  yield line.settledAt + 5000;

  // Ear 2 is late and heard the same: of a range both ends become clear in one message. Then it is late and heard another
  // number, and then it never comes.
  line = says('me', the('low', 'high'), { settle: { ear2: 'late' } });
  yield line.settledAt + 1500;
  const settledLate = says('them', the('percent'), { settle: { ear2: 'late' } });
  yield settledLate.settledAt + 3500;
  line = says('them', the('duration'), { settle: { ear2: 'late', ways: { duration: 'first' } } });
  yield line.settledAt + 7500;
  line = says('them', the('code'), { settle: { ear2: 'never' } });
  yield line.settledAt + 6000;
  // Our user taps Listen again on it, and nobody hears more than before.
  line.listenAgain(line.facts[0], 'nothing', { by: 'user' });
  yield app.time + 3500;

  // The translation still says another number after a second try, and then a "yes" that nobody said.
  line = says('them', the('count'), { wrong: { count: pair('count')[1] }, settle: { translated: 2600 } });
  yield line.end + 3300;
  line = says('them', { ...SENTENCES[1], ar: 'نعم، هذا يناسبنا.', ur: 'جی ہاں، یہ ہمارے لیے ٹھیک ہے۔' }, { invented: true, settle: { translated: 2600 } });
  yield line.end + 3300;

  // Nobody can tell which percent it was. Our user asks, and the side that said it says one of the two again.
  const asks = (one, fact) => {
    const why = one.why(fact);
    const card_id = app.show({ check: 7, level: 'red', title_key: 'check.not_sure', why });
    app.in(700, () => app.say({ purpose: 'reply', ...one.question(fact), card_id, why }));
  };
  line = says('them', the('percent'), { heard: { percent: pair('percent', 1) }, settle: { ways: { percent: 'open' } }, on: { ask: asks } });
  yield line.settledAt + 5500;
  other = says('them', AGAIN, { heard: { fact: [pair('percent', 1)[1]] }, kinds: { fact: 'percent' } });
  yield other.settledAt + 120;
  app.close('answered');
  app.unsay('answered');
  line.clear(line.facts[0], 1, 'answer');
  yield app.time + 3500;

  // One more question, which our user answers with a tap, and one that stays open to the end.
  line = says('them', the('name', 'prayer'), { settle: { ways: { prayer: 'open' } } });
  yield line.settledAt + 5000;
  line.clear(line.facts[1], 0, 'tap');
  yield app.time + 1000;
  line = says('them', the('count'), { heard: { count: pair('count', 1) }, settle: { ways: { count: 'open' } } });
  yield line.settledAt + 4000;

  // An ordinary word: the quiet check finds the right one, and the next time it cannot tell. Nobody is asked.
  line = says('them', the('word'), { settle: { ways: { word: 'again' } } });
  yield line.settledAt + 3500;
  line = says('me', the('word'), { settle: { ways: { word: 'open' } } });
  yield line.settledAt + 3500;

  // The connection is lost while they speak: the line ends where it was, one ear is all there is, and the translation waits.
  line = says('them', BROKEN_OFF, { settle: { ear2: 'never' } });
  yield line.end - 500;
  app.lose(8000);
  yield app.time + 10_500;

  // They name a price, and it stands beside the deal and on a card. Then a late ear hears another one: both go before the
  // doubt comes, and return with the right price.
  const newPrice = (one, fact) => {
    offers(one, fact);
    priceChanged(app, one, fact);
  };
  line = says('them', SENTENCES.at(-1), { heard: { amount: pair('amount', 1) }, on: { settled: newPrice, clear: newPrice } });
  yield line.end + 4600;
  line.doubt(line.facts[0], 'again');
  yield app.time + 7000;
  // This time our user knows better.
  app.close('wrong');

  // Our user wants something heard again that was said long ago.
  settledLate.listenAgain(settledLate.facts[0], 'first', { by: 'user', tries: 2 });
  yield app.time + 3000;

  // The other office is closed on that day. Our user does not mind.
  const dayOff = (one) => app.show({
    check: 4, level: 'amber', title_key: 'check.day_off', vars: { date: '2027-01-17', country: 'GB', reason: 'weekend', better: '2027-01-18' },
    proof: [{ kind: 'calendar', country: 'GB', date: '2027-01-17', source: 'weekend' }], why: one.why(one.facts[0]),
  });
  line = says('them', the('weekday', 'time'), { heard: { weekday: pair('weekday', 1) }, on: { settled: dayOff } });
  yield line.settledAt + 4000;
  app.close('not_important');
  yield app.time + 500;

  // It was the file of the wrong person: the card, the sentence and the deal go, and another file is read.
  line = says('them', the('amount'), { heard: { amount: turned('amount', 2) }, on: { settled: (one) => priceChanged(app, one) } });
  yield line.settledAt + 3500;
  app.pick('p_olivia', { state: 'reading', read: 0, of: 4 });
  yield app.time + 1800;
  app.change({ pack: { state: 'ready', read: 4, of: 4 } });
  knowsTheDeal(app);
  yield app.time + 800;

  // The call is paused when a line has just ended: what is still missing comes while the recording stands still.
  line = says('me', SENTENCES[3], { plain: true });
  yield line.end + 60;
  app.pause(45_000);
  yield app.time + 46_500;

  // One microphone hears everybody. These lines are captions only: no card from the price, and the yes is no yes.
  line = says('both', the('amount'), { heard: { amount: turned('amount') } });
  yield line.finalAt + 300;
  line = says('both', the('yes'));
  yield line.settledAt + 1800;

  // The deal is read back. "Yes, but" is no yes, and the echo of one is none either.
  const price = pair('amount', 2).slice(0, 1);
  line = says('them', the('amount'), { heard: { amount: price }, on: { settled: offers } });
  yield line.settledAt + 2500;
  const [{ offer, ...item }] = app.deal.items;
  const goesTo = (state, offered) => app.agree(state, [{ ...item, offer: { ...offer, state: offered } }]);
  goesTo('reading_back', 'read_back');
  const readBack = Object.fromEntries(Object.entries(READ_BACK).map(([lang, words]) => [lang, words.replace('{amount}', price[0].said[lang])]));
  app.say({ purpose: 'read_back', ...toSay(app, readBack), ...app.file, why: line.why(line.facts[0]) });
  yield app.time + 1500;
  const read = says('me', READ_BACK, { heard: { amount: price } });
  yield read.settledAt + 200;
  goesTo('waiting_them', 'yes_me');
  yield app.time + 500;
  other = says('them', YES_BUT);
  yield other.settledAt + 1500;
  other = says('me', READ_BACK, { heard: { amount: price } });
  yield app.time + 1200;
  says('them', YES, { echo: true });
  yield other.settledAt + 900;
  const agreed = says('them', the('yes'));
  yield agreed.settledAt + 300;
  const deal = { value: offer.value, proof: [...offer.proof, read.proof(read.facts[0]), agreed.proof(agreed.facts[0])] };
  app.agree('agreed', [{ ...item, version: item.version + 1, deal }], { agreed_at: '2027-01-11T09:05:00+03:00' });
  const why = agreed.why(agreed.facts[0]);
  app.show({ check: 9, level: 'green', title_key: 'check.both_yes', vars: { item_ids: [item.id] }, proof: [agreed.proof(agreed.facts[0])], ...app.file, why });
  app.say({ purpose: 'reply', note: { lang: app.state.sides.me.lang, text: 'وافق الطرف الآخر. يمكنك المتابعة.' }, ...app.file, why });
  yield app.time + 5000;
  app.close('expired');
  yield app.time + 400;

  // The recording ends when a line has just ended. Its last results still come, also a question, and then the call is over.
  line = says('them', the('duration'), { settle: { ways: { duration: 'open' } }, on: { ask: asks } });
  yield line.end + 80;
  app.finish();
}
