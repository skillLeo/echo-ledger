// The ways to break a call that nobody would notice by looking at it, each with the check that has to turn red. The
// changes are made on the saved stories in three languages, and on the made call in which everything goes wrong.
//
//   node tools/madad-golden/breaks.mjs          every wrong change, and who sees it
//   node tools/madad-golden/breaks.mjs price    only the ones whose text holds this word
//
// "contract" is the check of tools/madad-pretend-call: it knows the rules, but not what was really said. "golden" is
// compare.mjs with a file written by hand from the pictures: it knows what this call has to show.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { checkCall } from '../madad-pretend-call/check.mjs';
import { makeCall } from '../madad-pretend-call/make.mjs';
import { differences } from './compare.mjs';

export const LANGS = ['en', 'ar', 'ur'];
export const GOLDEN = JSON.parse(readFileSync(new URL('golden/story.json', import.meta.url), 'utf8'));

const rowsOf = (text) => text.trimEnd().split('\n').map((row) => JSON.parse(row));
const STORIES = Object.fromEntries(LANGS.map((lang) => [lang, readFileSync(new URL(`../madad-pretend-call/calls/story-${lang}.jsonl`, import.meta.url), 'utf8')]));
const ALL_WRONG = makeCall('all-wrong').toString();

const PLACE = { heard: 'in_heard', shown: 'in_shown', translation: 'in_translation' };

/** The messages of a call, and the ways to reach into them. The changes below use nothing else. */
class Call {
  constructor(rows, lang) {
    [this.header, ...this.rows] = rows;
    this.lang = lang;
  }

  all(type, fits = () => true) {
    return this.rows.filter((row) => row.type === type && fits(row.data));
  }

  first(type, fits) {
    return this.all(type, fits)[0] ?? assert.fail(`no ${type} fits`);
  }

  card(check) {
    return this.first('check.card', ({ card }) => card.check === check);
  }

  sentence(id) {
    return this.first('say.text', (data) => data.id === id);
  }

  /** Every message about a line, or only the ones after it was settled. */
  line(id, { settled = false } = {}) {
    const rows = this.rows.filter(({ data }) => data.line?.id === id);
    return settled ? rows.slice(rows.findIndex(({ type }) => type === 'line.settled')) : rows;
  }

  remove(...rows) {
    this.rows = this.rows.filter((row) => !rows.includes(row));
  }

  add(at_ms, type, data) {
    const [{ v, call }] = this.rows;
    const row = { v, seq: 0, type, call, at_ms, data };
    const after = this.rows.findIndex((other) => other.at_ms > at_ms);
    this.rows.splice(after < 0 ? this.rows.length : after, 0, row);
    return row;
  }

  /** The bytes of the call, its messages numbered again, and the messages about each line too. */
  bytes({ numbered = true } = {}) {
    const rev = new Map();
    if (numbered) {
      this.rows.forEach((row, i) => {
        row.seq = i + 1;
        const { line } = row.data;
        if (line) rev.set(line.id, (line.rev = (rev.get(line.id) ?? 0) + 1));
      });
    }
    return Buffer.from([this.header, ...this.rows].map((row) => `${JSON.stringify(row)}\n`).join(''));
  }
}

/** Puts other words into a text of a line, and moves the places of the facts behind them. */
function write(line, part, was, now) {
  const { text } = line[part];
  const at = text.indexOf(was);
  if (at < 0) return;
  line[part].text = text.slice(0, at) + now + text.slice(at + was.length);
  const moved = (n) => (n > at ? n + now.length - was.length : n);
  for (const fact of line.facts) if (fact[PLACE[part]]) fact[PLACE[part]] = fact[PLACE[part]].map(moved);
  if (line[part].stable > at) line[part].stable = moved(line[part].stable);
}
const wordsOf = (line, part, fact) => line[part].text.slice(...fact[PLACE[part]]);
const FOUR = /4,000|four thousand/;
const seven = (words) => words.replace(FOUR, (four) => (four === '4,000' ? '7,000' : 'seven thousand'));

