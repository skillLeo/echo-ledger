// Lays what a call shows beside a golden file and says every difference in one sentence: missing, too many, the wrong
// second, the wrong value, the wrong words, the wrong proof. A golden file is written by hand from the pictures, before the program that
// has to match it exists. Its calls are invented, so a difference may show their words.
//
//   node tools/madad-golden/compare.mjs <golden.json> <call.jsonl> [--lang en|ar|ur]

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { isDeepStrictEqual, parseArgs } from 'node:util';

/** A second may be off by this much. */
export const NEAR = 0.5;
/** Two things further apart than this are not the same thing at the wrong second, but one missing and one too many. */
const SAME = 5;
const RED = ['checking', 'ask', 'unsure'];
/** The reader may call a bare "five thousand" a number, and the golden file a price: the value counts. */
const COUNTED = ['number', 'amount', 'percent'];
const kindOf = (kind) => (COUNTED.includes(kind) ? 'number' : kind);
const clock = (s) => `${Math.floor(s / 60)}:${(s % 60).toFixed(1).padStart(4, '0')}`;
const show = (value) => (value === undefined ? 'nothing' : typeof value === 'string' ? `"${value}"` : JSON.stringify(value));

/** The messages of a saved call. */
export const messagesOf = (text) =>
  text.split('\n').filter((row) => row.trim()).map((row) => JSON.parse(row)).filter((message) => !('madad_call' in message));

/** What a person sees in a call, with the seconds: cards, red lines, sentences, the deal, and the lines as they are at the end. */
export function seen(messages) {
  const [cards, red, sentences, deals, lines, open] = [[], [], [], [], new Map(), new Map()];
  let sentence;
  for (const { type, at_ms, data } of messages) {
    const now = at_ms / 1000;
    if (type === 'check.card') {
      const known = cards.find(({ card }) => card.id === data.card.id);
      if (known) known.card = data.card;
      else cards.push({ card: data.card, from: now });
    }
    if (type === 'check.gone') Object.assign(cards.findLast(({ card, until }) => card.id === data.card_id && until === undefined) ?? {}, { until: now, gone: data.reason });
    if (type === 'say.text') sentences.push((sentence = { ...data, from: now }));
    if (type === 'say.gone' && sentence?.id === data.id) sentence.until = now;
    if (type === 'agreed.changed') deals.push({ ...data, from: now });
    if (type === 'line.gone') lines.delete(data.line_id);
    if (!data.line) continue;
    lines.set(data.line.id, data.line);
    for (const fact of data.line.facts) {
      const line = open.get(fact.id);
      if (RED.includes(fact.state)) {
        if (!line) open.set(fact.id, red[red.push({ side: data.line.side, from: now }) - 1]);
        const one = open.get(fact.id);
        Object.assign(one, { kind: fact.kind, readings: fact.readings?.map(({ value }) => value), end: fact.state });
        if (fact.state === 'ask') one.ask ??= now;
      } else if (line) {
        Object.assign(line, { until: now, end: fact.state, value: fact.value });
        open.delete(fact.id);
      }
    }
  }
  return { cards, red, sentences, deals, lines: [...lines.values()] };
}

