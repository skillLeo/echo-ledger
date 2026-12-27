// The calls nobody could write by hand: three hours of talk, a very fast speaker, and one in which everything goes wrong.
// They are made when somebody asks for them and never saved in the repository. Nobody and nothing in them is real.

import { App } from './app.mjs';
import { FACTS, keysOf, SENTENCES } from './sentences.mjs';
import { everythingGoesWrong, knowsTheDeal, priceChanged } from './trouble.mjs';

const RIYADH = { lang: 'ar', tz: 'Asia/Riyadh', country: 'SA', city: 'riyadh' };
const DUBAI = { lang: 'ar', tz: 'Asia/Dubai', country: 'AE', city: 'dubai' };
const KARACHI = { lang: 'ur', tz: 'Asia/Karachi', country: 'PK', city: 'karachi' };
const LONDON = { lang: 'en', tz: 'Europe/London', country: 'GB', city: 'london' };

/** How many facts of 100 do not go well: two ears differ and the second or the first was right, or nobody can tell. */
const TROUBLE = [['again', 6], ['first', 6], ['open', 3]];

/** One of the sentences, with a pair of readings for each fact in it. */
function anySentence(random) {
  const sentence = random.one(SENTENCES);
  let row;
  const heard = Object.fromEntries(keysOf(sentence.en).map((key) => {
    // Both ends of a range stand in the same row, so the low one is below the high one.
    const { pairs, end } = FACTS[key];
    if (end !== 'high') row = random.whole(0, pairs.length - 1);
    return [key, end || random.chance(50) ? pairs[row] : pairs[row].toReversed()];
  }));
  return { sentence, heard };
}

/** What happens to one fact. The two ends of a range, and how often an amount is paid, are heard well. */
function anyWay(random, key) {
  let dice = random.whole(1, 100);
  const found = TROUBLE.find(([, percent]) => (dice -= percent) <= 0);
  return !found || FACTS[key].end || key === 'per' ? 'sure' : found[0];
}

/**
 * Two people talk for so many minutes, line after line, sometimes at the same time. `breaks`: after which part of the
 * call something stops, what it is, and for how long.
 */
function* talk(app, { minutes, fast = false, breaks = [] }) {
  const { random } = app;
  const { sides, file_id } = app.state;
  const until = minutes * 60_000;
  const free = { me: 0, them: 0 };
  /** A price that is not the one of the deal, and what our user does with the card. */
  const compare = (line) => {
    const fact = line.found.find(({ key, state }) => key === 'amount' && state === 'clear');
    const { value, unit } = fact?.readings[fact.best].of ?? {};
    if (!file_id || app.card || line.side !== 'them' || unit !== 'riyal' || value === 15_000 || line.facts.some(({ key }) => key === 'per')) return;
    const id = priceChanged(app, line, fact);
    app.in(random.whole(6000, 20_000), () => {
      if (app.card?.id === id) app.close(random.one(['closed', 'not_important', 'expired']));
      app.unsay('closed');
    });
  };
  /** Our user answers most of the open questions with a tap. */
  const ask = (line, fact) => {
    if (random.chance(70)) app.in(random.whole(2500, 9000), () => line.clear(fact, random.whole(0, 1), 'tap'));
  };

  app.change({});
  yield 900;
  app.change({ state: 'live' });
  if (file_id) knowsTheDeal(app);
  yield 2400;
  let side = 'me';
  while (app.clock < until) {
    if (breaks[0] && app.clock >= breaks[0][0] * until) {
      const [, what, ms] = breaks.shift();
      yield app.time + 7000;
      app[what](ms);
      yield app.time + ms + 1500;
    }
    if (random.chance(fast ? 40 : 68)) side = side === 'me' ? 'them' : 'me';
    const start = Math.max(app.time, free[side]);
    const { sentence, heard } = anySentence(random);
    const line = app.line({
      side, start, sentence, heard, plain: random.chance(55), on: { settled: compare, ask },
      dialect: sides[side].lang === 'ar' && random.chance(30) ? 'gulf' : undefined,
      speaker: side === 'them' && random.chance(20) ? random.one(['s1', 's2']) : undefined,
      sound: random.chance(4) ? random.one(['quiet', 'clipped', 'gaps']) : undefined,
    });
    line.speak({ fast }).settle({
      ways: Object.fromEntries(Object.keys(heard).map((key) => [key, anyWay(random, key)])),
      ear2: random.chance(94) ? 'in time' : random.one(['late', 'late', 'never']),
    });
    free[side] = line.finalAt + 60;
    yield Math.max(start, line.end + random.whole(fast ? -2600 : -300, fast ? 200 : 1900));
  }
  yield app.time + 7000;
  app.finish();
}

const CALLS = {
  'three-hours': {
    title: 'Three hours of talk, with a pause and a lost connection',
    state: { sides: { me: RIYADH, them: LONDON }, file_id: 'p_olivia', pack: { state: 'ready', read: 4, of: 4 } },
    script: (app, minutes = 180) => talk(app, { minutes, breaks: [[0.4, 'pause', 600_000], [0.7, 'lose', 8000]] }),
  },
  'fast-speaker': {
    title: 'Two people who speak very fast, and often at the same time',
    state: { sides: { me: KARACHI, them: DUBAI } },
    script: (app, minutes = 4) => talk(app, { minutes, fast: true }),
  },
  'all-wrong': {
    title: 'Everything goes wrong',
    state: { sides: { me: RIYADH, them: LONDON } },
    script: everythingGoesWrong,
  },
};

/** The calls that can be made: name → title. */
export const MADE = Object.fromEntries(Object.entries(CALLS).map(([name, { title }]) => [name, title]));

/** The bytes of a made call. `minutes`: how long the two talk, when it is not as long as usual. */
export function makeCall(name, { seed = 1, minutes } = {}) {
  const { title, state, script } = CALLS[name];
  const app = new App(name, title, seed, state);
  return app.run(script(app, minutes));
}