/** Both ears heard another value: the text, the readings and the value all say so, and the call fits together. */
function heardAs(call, id, n, value, as) {
  for (const { data: { line } } of call.line(id)) {
    const fact = line.facts[n];
    if (!fact) continue;
    for (const part of Object.keys(PLACE)) if (line[part] && fact[PLACE[part]]) write(line, part, wordsOf(line, part, fact), as(wordsOf(line, part, fact)));
    if (line.ear2?.text) line.ear2.text = as(line.ear2.text);
    if (!fact.readings) continue;
    fact.value = value;
    fact.readings = fact.readings.map((reading) => ({ ...reading, value, text: as(reading.text) }));
  }
}

const YES = { en: 'Yes, ', ar: 'نعم، ', ur: 'جی ہاں، ' };
const VERY = { en: ' very', ar: ' جدًا', ur: ' بہت' };

/**
 * what: what a person would see. on: "story" (all three languages) or "all-wrong". by: who has to see it, the rule of the
 * contract's check or the kind of difference from the golden file. change: makes the call wrong. open: nobody sees it yet;
 * the test says so when somebody does, then this mark goes away.
 */
export const BREAKS = [
  // ---- a key fact is wrong, and nothing says so
  {
    what: 'The translation says another price than the line', on: 'story', by: 'contract: translation',
    change: (call) => call.line('them-5', { settled: true }).forEach(({ data: { line } }) => write(line, 'translation', wordsOf(line, 'translation', line.facts[0]), seven(wordsOf(line, 'translation', line.facts[0])))),
  },
  {
    what: 'The line says another price than the ears heard', on: 'story', by: 'contract: covers',
    change: (call) => call.line('them-5', { settled: true }).forEach(({ data: { line } }) => write(line, 'shown', wordsOf(line, 'shown', line.facts[0]), seven(wordsOf(line, 'shown', line.facts[0])))),
  },
  {
    what: 'Both ears hear 50% where 15% was said, and everything fits together', on: 'story', by: 'golden: missing fact',
    change: (call) => heardAs(call, 'me-7', 0, 50, (words) => words.replace('15', '50')),
  },
  {
    what: 'Two ears heard two numbers, and no red line comes', on: 'story', by: 'golden: missing red',
    change: (call) => {
      call.remove(...call.rows.filter(({ type, data }) => type.startsWith('fact.') && data.fact_id === 'them-10/f2'));
      for (const { data: { line } } of call.line('them-10', { settled: true })) {
        const [, fact] = line.facts;
        const [reading] = fact.readings;
        Object.assign(fact, { state: 'clear', value: reading.value, ears: 1, tries: 0, readings: [{ ...reading, ears: 1 }] });
        line.state = 'clear';
      }
    },
  },
  {
    what: 'A price is clear, and only one ear heard it', on: 'story', by: 'golden: fact ears',
    change: (call) => call.line('them-5', { settled: true }).forEach(({ data: { line: { facts: [fact] } } }) => {
      fact.ears = 1;
      fact.readings.forEach((reading) => (reading.ears = 1));
    }),
  },
  {
    // The contract counts only different engines (4.3), and its check does not compare the fact with its line yet.
    what: 'One engine is counted as two ears', on: 'story', by: 'contract: ears', open: true,
    change: (call) => call.line('them-5', { settled: true }).forEach(({ data: { line } }) => {
      line.ears = 1;
      delete line.ear2;
      line.shown.from = 'ear1';
    }),
  },
  {
    what: 'A yes is clear, and only one ear heard it', on: 'story', by: 'contract: ears',
    change: (call) => call.line('them-11', { settled: true }).forEach(({ data: { line: { facts: [fact] } } }) => {
      fact.ears = 1;
      fact.readings.forEach((reading) => (reading.ears = 1));
    }),
  },
  {
    what: 'Listening again decides for the wrong hour', on: 'story', by: 'golden: red value',
    change: (call) => {
      let wrong;
      for (const { data: { line } } of call.line('them-12', { settled: true })) {
        const [fact] = line.facts;
        wrong ??= { ...fact, shown: wordsOf(line, 'shown', fact), translation: wordsOf(line, 'translation', fact) };
        if (fact.state !== 'clear') continue;
        write(line, 'shown', wordsOf(line, 'shown', fact), wrong.shown);
        write(line, 'translation', wordsOf(line, 'translation', fact), wrong.translation);
        const { ears } = fact;
        fact.value = wrong.value;
        fact.readings.forEach((reading, i) => (reading.ears = i ? 1 : ears));
      }
    },
  },
  {
    what: 'The question shows only one of the two numbers', on: 'story', by: 'contract: question',
    change: (call) => call.all('fact.ask', ({ fact_id }) => fact_id === 'them-6/f3').forEach(({ data: { line } }) => {
      const fact = line.facts[2];
      write(line, 'shown', wordsOf(line, 'shown', fact), '15%');
    }),
  },
  {
    what: 'The red line stands under the wrong word', on: 'story', by: 'contract: covers',
    change: (call) => call.all('fact.checking', ({ fact_id }) => fact_id === 'them-6/f3').forEach(({ data: { line: { shown, facts: [, , fact] } } }) => {
      const end = shown.text.length - 1;
      fact.in_shown = [shown.text.lastIndexOf(' ', end) + 1, end];
    }),
  },
  {
    what: 'The red line cuts a word in two', on: 'story', by: 'contract: place',
    change: (call) => call.all('fact.checking', ({ fact_id }) => fact_id === 'them-6/f3').forEach(({ data: { line: { facts: [, , fact] } } }) => (fact.in_shown[0] += 1)),
  },
  {
    what: 'A red line stays longer than six seconds without a question', on: 'story', by: 'contract: limit',
    change: (call) => {
      const [clear] = call.all('fact.clear', ({ fact_id }) => fact_id === 'them-12/f1');
      call.remove(clear, ...call.all('fact.unsure', ({ fact_id }) => fact_id === 'them-12/f2'));
    },
  },
  {
    what: 'The number becomes clear although nobody listened again or answered', on: 'story', by: 'contract: fact-state',
    change: (call) => (call.first('fact.clear', ({ fact_id }) => fact_id === 'them-6/f3').data.by = 'ear2'),
  },
  {
    what: 'A date gets a month nobody said', on: 'story', langs: ['en'], by: 'golden: missing fact',
    change: (call) => call.line('them-7', { settled: true }).forEach(({ data: { line: { facts: [, , fact] } } }) => {
      fact.value = { ...fact.value, month: 2 };
      fact.readings.forEach((reading) => (reading.value = fact.value));
    }),
  },
  {
    what: 'Nine becomes nine in the evening, and nobody said evening', on: 'story', by: 'golden: red value',
    change: (call) => call.line('them-12', { settled: true }).forEach(({ data: { line: { facts: [fact] } } }) => {
      const evening = ({ min }) => (min === 540 ? { min, half: 'pm' } : { min });
      fact.value = evening(fact.value);
      fact.readings.forEach((reading) => (reading.value = evening(reading.value)));
    }),
  },
  {
    what: 'A key fact disappears from the line', on: 'story', by: 'contract: fact-list',
    change: (call) => call.line('them-9', { settled: true }).slice(1).forEach(({ data: { line } }) => line.facts.splice(1, 1)),
  },
  {
    what: 'A key fact is never found', on: 'story', by: 'golden: missing fact',
    change: (call) => call.line('them-9').forEach(({ data: { line } }) => line.facts.splice(1, 1)),
  },
  {
    what: 'The translation loses a "not", without a mark', on: 'all-wrong', by: 'contract: translation',
    change: (call) => {
      const { data: { line } } = call.first('fact.clear', ({ line: { side, facts: [fact] } }) => side === 'them' && fact.kind === 'not');
      const not = wordsOf(line, 'translation', line.facts[0]);
      line.translation.text = line.translation.text.replace(not, '').trim();
      delete line.facts[0].in_translation;
    },
  },
  {
    what: 'The translation says a yes nobody said', on: 'story', by: 'golden: translation text',
    change: (call) => call.line('them-9', { settled: true }).forEach(({ data: { line } }) => {
      const { lang, text } = line.translation;
      write(line, 'translation', text.slice(0, 1), YES[lang] + text.slice(0, 1));
    }),
  },
  {
    what: 'Only one end of "from 30 to 60" becomes clear', on: 'all-wrong', by: 'contract: partners',
    change: (call) => {
      const { data: { line } } = call.first('fact.clear', ({ line: { facts: [fact] } }) => fact.range);
      line.facts[1].state = 'held';
      line.state = 'held';
    },
  },
  {
    what: 'The name is another one', on: 'story', by: 'golden: missing fact',
    change: (call) => {
      const other = { en: 'Walid', ar: 'وليد', ur: 'ولید' }[call.lang];
      const name = { en: 'Khalid', ar: 'خالد', ur: 'خالد' }[call.lang];
      const read = call.lang === 'ur' ? ['Khalid', 'Walid'] : ['خالد', call.lang === 'ar' ? 'ولید' : 'وليد'];
      heardAs(call, 'them-1', 0, other, (words) => words.replace(name, other).replace(...read));
    },
  },

  // ---- the words
  {
    what: 'A word is another one, and no key fact is in it', on: 'story', by: 'golden: line text',
    change: (call) => call.line('them-3').forEach(({ data: { line } }) => {
      const word = line.shown.text.split(' ')[1];
      for (const part of ['heard', 'shown']) if (line[part]) write(line, part, word, word + VERY[line.lang]);
      if (line.ear2?.text) line.ear2.text = line.shown.text;
    }),
  },
  {
    what: 'A settled line changes later, without a doubt', on: 'story', by: 'contract: words',
    change: (call) => call.all('line.translation', ({ line }) => line.id === 'them-3').forEach(({ data: { line } }) => (line.shown.text += VERY[line.lang])),
  },
  {
    what: 'What the ears heard is written over', on: 'story', by: 'contract: heard',
    change: (call) => call.all('line.translation', ({ line }) => line.id === 'them-3').forEach(({ data: { line } }) => (line.heard.text += VERY[line.lang])),
  },
  {
    what: 'A line is never finished', on: 'story', by: 'contract: ends',
    change: (call) => call.remove(...call.line('them-3', { settled: true }), ...call.all('line.final', ({ line }) => line.id === 'them-3')),
  },
  {
    what: 'A whole line is missing', on: 'story', by: 'golden: missing line',
    change: (call) => {
      call.remove(...call.line('me-10'));
      call.rows = JSON.parse(JSON.stringify(call.rows));
    },
  },
  {
    what: 'The own voice comes back as a line of the other side', on: 'story', by: 'golden: extra line',
    change: (call) => {
      const last = call.all('line.words', ({ line }) => line.side === 'them').at(-1).data.line.n;
      for (const row of structuredClone(call.line('me-10'))) {
        const { line } = row.data;
        call.add(row.at_ms, row.type, JSON.parse(JSON.stringify(row.data).replaceAll('"me-10', `"them-${last}`).replace('"side":"me"', '"side":"them"').replace(`"n":${line.n}`, `"n":${last}`)));
      }
      for (const row of call.line(`them-${last}`).filter(({ data: { line } }) => line.start_ms === 582000)) {
        row.data = JSON.parse(JSON.stringify(row.data).replaceAll(`"them-${last}`, `"them-${last + 1}`).replace(`"n":${last}`, `"n":${last + 1}`));
      }
    },
  },

  // ---- the cards
  {
    what: 'A card does not come', on: 'story', by: 'golden: missing card',
    change: (call) => {
      const card = call.card(8);
      call.remove(card, ...call.all('check.gone', ({ card_id }) => card_id === card.data.card.id));
    },
  },
  {
    what: 'A card comes that nobody needs', on: 'story', by: 'golden: extra card',
    change: (call) => {
      const card = structuredClone(call.card(8).data.card);
      Object.assign(card, { id: 'card-90', since_ms: 480_000 });
      call.add(480_000, 'check.card', { card });
      call.add(490_000, 'check.gone', { card_id: 'card-90', reason: 'expired' });
    },
  },
  {
    what: 'A card comes a second late', on: 'story', by: 'golden: card second',
    change: (call) => {
      const row = call.card(2);
      const say = call.sentence('say-5');
      call.remove(row, say);
      row.data.card.since_ms += 1000;
      call.add(row.at_ms + 1000, 'check.card', row.data);
      call.add(Math.max(say.at_ms, row.at_ms + 1000), 'say.text', say.data);
    },
  },
  {
    what: 'A card stays after it was answered', on: 'story', by: 'golden: card second',
    change: (call) => {
      const gone = call.first('check.gone', ({ card_id }) => card_id === call.card(2).data.card.id);
      call.remove(gone);
      call.add(gone.at_ms + 2000, 'check.gone', gone.data);
    },
  },
  {
    what: 'Two cards stand there at once', on: 'story', by: 'contract: one-card',
    change: (call) => call.remove(call.first('check.gone', ({ card_id }) => card_id === call.card(4).data.card.id)),
  },
  {
    what: 'The card says another agreed price than the deal', on: 'story', by: 'contract: card',
    change: (call) => (call.card(1).data.card.vars.agreed.value = 6000),
  },
  {
    what: 'The card says another new price than the line', on: 'story', by: 'golden: card value',
    change: (call) => (call.card(1).data.card.vars.now.value = 4500),
  },
  {
    what: 'The card says the price was for the app', on: 'story', by: 'golden: card value',
    change: (call) => {
      const { vars } = call.card(1).data.card;
      vars.agreed_for = vars.now_for.slice(1);
    },
  },
  {
    what: 'The card says fifty was said before, and it was forty', on: 'story', by: 'golden: card value',
    change: (call) => (call.card(2).data.card.vars.before.value = 40),
  },
  {
    what: 'The day off is in the wrong country', on: 'story', by: 'golden: card value',
    change: (call) => {
      const { card } = call.card(4).data;
      card.vars.country = 'KW';
      card.proof[0].country = 'KW';
    },
  },
  {
    what: 'The better day is a day off too', on: 'story', by: 'contract: card',
    change: (call) => (call.card(4).data.card.vars.better = '2027-01-16'),
  },
  {
    what: 'A day on which the other side does not work stands there as a good one', on: 'story', by: 'contract: card',
    change: (call) => (call.card(4).data.card.vars.days[6].off = false),
  },
  {
    what: 'The clock of the other side is an hour wrong', on: 'story', by: 'golden: card value',
    change: (call) => (call.card(8).data.card.vars.clock.them.time = '15:10'),
  },
  {
    what: 'The proof plays another call', on: 'story', by: 'golden: card proof',
    change: (call) => (call.card(1).data.card.proof[0].recording_id = 'r_9nov'),
  },
  {
    what: 'The proof plays another minute', on: 'story', by: 'golden: card proof',
    change: (call) => {
      const [proof] = call.card(1).data.card.proof;
      proof.start_ms += 60_000;
      proof.end_ms += 60_000;
    },
  },
  {
    what: 'The proof is a sentence nobody said', on: 'story', by: 'contract: proof',
    change: (call) => (call.card(9).data.card.proof[0].quote += YES[call.lang].trim()),
  },
  {
    what: 'A card stands on a number that is still in doubt', on: 'story', by: 'contract: used',
    change: (call) => {
      const [{ data: { line } }] = call.line('them-9', { settled: true });
      const thirty = line.facts.find(({ kind }) => kind === 'percent');
      Object.assign(thirty, { state: 'held', ears: 1, readings: thirty.readings.map((reading) => ({ ...reading, ears: 1 })) });
      line.state = 'held';
    },
  },
  {
    what: 'A card stays although its number turned out to be another', on: 'all-wrong', by: 'contract: withdrawn',
    change: (call) => call.remove(call.first('check.gone', ({ reason }) => reason === 'fact_changed')),
  },
  {
    what: 'A card of another person stands in this call', on: 'story', by: 'contract: file',
    change: (call) => (call.card(4).data.card.file_id = 'p_somebody_else'),
  },

  // ---- the sentence to say
  {
    what: 'The sentence says another price than the card', on: 'story', by: 'golden: sentence text',
    change: (call) => {
      const { data } = call.sentence('say-1');
      data.text = data.text.replace('5,000', '6,000');
    },
  },
  {
    what: 'The meaning under the sentence says another price', on: 'story', by: 'golden: sentence meaning',
    change: (call) => {
      const { meaning } = call.sentence('say-1').data;
      meaning.text = meaning.text.replace('5,000', '6,000');
    },
  },
  {
    what: 'The sentence is marked as another language', on: 'story', by: 'golden: sentence language',
    change: (call) => {
      const { data } = call.sentence('say-1');
      data.lang = data.meaning.lang;
    },
  },
  {
    what: 'The sentence changes while our user reads it', on: 'story', by: 'contract: say',
    change: (call) => {
      const say = call.sentence('say-1');
      call.add(say.at_ms + 3000, 'say.text', { ...say.data, text: `${say.data.text} ${YES[call.lang].trim()}` });
    },
  },
  {
    what: 'The answer has no source', on: 'story', by: 'golden: sentence source',
    change: (call) => delete call.sentence('say-4').data.sources,
  },
  {
    what: 'The sentence comes a second late', on: 'story', by: 'golden: sentence second',
    change: (call) => {
      const say = call.sentence('say-3');
      call.remove(say);
      call.add(say.at_ms + 1000, 'say.text', say.data);
    },
  },
  {
    what: 'The lowest price of our user stands in the sentence', on: 'all-wrong', by: 'contract: private',
    change: (call) => (call.all('say.text')[1].data.text += ' I can pay 40,000 riyals.'),
  },
  {
    what: '"What did I miss?" tells what was said three minutes ago', on: 'all-wrong', by: 'contract: missed',
    change: (call) => (call.first('say.text', ({ purpose }) => purpose === 'missed').data.points[0].line_id = 'them-1'),
  },

  // ---- the deal
  {
    what: 'Our user says yes for the other side although both ears listen', on: 'all-wrong', by: 'contract: agreed',
    change: (call) => (call.first('call.state', ({ captions, checks }) => captions === 'on' && checks === 'paused').data.checks = 'on'),
  },
  {
    what: 'An "okay" outside the read back closes the deal', on: 'story', by: 'contract: agreed',
    change: (call) => {
      const agreed = structuredClone(call.first('agreed.changed', ({ state }) => state === 'agreed').data);
      const at = call.first('line.translation', ({ line }) => line.id === 'them-2').at_ms + 100;
      const { data: { wall } } = call.all('call.state').findLast((row) => row.at_ms <= at);
      call.add(at, 'agreed.changed', { ...agreed, agreed_at: wall });
    },
  },
  {
    what: 'The deal is closed before the other side says yes', on: 'story', by: 'contract: agreed',
    change: (call) => {
      const waiting = call.first('agreed.changed', ({ state }) => state === 'waiting_them');
      const agreed = call.first('agreed.changed', ({ state }) => state === 'agreed');
      call.remove(agreed);
      call.add(waiting.at_ms + 2000, 'agreed.changed', agreed.data);
    },
  },
  {
    what: 'The deal saves another price than the one read back', on: 'story', by: 'contract: agreed',
    change: (call) => (call.first('agreed.changed', ({ state }) => state === 'agreed').data.items[0].deal.value.value = 4000),
  },
  {
    what: 'A point of the deal is not saved', on: 'story', by: 'golden: deal value',
    change: (call) => {
      for (const { data } of call.all('agreed.changed')) data.items = data.items.filter(({ id }) => id !== 'ag-4');
      call.card(9).data.card.vars.item_ids.pop();
    },
  },
  {
    what: 'The deal was agreed at another time of day', on: 'story', by: 'golden: deal value',
    change: (call) => {
      const { data } = call.first('agreed.changed', ({ state }) => state === 'agreed');
      data.agreed_at = data.agreed_at.replace('T11:09', 'T11:19');
    },
  },

  // ---- the messages
  { what: 'A message is lost on the way', on: 'story', by: 'contract: seq', numbered: false, change: (call) => call.remove(call.card(4)) },
  {
    what: 'Two messages change places', on: 'story', by: 'contract: seq', numbered: false,
    change: (call) => {
      const i = call.rows.indexOf(call.card(4));
      [call.rows[i], call.rows[i + 1]] = [call.rows[i + 1], call.rows[i]];
    },
  },
  { what: 'A message of another call comes in between', on: 'story', by: 'contract: call-id', change: (call) => (call.card(4).call = 'c_another_call') },
  {
    what: 'The time of day is an hour wrong', on: 'story', by: 'contract: wall',
    change: (call) => {
      const { data } = call.all('call.state').at(-1);
      data.wall = data.wall.replace('T11', 'T12');
    },
  },
  {
    what: 'A card is still there when the call is over', on: 'story', by: 'golden: card second',
    change: (call) => call.remove(call.first('check.gone', ({ reason }) => reason === 'call_ended')),
  },
];