/** Every difference between the messages of a call and a golden file, as { at, what, text }. */
export function differences(messages, golden, lang) {
  const out = [];
  const say = (at, what, text) => out.push({ at, what, text: `${clock(at)} ${text}` });
  /** A value of the golden file: the one for this language where there are three. */
  const own = (value) =>
    Array.isArray(value) ? value.map(own)
    : typeof value !== 'object' || value === null ? value
    : ['en', 'ar', 'ur'].every((name) => name in value) ? own(value[lang])
    : Object.fromEntries(Object.entries(value).map(([key, part]) => [key, own(part)]));
  const wanted = own(golden);
  const has = seen(messages);

  /** Pairs the wanted ones with the seen ones: the nearest of the same sort. What stays alone is missing or too many. */
  const pair = (want, got, alike, name, sort) => {
    const free = new Set(got);
    const pairs = [];
    for (const one of want) {
      const near = [...free].filter((other) => alike(one, other) && Math.abs(other.from - one.from) <= SAME).sort((a, b) => Math.abs(a.from - one.from) - Math.abs(b.from - one.from))[0];
      if (!near) say(one.from, `missing ${sort}`, `the ${name(one)} is missing`);
      else {
        free.delete(near);
        pairs.push([one, near]);
      }
    }
    for (const one of free) say(one.from, `extra ${sort}`, `the ${name(one)} is one too many`);
    return pairs;
  };
  const second = (sort, name, want, got, word) => {
    if (want === undefined) return;
    if (got === undefined) say(want, `${sort} second`, `the ${name} never ${word}`);
    else if (Math.abs(got - want) > NEAR) say(want, `${sort} second`, `the ${name} ${word} at ${clock(got)}`);
  };

  const cardName = (one) => `card ${one.title_key ?? one.card.title_key}`;
  for (const [want, { card, ...got }] of pair(wanted.cards, has.cards, (a, b) => a.check === b.card.check, cardName, 'card')) {
    const name = cardName(want);
    second('card', name, want.from, got.from, 'comes');
    second('card', name, want.until, got.until, 'goes');
    if (want.seen_at !== undefined && !(got.from <= want.seen_at + NEAR && (got.until ?? Infinity) >= want.seen_at)) say(want.seen_at, 'card second', `the ${name} is not on the screen, the picture has it`);
    if (want.gone !== got.gone) say(want.until, 'card end', `the ${name} goes because of ${show(got.gone)}, not ${show(want.gone)}`);
    if (want.level !== card.level) say(want.from, 'card colour', `the ${name} is ${card.level}, not ${want.level}`);
    if (want.topic !== card.topic?.names.en) say(want.from, 'card value', `the ${name} is about ${show(card.topic?.names.en)}, not ${show(want.topic)}`);
    for (const [key, value] of Object.entries(want.vars ?? {})) {
      const is = key.endsWith('_for') ? card.vars?.[key]?.map(({ names }) => names.en) : card.vars?.[key];
      if (!isDeepStrictEqual(is, value)) say(want.from, 'card value', `the ${name} says ${key} ${show(is)}, not ${show(value)}`);
    }
    proofs(name, want, card.proof ?? []);
  }

  function proofs(name, { from, proof }, got) {
    const free = [...got];
    for (const want of proof) {
      const fits = free.find((one) => Object.entries(want).every(([key, value]) => (key === 'start_ms' ? Math.abs(one[key] - value) <= NEAR * 1000 : isDeepStrictEqual(one[key], value))));
      if (fits) free.splice(free.indexOf(fits), 1);
      else say(from, 'card proof', `the ${name} has no proof ${want.kind} ${show(want.quote ?? want.date)}`);
    }
    for (const one of free) say(from, 'card proof', `the ${name} has a proof too many: ${one.kind} ${show(one.quote ?? one.date)}`);
  }

  const redName = (one) => `red line on a ${kindOf(one.kind)} of ${one.side}`;
  for (const [want, got] of pair(wanted.red, has.red, (a, b) => a.side === b.side && kindOf(a.kind) === kindOf(b.kind), redName, 'red')) {
    const name = redName(want);
    second('red', name, want.from, got.from, 'comes');
    second('red', name, want.ask, got.ask, 'becomes a question');
    if (want.ask === undefined && got.ask !== undefined) say(got.ask, 'red end', `the ${name} becomes a question`);
    second('red', name, want.until, got.until, 'goes');
    if (want.readings && !isDeepStrictEqual(got.readings, want.readings)) say(want.from, 'red value', `the ${name} is between ${show(got.readings)}, not ${show(want.readings)}`);
    if (want.end !== got.end) say(want.from, 'red end', `the ${name} ends ${show(got.end)}, not ${show(want.end)}`);
    if (want.value !== undefined && !isDeepStrictEqual(got.value, want.value)) say(want.from, 'red value', `the ${name} settles on ${show(got.value)}, not ${show(want.value)}`);
  }

  const sayName = (one) => `sentence ${show(one.text)}`;
  const sentences = wanted.sentences.map((one, i) => ({ ...one, texts: golden.sentences[i].text }));
  for (const [want, got] of pair(sentences, has.sentences, (a, b) => a.purpose === b.purpose, sayName, 'sentence')) {
    if (want.text !== got.text) say(want.from, 'sentence text', `the sentence is ${show(got.text)}, not ${show(want.text)}`);
    if (got.lang !== lang) say(want.from, 'sentence language', `the ${sayName(want)} is marked as ${got.lang}, not ${lang}`);
    if (got.meaning && got.meaning.text !== want.texts[got.meaning.lang]) say(want.from, 'sentence meaning', `under the ${sayName(want)} stands ${show(got.meaning.text)}, not ${show(want.texts[got.meaning.lang])}`);
    second('sentence', sayName(want), want.from, got.from, 'comes');
    if (want.source && !(got.sources ?? []).some(({ url, place }) => new URL(url).host.endsWith(want.source.host) && place === want.source.place)) say(want.from, 'sentence source', `the ${sayName(want)} has no source ${want.source.host}, ${want.source.place}`);
  }

  if (wanted.deal) deal(wanted.deal);

  function deal({ states, items, agreed_at }) {
    const got = has.deals.filter(({ state }, i) => state !== has.deals[i - 1]?.state);
    if (!isDeepStrictEqual(got.map(({ state }) => state), states.map(([state]) => state))) say(states[0][1], 'deal state', `the deal goes ${got.map(({ state }) => state).join(', ')}, not ${states.map(([state]) => state).join(', ')}`);
    else states.forEach(([state, at], i) => second('deal', `deal in the state ${state}`, at, got[i].from, 'comes'));
    const last = has.deals.at(-1);
    if (!last) return;
    if (agreed_at && last.agreed_at?.slice(11, 16) !== agreed_at) say(last.from, 'deal value', `the deal was agreed at ${show(last.agreed_at?.slice(11, 16))}, not ${agreed_at}`);
    const found = new Map(last.items.map((item) => [item.topic.names.en, item]));
    for (const [topic, { value, version }] of Object.entries(items)) {
      const item = found.get(topic);
      found.delete(topic);
      const is = item?.deal?.value;
      if (!is || !Object.entries(value).every(([key, part]) => isDeepStrictEqual(is[key], part))) say(last.from, 'deal value', `${topic} is agreed as ${show(is)}, not ${show(value)}`);
      else if (item.version !== version) say(last.from, 'deal value', `${topic} has version ${item.version}, not ${version}`);
    }
    for (const topic of found.keys()) say(last.from, 'deal value', `${topic} is one point too many`);
  }

  /** The line of a side that began at this second. */
  const lineAt = ({ at, side }) => has.lines.find((line) => line.side === side && Math.abs(line.start_ms - at * 1000) <= NEAR * 1000);

  if (golden.lines) {
    const alone = new Set(has.lines);
    for (const want of golden.lines) {
      const line = lineAt(want);
      const name = `line of ${want.side}`;
      if (!line) {
        say(want.at, 'missing line', `the ${name} is missing`);
        continue;
      }
      alone.delete(line);
      const { shown, translation } = line;
      if (shown?.text !== want.text[line.lang]) say(want.at, 'line text', `the ${name} is ${show(shown?.text)}, not ${show(want.text[line.lang])}`);
      const read = (want.translated ?? want.text)[translation?.lang];
      if (translation?.text !== read) say(want.at, 'translation text', `the ${name} is translated as ${show(translation?.text)}, not ${show(read)}`);
      if (translation?.doubt) say(want.at, 'translation doubt', `the translation of the ${name} has a doubt`);
    }
    for (const { start_ms, side } of alone) say(start_ms / 1000, 'extra line', `the line of ${side} is one too many`);
  }

  for (const want of wanted.facts ?? []) {
    const line = lineAt(want);
    const free = (line?.facts ?? []).filter(({ value, state }) => value !== null && state !== 'unsure');
    for (const [kind, value] of want.facts) {
      const i = free.findIndex((fact) => kindOf(fact.kind) === kindOf(kind) && isDeepStrictEqual(fact.value, value));
      const [fact] = i < 0 ? [] : free.splice(i, 1);
      if (!fact) say(want.at, 'missing fact', `${kind} ${show(value)} of ${want.side} is missing`);
      else if (fact.state !== 'clear') say(want.at, 'fact state', `${kind} ${show(value)} of ${want.side} is ${fact.state} at the end`);
      else if (fact.ears < 2) say(want.at, 'fact ears', `${kind} ${show(value)} of ${want.side} is clear, and only one ear heard it`);
    }
    for (const { kind, value } of free) say(want.at, 'extra fact', `${kind} ${show(value)} of ${want.side} is one too many`);
  }
  return out.sort((a, b) => a.at - b.at);
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const { values, positionals } = parseArgs({ allowPositionals: true, options: { lang: { type: 'string' } } });
  if (positionals.length !== 2) {
    console.error('usage: node tools/madad-golden/compare.mjs <golden.json> <call.jsonl> [--lang en|ar|ur]');
    process.exit(2);
  }
  const [golden, text] = positionals.map((file) => readFileSync(file, 'utf8'));
  const lang = values.lang ?? JSON.parse(text.slice(0, text.indexOf('\n'))).sides?.them.lang;
  const found = differences(messagesOf(text), JSON.parse(golden), lang);
  for (const { text: sentence } of found) console.log(sentence);
  console.log(found.length ? `${found.length} differences` : 'no difference');
  process.exitCode = found.length ? 1 : 0;
}
