// The call in which everything goes wrong that can go wrong, one thing after the other: a buyer who speaks Arabic and an
// invented supplier who speaks English. Each part says what happens and what a reader has to do with it.

import { AGAIN, BROKEN_OFF, FACTS, keysOf, NOISE, READ_DAYS, READ_PRICE, SENTENCES, the, YES, YES_BUT } from './sentences.mjs';

const SHELVES = { id: 't-shelves', names: { en: 'Shelves', ar: 'الرفوف', ur: 'شیلفیں' } };
const WORK = { id: 't-work', names: { en: 'Time for the work', ar: 'مدة العمل', ur: 'کام کی مدت' } };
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

/** Another sentence for the same card. */
const ANOTHER = {
  en: 'Is that the full price for the shelves? We agreed 15,000 riyals.',
  ar: 'هل هذا هو السعر الكامل للرفوف؟ اتفقنا على 15,000 ريال.',
  ur: 'کیا یہ شیلفوں کی پوری قیمت ہے؟ ہم نے 15,000 ریال طے کیے تھے۔',
};

/** The other office is closed, and this day is a better one. */
const CLOSED = (en, ar, ur) => ({
  en: `Your office is closed that day. Does ${en} suit you?`,
  ar: `مكتبكم مغلق في ذلك اليوم. هل يناسبكم يوم ${ar}؟`,
  ur: `اس دن آپ کا دفتر بند ہے۔ کیا ${ur} ٹھیک رہے گا؟`,
});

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
  /** What a side offers now for a topic, beside the deal. A topic without a deal is a new item. */
  const offers = (line, { fact = line.facts[0], topic = SHELVES } = {}) => {
    const { value, unit } = fact.readings[fact.best].of;
    const { items } = app.deal;
    const item = items.find((one) => one.topic.id === topic.id) ?? { id: `ag-${items.length + 1}`, version: 0, topic };
    const now = { kind: fact.kind, value, unit: unit === 'riyal' ? 'SAR' : unit };
    const offer = { value: now, by: line.side, state: 'proposed', proof: [line.proof(fact)] };
    app.agree('draft', [...items.filter((one) => one !== item), { ...item, offer }]);
  };
  /** Every offer goes to the next step of the read back, or back to `proposed`. */
  const goesTo = (state, offered) => {
    const step = (item) => (item.offer ? { ...item, offer: { ...item.offer, state: offered } } : item);
    app.agree(state, app.deal.items.map(step));
  };
  /** The read back begins: the values are frozen, and our user gets a sentence with the one of this line. */
  const readsBack = (sentence, line, fact = line.facts[0]) => {
    goesTo('reading_back', 'read_back');
    const { said } = fact.readings[fact.best].of;
    const words = Object.fromEntries(Object.entries(sentence).map(([lang, text]) => [lang, text.replace(/\{\w+\}/, said[lang])]));
    app.say({ purpose: 'read_back', ...toSay(app, words), ...app.file, why: line.why(fact) });
  };
  /** Our user says it by hand: that it was read aloud, or that the other side said yes. */
  const byHand = (said_by, text) => ({ kind: 'user', text, at: app.wall, said_by });
  /** Both said yes: what was read back is the deal now, with the yes of each side, and a green card says so. */
  const bothSaidYes = (mine, theirs, why) => {
    const now = app.deal.items.filter(({ offer }) => offer);
    const deal = ({ offer: { value, proof }, ...item }) => ({ ...item, version: item.version + 1, deal: { value, proof: [...proof, mine, theirs] } });
    app.agree('agreed', app.deal.items.map((item) => (item.offer ? deal(item) : item)), { agreed_at: app.wall });
    app.show({ check: 9, level: 'green', title_key: 'check.both_yes', vars: { item_ids: now.map(({ id }) => id) }, proof: [theirs], ...app.file, why });
    app.say({ purpose: 'reply', note: { lang: app.state.sides.me.lang, text: 'وافق الطرف الآخر. يمكنك المتابعة.' }, ...app.file, why });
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
  const unchecked = line;
  // Our user taps Listen again on it, and nobody hears more than before.
  unchecked.listenAgain(unchecked.facts[0], 'nothing', { by: 'user' });
  yield app.time + 3500;
  // And here nobody can hear the line again, so nothing waits: for the time of day one ear is enough, and the name is not
  // checked, at once.
  line = says('them', the('name', 'prayer'), { settle: { ear2: 'cannot', enough: ['prayer'] } });
  yield line.settledAt + 1500;

  // The translation still says another number after a second try, then a "yes" that nobody said, and then none comes at all:
  // nobody waits longer than six seconds for it.
  line = says('them', the('count'), { wrong: { count: pair('count')[1] }, settle: { translated: 2600 } });
  yield line.end + 3300;
  line = says('them', { ...SENTENCES[1], ar: 'نعم، هذا يناسبنا.', ur: 'جی ہاں، یہ ہمارے لیے ٹھیک ہے۔' }, { invented: true, settle: { translated: 2600 } });
  yield line.end + 3300;
  line = says('them', SENTENCES[4], { untranslated: true });
  yield line.end + 6700;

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

  // The connection is lost while they speak: the line ends where it was, and one ear is all there is. What came of its
  // translation has to do, until the connection is back and brings the whole one.
  line = says('them', BROKEN_OFF, { settle: { ear2: 'never' } });
  yield line.end - 500;
  app.lose(8000);
  yield app.time + 10_500;

  // They name a price, and it stands beside the deal and on a card. Our user asks about it, and then he wants another sentence,
  // so the answer stands only in the side panel. Then a late ear hears another price: all of that goes before the doubt comes,
  // also the answer, and the card returns with the right price.
  const newPrice = (one, fact) => {
    offers(one, { fact });
    priceChanged(app, one, fact);
  };
  line = says('them', SENTENCES.at(-1), { heard: { amount: pair('amount', 1) }, on: { settled: newPrice, clear: newPrice } });
  yield line.settledAt + 2700;
  const answers = (words, source, why) => app.say({ purpose: 'answer', command_id: app.command(), note: { lang: app.state.sides.me.lang, text: words }, sources: [source], ...app.file, why });
  const why = line.why(line.facts[0]);
  answers('قالوا الآن 7,000 ريال للرفوف، والمتفق عليه 15,000 ريال.', AGREED, why);
  yield app.time + 1000;
  app.say({ purpose: 'reply', command_id: app.command(), ...toSay(app, ANOTHER), card_id: app.card.id, ...app.file, why });
  yield line.end + 5400;
  line.doubt(line.facts[0], 'again');
  yield app.time + 7000;
  // This time our user knows better.
  app.close('wrong');

  // Our user wants something heard again that was said long ago.
  settledLate.listenAgain(settledLate.facts[0], 'first', { by: 'user', tries: 2 });
  yield app.time + 3000;

  // The other office is closed on that day. Our user takes Wednesday from the week on the card: the same card comes again,
  // and then another sentence. After that he does not mind. In this week Riyadh works until Thursday, London until Friday.
  const days = [11, 12, 13, 14, 15, 16, 17].map((day) => ({ date: `2027-01-${day}`, off: day > 14 }));
  const suggests = (one, words, command_id) => app.say({ purpose: 'reply', command_id, ...toSay(app, words), card_id: app.card.id, why: one.why(one.facts[0]) });
  const dayOff = (one) => {
    app.show({
      check: 4, level: 'amber', title_key: 'check.day_off', vars: { date: '2027-01-17', country: 'GB', reason: 'weekend', better: '2027-01-14', days },
      proof: [{ kind: 'calendar', country: 'GB', date: '2027-01-17', source: 'weekend' }], why: one.why(one.facts[0]),
    });
    app.in(900, () => suggests(one, CLOSED('Thursday', 'الخميس', 'جمعرات')));
  };
  line = says('them', the('weekday', 'time'), { heard: { weekday: pair('weekday', 1) }, on: { settled: dayOff } });
  yield line.settledAt + 3800;
  const wednesday = app.command();
  app.showAgain({ better: '2027-01-13' });
  yield app.time + 1100;
  suggests(line, CLOSED('Wednesday', 'الأربعاء', 'بدھ'), wednesday);
  yield app.time + 3500;
  app.close('not_important');
  yield app.time + 500;

  // Our user looked away and asks what was said: three points, each from its line. Then a late ear doubts one of these
  // lines, so the points go first. It was heard well, and our user asks again.
  const missed = [says('me', the('month'))];
  yield missed[0].finalAt + 400;
  missed.push(says('them', SENTENCES[9]));
  yield missed[1].finalAt + 400;
  line = says('them', the('event'));
  missed.push(line);
  yield line.settledAt + 1200;
  const texts = ['قلت إن المحل الجديد يفتح في يونيو.', 'يطلب القائمة ليراجع كل بند.', 'سينقلون الرفوف القديمة بعد العيد.'];
  const points = missed.map(({ id: line_id }, i) => ({ line_id, text: texts[i] }));
  const lookBack = () => app.say({ purpose: 'missed', command_id: app.command(), lang: app.state.sides.me.lang, points, why: line.why() });
  lookBack();
  yield line.end + 4800;
  line.doubt(line.facts[0], 'first');
  yield app.time + 4500;
  lookBack();
  yield app.time + 4000;
  app.unsay('closed');
  yield app.time + 500;

  // Our user asks when he promised the drawings, and the answer comes from the file of this person.
  answers('وعدتَ بإرسال الرسومات قبل يوم الجمعة.', PROMISED, line.why());
  yield app.time + 2500;

  // It was the file of the wrong person: the card, the sentence, that earlier answer and the deal go, and another file is read.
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

  // This month's money for sentences is used up, so for a while our user cannot ask anything. The captions and the checks go on.
  app.change({ sentences: 'off' });

  // One microphone hears everybody. These lines are captions only: no card from the price, and the yes is no yes.
  line = says('both', the('amount'), { heard: { amount: turned('amount') } });
  yield line.finalAt + 300;
  line = says('both', the('yes'));
  yield line.settledAt + 1800;
  app.change({ sentences: 'on' });

  // The deal is read back. Our user stops it, so nothing is agreed, and starts once more.
  const price = pair('amount', 2).slice(0, 1);
  line = says('them', the('amount'), { heard: { amount: price }, on: { settled: (one) => offers(one) } });
  yield line.settledAt + 2500;
  readsBack(READ_PRICE, line);
  yield app.time + 2400;
  app.unsay('closed');
  goesTo('draft', 'proposed');
  yield app.time + 1800;
  readsBack(READ_PRICE, line);

  // "Yes, but" is no yes, and the echo of one is none either.
  yield app.time + 1500;
  const read = says('me', READ_PRICE, { heard: { amount: price } });
  yield read.settledAt + 200;
  goesTo('waiting_them', 'yes_me');
  yield app.time + 500;
  other = says('them', YES_BUT);
  yield other.settledAt + 1500;
  other = says('me', READ_PRICE, { heard: { amount: price } });
  yield app.time + 1200;
  says('them', YES, { echo: true });
  yield other.settledAt + 900;
  const agreed = says('them', the('yes'));
  yield agreed.settledAt + 300;
  bothSaidYes(read.proof(read.facts[0]), agreed.proof(agreed.facts[0]), agreed.why(agreed.facts[0]));
  yield app.time + 5000;
  app.close('expired');
  yield app.time + 400;

  // One more point is agreed while the second ear cannot be asked. Nobody may use what they say now, so our user says by
  // hand that the point was read aloud, and then that they said yes.
  line = says('them', the('duration'), { on: { settled: (one) => offers(one, { topic: WORK }) } });
  yield line.settledAt + 1500;
  app.change({ checks: 'paused' });
  yield app.time + 600;
  readsBack(READ_DAYS, line);
  yield app.time + 1500;
  other = says('me', READ_DAYS, { settle: { ear2: 'never' } });
  yield other.finalAt + 900;
  const mine = byHand('me', 'I said it');
  goesTo('waiting_them', 'yes_me');
  yield app.time + 500;
  other = says('them', the('yes'), { settle: { ear2: 'never' } });
  yield other.finalAt + 1500;
  bothSaidYes(mine, byHand('them', 'I heard their yes'), line.why(line.facts[0]));
  yield app.time + 5500;
  app.close('expired');
  app.change({ checks: 'on' });
  yield app.time + 600;

  // The recording ends when a line has just ended. Its last results still come, also a question, and then the call is over.
  line = says('them', the('duration'), { settle: { ways: { duration: 'open' } }, on: { ask: asks } });
  yield line.end + 80;
  app.finish();
}