/** Who sees what in a call: the rules of the contract it breaks, and its differences from the golden file. */
export function seenBy(bytes, golden, lang) {
  const contract = [...new Set(checkCall(bytes).errors.map(({ rule }) => `contract: ${rule}`))];
  const found = golden ? differences(rowsOf(bytes.toString()).slice(1), golden, lang) : [];
  return { contract, golden: [...new Set(found.map(({ what }) => `golden: ${what}`))], found };
}

/** Who sees what after these changes, made one after the other in one call. */
export function after(on, lang, changes, how) {
  const [text, golden] = on === 'story' ? [STORIES[lang], GOLDEN] : [ALL_WRONG];
  const call = new Call(rowsOf(text), lang);
  for (const change of changes) change(call);
  const bytes = call.bytes(how);
  assert.notEqual(bytes.toString(), text, 'the change changes nothing');
  return seenBy(bytes, golden, lang);
}

/** A row of the list, tried: who sees the wrong change, for each language. */
export const tried = ({ on, langs = LANGS, change, ...how }) => (on === 'story' ? langs : ['en']).map((lang) => ({ lang, after: after(on, lang, [change], how) }));

/** Every call the list starts from, as it is: nobody may see anything. */
export const right = () => [...LANGS.map((lang) => [`story-${lang}`, seenBy(Buffer.from(STORIES[lang]), GOLDEN, lang)]), ['all-wrong', seenBy(Buffer.from(ALL_WRONG))]];

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const wanted = (process.argv[2] ?? '').toLowerCase();
  let holes = 0;
  for (const row of BREAKS.filter(({ what }) => what.toLowerCase().includes(wanted))) {
    for (const { lang, after } of tried(row)) {
      const all = [...after.contract, ...after.golden];
      const seen = all.includes(row.by);
      if (seen === Boolean(row.open)) holes += 1;
      const others = all.filter((one) => one !== row.by).join(', ');
      console.log(`${seen ? 'seen' : 'HOLE'}  ${lang}  ${row.what}  <- ${row.by}${row.open ? ' (known)' : ''}${others ? `, also ${others}` : ''}`);
    }
  }
  console.log(holes ? `${holes} differ from the list` : 'every wrong change is seen by the check that has to, or known as open');
  process.exitCode = holes ? 1 : 0;
}
