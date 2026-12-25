// A pretend recording app, for calls that are made and not recorded. It holds every line, changes it, and sends the
// whole record each time, the way docs/MADAD_CONTRACT.md wants it from the real one.
//
// The same script and the same seed give the same bytes on every computer: the random numbers are made here, from whole
// numbers only, and no clock is read.

import { readFileSync } from 'node:fs';
import { WORST_FIRST } from './line.mjs';
import { EITHER, FACTS, keysOf, QUESTION } from './sentences.mjs';
import { later } from './state.mjs';

const SCHEMA = new URL('../../docs/madad-contract.schema.json', import.meta.url);
const [, VERSION] = readFileSync(SCHEMA, 'utf8').match(/"title": "Madad contract ([\d.]+)"/);
/** Every made call starts on this Monday morning. */
const MORNING = '2027-01-11T09:00:00+03:00';

/** Random numbers that are the same for the same seed (mulberry32). */
class Random {
  constructor(seed) {
    this.state = seed >>> 0;
  }

  /** A whole number from `least` to `most`, both included. */
  whole(least, most) {
    this.state = (this.state + 0x6d2b79f5) >>> 0;
    let bits = Math.imul(this.state ^ (this.state >>> 15), this.state | 1);
    bits ^= bits + Math.imul(bits ^ (bits >>> 7), bits | 61);
    return least + (((bits ^ (bits >>> 14)) >>> 0) % (most - least + 1));
  }

  /** True in so many of 100 cases. */
  chance(percent) {
    return this.whole(1, 100) <= percent;
  }

  one(list) {
    return list[this.whole(0, list.length - 1)];
  }
}

/** 'We need {count}.' and the words for each key → the text, and the place of each key in it. */
function fill(template, words) {
  let text = '';
  const places = {};
  for (const [, plain, key] of template.matchAll(/([^{}]+)|\{(\w+)\}/g)) {
    if (key) places[key] = [text.length, text.length + words(key).length];
    text += plain ?? words(key);
  }
  return { text, places };
}

/** Where each word of a text stands. */
const wordsOf = (text) => [...text.matchAll(/\S+/g)].map((word) => [word.index, word.index + word[0].length]);

/** An ear that writes no full stop and no capital letter, so the words of the other one are not the same. */
function plainly(template, lang) {
  const open = template.replace(/[.؟?۔!]$/, '');
  return lang === 'en' && !/^(?:I\b|\{)/.test(open) ? open[0].toLowerCase() + open.slice(1) : open;
}

/** The end of a piece of a word: never between a letter and its mark, and never inside a sign of two units. */
function pieceOf(text, [from, to]) {
  let end = from + Math.ceil((to - from) / 2);
  while (end < to && /^[\p{M}\p{Emoji_Modifier}\u200d\udc00-\udfff]/u.test(text.slice(end, end + 2))) end += 1;
  return end;
}

/** One way to hear a fact, as a line in this language says it. */
function readingIn({ value, unit, said }, lang) {
  const here = (thing) => (thing?.en === undefined ? thing : thing[lang]);
  return { value: here(value), ...(unit && { unit: here(unit) }), text: said[lang] };
}

/** Facts with the same answer become clear in one message: the two ends of a range, an amount and how often it is paid. */
const groupOf = ({ key, kind, end }) => (end ? 'range' : kind === 'per' ? 'amount' : key);

/** One line as the recording app holds it. Every message about it is made from here. */
class Line {
  rev = 0;
  phase = 'moving';
  ears = 1;
  /** Whose words are shown, and whether listening again changed them. */
  from = 'ear1';
  corrected = false;
  /** How much of the translation is there: so many units of its text, of which so many stay. */
  made = { units: 0, stable: 0 };
  /** The translation is asked for again after every change; only the answer to the last question counts. */
  asked = 0;

  /**
   * `sentence`: the same words in three languages. `heard`: what ear 1 heard for each fact in it, and what another one
   * heard. The rest is optional: `plain` (ear 1 writes no full stop), `listed` (how the user's own list writes a name),
   * `wrong` (what the translation says for a fact), `invented` (nobody said what the translation says), `untranslated` (no
   * translation ever comes), `kinds` (for a fact that is not in FACTS), the fields `dialect`, `speaker`, `sound` and `echo`
   * of the record, and `on`: what the script does when the line is `settled`, when a fact is `clear` later, and when it
   * becomes a question (`ask`).
   */
  constructor(app, { side, n, start, lang, to, sentence, heard = {}, kinds = {}, plain = false, on = {}, ...more }) {
    Object.assign(this, { app, side, n, start, lang, to, sentence, on, ...more });
    this.id = `${side}-${n}`;
    this.template = plain ? plainly(sentence[lang], lang) : sentence[lang];
    this.facts = keysOf(this.template).map((key) => {
      const { kind, end } = FACTS[key] ?? { kind: kinds[key] };
      const readings = heard[key].map((of, ear) => ({ of, ears: ear === 0 ? 1 : 0 }));
      return { key, kind, end, state: 'held', tries: 0, readings, best: 0, shown: [0], translated: [0] };
    });
    // Where ear 1 wrote "can" for "can't" there is no fact before another ear hears it.
    for (const fact of this.facts) if (fact.readings[0].of.value !== null) this.#find(fact);
    this.ear1 = fill(this.template, (key) => heard[key][0].said[lang]);
  }

  // ------------------------------------------------------------------------------------------------------- its record

  /** The facts somebody heard, in the order of the text. Their numbers say in which order they were found. */
  get found() {
    return this.facts.filter(({ id }) => id);
  }

  #find(fact) {
    fact.id = `${this.id}/f${this.found.length + 1}`;
  }

  get state() {
    if (this.phase === 'moving') return 'moving';
    const worst = WORST_FIRST.find((state) => this.found.some((fact) => fact.state === state));
    return worst ?? (this.phase === 'final' ? 'held' : 'clear');
  }

  /** The whole record, as every message carries it. */
  record() {
    const { id, side, n, rev, state, lang, dialect, speaker, sound, echo, ears, ear2, found, ear1 } = this;
    this.start_ms ??= this.app.clock - (this.app.time - this.start);
    const [translation, places] = this.#translation();
    const head = { id, side, n, rev, state, start_ms: this.start_ms };
    const voice = { lang, dialect, speaker };
    if (this.phase === 'moving') {
      const shown = { text: ear1.text.slice(0, this.units), from: 'ear1', stable: this.stable };
      const facts = found.filter(({ key }) => ear1.places[key][1] <= this.whole).map(({ id: fact, key, kind }) => (
        { id: fact, kind, state: 'held', in_shown: ear1.places[key], in_translation: places[key] }
      ));
      return { ...head, ...voice, ears, shown, translation, facts };
    }
    const words = this.from === 'ear2' ? this.sentence[lang] : this.template;
    const shown = fill(words, (key) => this.listed?.[key]?.text ?? this.#textOf(key, 'shown', lang));
    return {
      ...head, end_ms: this.start_ms + this.end - this.start, ...voice, echo, sound, ears, ear2, heard: { text: ear1.text },
      shown: { text: shown.text, from: this.from, names: this.listed && true, corrected: this.corrected || undefined },
      translation, facts: found.map((fact) => this.#fact(fact, ear1.places, shown.places, places)),
    };
  }

  /** The words of a fact in one of the texts: one reading, or two while the question is open. */
  #textOf(key, where, lang) {
    const { readings, [where]: list } = this.facts.find((fact) => fact.key === key);
    const [one, other] = list.map((i) => readings[i].of.said[lang]);
    return other === undefined ? one : EITHER[lang](one, other);
  }

  /** All of the translation as it is now: its text and the place of each fact. */
  #meaning() {
    return fill(this.sentence[this.to], (key) => this.wrong?.[key]?.said[this.to] ?? this.#textOf(key, 'translated', this.to));
  }

  /**
   * What is there of the translation, and the places in it. In the reader's own language there is none. When its time is
   * over, what is there has to do, and its last word has a mark for each fact that it leaves out.
   */
  #translation() {
    const { to: lang, made: { units, stable } } = this;
    if (lang === this.lang) return [{ lang, text: '', state: this.phase === 'moving' ? 'moving' : 'settled' }, {}];
    const { text: whole, places } = this.#meaning();
    const text = whole.slice(0, units);
    const there = Object.fromEntries(Object.entries(places).filter(([, [, end]]) => end <= units));
    if (units < Infinity && !this.isOver) return [{ lang, text, state: 'moving', stable }, there];
    if (text === '') return [{ lang, text, state: 'settled' }, there];
    const last = wordsOf(text).at(-1);
    const doubt = this.found.filter(({ key }) => this.wrong?.[key] || !there[key]).map(({ key, id }) => ({ at: there[key] ?? last, fact_id: id }));
    if (this.invented) doubt.push({ at: [0, text.length] });
    return [{ lang, text, state: 'settled', ...(doubt.length > 0 && { doubt }) }, there];
  }

  #fact(fact, heard, shown, translation) {
    const { id, key, kind, end, state, tries, readings, best } = fact;
    const { text, ...value } = readingIn(readings[best].of, this.lang);
    const lost = (list) => value.value !== null && list.every((i) => readings[i].of.value === null);
    const texts = { heard: [0], shown: fact.shown, translation: fact.translated };
    const missing = Object.keys(texts).filter((name) => lost(texts[name]));
    const other = end && this.found.find((one) => one.end && one !== fact);
    const per = kind === 'amount' && this.found.find((one) => one.kind === 'per');
    return {
      id, kind, ...value,
      per: per ? per.readings[per.best].of.value : undefined,
      range: other ? { with: other.id, end } : undefined,
      two_meanings: value.value === 'kal' ? ['yesterday', 'tomorrow'] : undefined,
      ref: this.listed?.[key]?.ref,
      state, ears: readings[best].ears, tries,
      in_heard: heard[key], in_shown: shown[key], in_translation: translation[key], missing: missing.length > 0 ? missing : undefined,
      sound: this.#soundOf(heard[key]),
      readings: readings.filter(({ ears }) => ears > 0).map(({ of, ears }) => ({ ...readingIn(of, this.lang), ears })),
      question: state === 'ask' ? this.question(fact) : undefined,
    };
  }

  /** The question to the other side, with its meaning for our user; about our user's own words it is for him. */
  question({ readings, shown }) {
    const text = (lang) => QUESTION[lang](...shown.map((i) => readings[i].of.said[lang]));
    const { lang, to } = this;
    return { lang, text: text(lang), ...(this.side !== 'me' && to !== lang && { meaning: { lang: to, text: text(to) } }) };
  }

  /** When the words at this place were spoken. */
  #soundOf([from, to]) {
    const spoken = this.spoken.filter((_, i) => this.places[i][1] > from && this.places[i][0] < to);
    return [spoken[0][0], spoken.at(-1)[1]].map((time) => time - this.start + this.start_ms);
  }

  /** Where a card or a sentence comes from. */
  why(fact) {
    return { line_id: this.id, fact_id: fact?.id };
  }

  /** The line as a proof. */
  proof(fact) {
    const { start_ms, end_ms, shown } = this.record();
    return { kind: 'this_call', ...this.why(fact), start_ms, end_ms, said_by: this.side, quote: shown.text, quote_lang: this.lang };
  }

  #send(type, more) {
    this.rev += 1;
    this.app.send(type, { line: this.record(), ...more });
  }

  /** Nobody said this. What stands on the line goes first. */
  takeBack(reason) {
    this.app.withdraw(this);
    this.app.send('line.gone', { line_id: this.id, reason });
  }

  // --------------------------------------------------------------------------------------------- while it is spoken

  /**
   * Plans the words and the end of the line. `fast`: several words a second, and a message every tenth of a second.
   * `gone`: the line is taken back for this reason before it ends.
   */
  speak({ fast = false, gone } = {}) {
    const { app } = this;
    this.places = wordsOf(this.ear1.text);
    let time = this.start;
    this.spoken = this.places.map(([from, to]) => {
      const begin = time;
      time += fast ? 70 + 16 * (to - from) : 150 + 45 * (to - from) + app.random.whole(0, 80);
      return [begin, time];
    });
    this.end = time + 40;

    let last = this.start;
    const say = (at, count, part) => {
      last = at;
      app.at(at, () => this.#say(at, count, part));
    };
    if (fast) {
      for (let at = this.start + 260; at < this.end; at += 100) say(at, this.spoken.filter(([, end]) => end <= at - 160).length, true);
    } else {
      // The last word comes with line.final.
      for (const [i, [, end]] of this.spoken.slice(0, -1).entries()) {
        say(Math.max(last + 110, end + app.random.whole(140, 300)), i + 1, app.random.chance(30));
      }
    }

    this.finalAt = Math.max(last + 40, this.end + app.random.whole(170, 360));
    app.at(this.finalAt, () => {
      if (gone) return this.takeBack(gone);
      this.phase = 'final';
      return this.#send('line.final');
    });
    return this;
  }

  /** The first `count` words are there, and with `part` a piece of the next one. */
  #say(at, count, part) {
    const { places, spoken } = this;
    this.whole = places[count - 1]?.[1] ?? 0;
    this.units = part && places[count] ? pieceOf(this.ear1.text, places[count]) : this.whole;
    const stay = Math.min(count, spoken.filter(([, end]) => end < at - 700).length);
    this.stable = places[stay - 1]?.[1] ?? 0;
    // The translation comes two words behind. Its last two words may still change, and so may a number that does not fit.
    if (this.to !== this.lang && !this.untranslated) {
      const { text, places: stand } = this.#meaning();
      const meaning = wordsOf(text);
      const upTo = (words) => meaning[Math.min(words, meaning.length - 1) - 1]?.[1] ?? 0;
      const wrongFrom = Object.keys(this.wrong ?? {}).map((key) => stand[key][0]);
      const [units, stable] = [Math.max(this.made.units, upTo(count - 2)), Math.max(this.made.stable, upTo(count - 4))];
      this.made = { units, stable: Math.min(stable, ...wrongFrom) };
    }
    this.#send('line.words');
  }

  // ---------------------------------------------------------------------------------------------- after it has ended

  /**
   * Plans line.settled and what follows. `ways` says for each fact what happens to it: `sure` (both ears agree), `again`
   * (ear 1 was wrong and listening again finds it), `first` (ear 1 was right after all) or `open` (nobody can tell).
   * `ear2` is `late` when it answers after line.settled, `never` when it does not come at all, and `cannot` when nobody can
   * hear the line again: then the facts in `enough` are clear with one ear, and nothing waits for the others.
   */
  settle({ ways = {}, ear2 = 'in time', enough = [], after, translated } = {}) {
    const { app } = this;
    const { random } = app;
    const differ = this.facts.filter(({ key }) => (ways[key] ?? 'sure') !== 'sure');
    this.settledAt = this.finalAt + (after ?? random.whole(180, 620));
    this.#askTranslation(Math.max(this.end + (translated ?? random.whole(900, 1900)), this.finalAt + 30));
    app.at(this.end + 2000, () => this.made.units > 0 && this.#endTranslation());
    app.at(this.end + 6000, () => this.#endTranslation());
    app.at(this.settledAt, () => {
      this.phase = 'settled';
      if (this.ready) this.#translate();
      if (ear2 === 'in time') {
        for (const fact of this.facts) {
          this.#hear(fact, differ.includes(fact) ? 1 : 0);
          fact.state = !differ.includes(fact) ? 'clear' : fact.kind === 'word' ? 'held' : 'checking';
        }
        if (differ.length === 0 && !this.listed && this.template !== this.sentence[this.lang]) this.from = 'ear2';
        this.#answers(differ.length === 0 && this.from === 'ear1');
      }
      if (ear2 === 'cannot') for (const fact of this.facts) fact.state = enough.includes(fact.key) ? 'clear' : 'not_checked';
      this.#send('line.settled', { changed: this.from === 'ear2' });
      if (ear2 === 'in time') for (const fact of differ) this.#check(fact, ways[fact.key]);
      if (ear2 === 'late') app.in(random.whole(1200, 2900), () => this.#answersLate(differ, ways));
      if (ear2 === 'never') app.in(random.whole(4300, 5200), () => this.found.forEach((fact) => this.#leave(fact)));
      this.on.settled?.(this);
    });
    return this;
  }

  #answers(agrees) {
    this.ears = 2;
    this.ear2 ??= { ms: this.app.time - this.end, agrees };
  }

  /** What ear 2 heard too is clear, and about the rest it opens a doubt. */
  #answersLate(differ, ways) {
    this.#answers(differ.length === 0);
    const same = this.found.filter((fact) => !differ.includes(fact));
    for (const facts of Object.values(Object.groupBy(same, groupOf))) {
      for (const fact of facts) {
        this.#hear(fact, 0);
        fact.state = 'clear';
      }
      this.clear(facts[0], 0, 'ear2');
    }
    for (const fact of differ) this.doubt(fact, ways[fact.key]);
  }

  /** One more ear says this reading. A "not" that one ear heard is the better reading, also when another has none. */
  #hear(fact, i) {
    const { readings, best } = fact;
    readings[i].ears += 1;
    if (readings[best].of.value === null && readings[i].of.value !== null) fact.best = i;
    if (i > 0 && !fact.id) this.#find(fact);
  }

  /** An ear that comes late hears another value. Until 6 s after the line it opens a doubt, also about what was clear. */
  doubt(fact, way) {
    this.#hear(fact, 1);
    this.#check(fact, way);
  }

  /** Two ears differ. An ordinary word has a quiet check that nobody sees, everything else is heard again at once. */
  #check(fact, way) {
    if (fact.kind !== 'word') return this.listenAgain(fact, way);
    return this.app.in(this.app.random.whole(1200, 2400), () => {
      if (way === 'open') return this.#stay(fact);
      const right = way === 'again' ? 1 : 0;
      this.#hear(fact, right);
      return this.clear(fact, right, 'listen_again');
    });
  }

  /**
   * Up to three tries on the sound of a fact, each by another engine; the last one decides. `way` as in `settle`, or
   * `nothing` when no engine hears more than before. When our user wants it, every message about it names his command.
   */
  listenAgain(fact, way, { by = 'ears', tries = way === 'open' ? 3 : this.app.random.whole(1, 3) } = {}) {
    const { app } = this;
    const right = way === 'again' ? 1 : 0;
    fact.command_id = by === 'user' ? app.command() : undefined;
    const start = (n) => {
      app.withdraw(this, fact);
      Object.assign(fact, { state: 'checking', tries: n });
      this.#news('fact.checking', fact, { by });
      app.in(app.random.whole(420, 900), () => {
        // With an open one the first try says this, the second says that, and the third hears nothing.
        if (way === 'open' && n < 3) this.#hear(fact, n - 1);
        if (n < tries) return start(n + 1);
        if (way === 'open') return this.#stay(fact);
        if (way === 'nothing') return this.#leave(fact);
        this.#hear(fact, right);
        return this.clear(fact, right, 'listen_again');
      });
    };
    start(1);
  }

  /** The fact is clear: reading `right` is what was said. When its words change, the translation has to say the new ones. */
  clear(fact, right, by) {
    this.app.withdraw(this, fact);
    const moved = fact.shown.join() !== String(right);
    Object.assign(fact, { state: 'clear', best: right, shown: [right] });
    if (right > 0) this.corrected = true;
    if (moved) this.#translateAgain(fact);
    this.#news('fact.clear', fact, { changed: right > 0, by });
    this.on.clear?.(this, fact);
  }

  /** Nobody can tell: a question with both readings, or for an ordinary word only a mark. */
  #stay(fact) {
    if (fact.kind === 'word') {
      fact.state = 'unsure';
      return this.#news('fact.unsure', fact);
    }
    Object.assign(fact, { state: 'ask', shown: [0, 1] });
    this.#translateAgain(fact);
    this.#news('fact.ask', fact);
    return this.on.ask?.(this, fact);
  }

  /** Nobody else heard it, or not in time. */
  #leave(fact) {
    fact.state = 'not_checked';
    this.#news('fact.not_checked', fact);
  }

  /** News about one fact. While our user waits for it, it names his command. */
  #news(type, fact, more) {
    this.#send(type, { fact_id: fact.id, ...more, command_id: fact.command_id });
    if (fact.state !== 'checking') fact.command_id = undefined;
  }

  // ------------------------------------------------------------------------------------------------ its translation

  #askTranslation(at) {
    this.asked += 1;
    const question = this.asked;
    const comes = () => {
      if (question !== this.asked || this.to === this.lang || this.untranslated) return;
      if (this.app.away) this.app.waiting.push(comes);
      else if (this.phase !== 'settled') this.ready = true;
      else {
        this.#translate();
        this.#send('line.translation');
      }
    };
    this.app.at(at, comes);
  }

  /** The time of the first translation is over. A whole one that still comes takes the place of what is there. */
  #endTranslation() {
    if (this.to === this.lang || this.asked > 1 || this.isOver) return;
    this.isOver = true;
    this.#send('line.translation');
  }

  /** The translation of the words as they are now is there. */
  #translate() {
    this.asked += 1;
    this.made = { units: Infinity };
    for (const fact of this.facts) fact.translated = fact.shown;
  }

  /** The new translation comes with the changed fact, or a little later; until then only what stands before it stays. */
  #translateAgain(fact) {
    if (this.to === this.lang) return;
    if (this.app.random.chance(70)) return void this.#translate();
    const [{ text, stable = text.length }, places] = this.#translation();
    this.isOver = false;
    this.made = { units: text.length, stable: Math.min(stable, places[fact.key]?.[0] ?? text.length) };
    this.#askTranslation(this.app.time + this.app.random.whole(700, 2600));
  }
}

/** The recording app of a made call: its two clocks, its plan, and what is open on the screen. */
export class App {
  #rows = [];
  #plan = [];
  #planned = 0;
  /** The steady clock. While the recording stands still, since `stopped`, it runs on; `waited` is the sum of that. */
  time = 0;
  waited = 0;
  stopped = null;
  #last = 0;
  #count = { me: 0, them: 0, both: 0, card: 0, say: 0, command: 0 };
  /** While the connection is lost, translations wait here. */
  away = false;
  waiting = [];
  card = null;
  sentence = null;
  /** The answers of this call that are still right: the side panel shows them, also when the strip shows something else. */
  answers = [];
  deal = { state: 'none', items: [] };

  constructor(name, title, seed, state) {
    this.random = new Random(seed);
    this.id = `c_${name.replaceAll('-', '_')}_${seed}`;
    this.about = { name, title };
    this.state = { contract: VERSION, state: 'before', captions: 'on', checks: 'on', wall: MORNING, level: 'needed', ...state };
  }

  /** Where the recording is. */
  get clock() {
    return (this.stopped ?? this.time) - this.waited;
  }

  /** The time of day. */
  get wall() {
    return later(MORNING, this.time);
  }

  /** Does something at this moment of the steady clock; what was planned first for one moment comes first. */
  at(time, todo) {
    this.#planned += 1;
    this.#plan.push({ time, order: this.#planned, todo });
  }

  in(ms, todo) {
    this.at(this.time + ms, todo);
  }

  /**
   * Plays a script and gives the bytes of the saved call. The script is a generator: it does something, and each `yield`
   * says at which moment of the steady clock it wants to go on.
   */
  run(script) {
    const goOn = () => {
      const { value, done } = script.next();
      if (!done) this.at(value, goOn);
    };
    this.at(0, goOn);
    while (this.#plan.length > 0) {
      const next = this.#plan.reduce((a, b) => (b.time < a.time || (b.time === a.time && b.order < a.order) ? b : a));
      this.#plan.splice(this.#plan.indexOf(next), 1);
      this.time = Math.max(this.time, next.time);
      next.todo();
    }
    const sides = Object.fromEntries(Object.entries(this.state.sides).map(([side, { lang }]) => [side, { lang }]));
    const header = { madad_call: VERSION, ...this.about, duration_ms: this.clock, sides, invented: true };
    return Buffer.from([JSON.stringify(header), ...this.#rows, ''].join('\n'));
  }

  send(type, data) {
    const wait_ms = this.stopped === null ? 0 : this.time - Math.max(this.#last, this.stopped);
    const message = { v: 1, seq: this.#rows.length + 1, wait_ms: wait_ms || undefined, type, call: this.id, at_ms: this.clock, data };
    this.#rows.push(JSON.stringify(message));
    this.#last = this.time;
  }

  /** A new line of this side, with everything Line wants to know. */
  line({ side, ...more }) {
    const { me, them } = this.state.sides;
    const [speaker, reader] = side === 'me' ? [me, them] : [them, me];
    this.#count[side] += 1;
    return new Line(this, { side, n: this.#count[side], start: this.time, lang: speaker.lang, to: reader.lang, ...more });
  }

  // ----------------------------------------------------------------------------------------------- the state of the call

  /** call.state with these changes. The recording stands still while the call is paused, and after it. */
  change(more) {
    this.state = { ...this.state, ...more, wall: this.wall };
    this.send('call.state', this.state);
    if (['paused', 'after'].includes(this.state.state)) this.stopped ??= this.time;
    else if (this.stopped !== null && this.state.state === 'live') {
      this.waited += this.time - this.stopped;
      this.stopped = null;
    }
  }

  pause(ms) {
    this.change({ state: 'paused' });
    this.in(ms, () => this.change({ state: 'live' }));
  }

  /** The connection is lost for so long. */
  lose(ms) {
    this.away = true;
    this.change({ captions: 'reconnecting', checks: 'paused', message_key: 'call.reconnecting' });
    this.in(ms, () => {
      this.away = false;
      this.change({ captions: 'on', checks: 'on', message_key: undefined });
      for (const comes of this.waiting.splice(0)) this.in(this.random.whole(200, 600), comes);
    });
  }

  /** The file of another person: everything that was made from the old one goes first. */
  pick(file_id, pack) {
    this.close('file_changed');
    this.unsay('file_changed');
    this.#takeBack('file_changed', (one) => one.file_id === this.state.file_id);
    this.agree('none', []);
    this.change({ file_id, pack });
  }

  /** The recording ends, what is still open gets a moment, and then the call is over. */
  finish() {
    this.change({ state: 'after' });
    this.in(12_000, () => {
      this.close('call_ended');
      this.unsay('call_ended');
      this.change({ state: 'ended' });
    });
  }

  // ----------------------------------------------------------------------------------- the card, the sentence, the deal

  /** What a card, a sentence or the deal says about the file it was made from. */
  get file() {
    const { file_id } = this.state;
    return { file_id };
  }

  /** A new card, whose id it gives. The one before it goes first. */
  show(card) {
    this.close('replaced');
    this.#count.card += 1;
    this.card = { id: `card-${this.#count.card}`, ...card, since_ms: this.clock };
    this.send('check.card', { card: this.card });
    return this.card.id;
  }

  /** The same card again, with something else in its `vars`. */
  showAgain(vars) {
    this.card = { ...this.card, vars: { ...this.card.vars, ...vars } };
    this.send('check.card', { card: this.card });
  }

  close(reason) {
    if (this.card) this.send('check.gone', { card_id: this.card.id, reason });
    this.card = null;
  }

  /** Our user wants something: the id of his command, for the answer. */
  command() {
    this.#count.command += 1;
    return `k-${this.#count.command}`;
  }

  say(sentence) {
    this.#count.say += 1;
    this.sentence = { id: `say-${this.#count.say}`, ...sentence };
    if (sentence.purpose === 'answer') this.answers.push(this.sentence);
    this.send('say.text', this.sentence);
  }

  unsay(reason) {
    if (this.sentence) this.send('say.gone', { id: this.sentence.id, reason });
    if (['fact_changed', 'line_gone', 'file_changed'].includes(reason)) this.answers = this.answers.filter((one) => one !== this.sentence);
    this.sentence = null;
  }

  /** The answers that are not right any more. The one in the strip has gone already. */
  #takeBack(reason, isWrong) {
    for (const { id } of this.answers.filter(isWrong)) this.send('say.gone', { id, reason });
    this.answers = this.answers.filter((one) => !isWrong(one));
  }

  agree(state, items, more) {
    this.deal = { state, ...more, ...this.file, items };
    this.send('agreed.changed', this.deal);
  }

  /** Before a fact changes, or without one the whole line goes, everything that stands on it goes. */
  withdraw({ id }, fact) {
    const stands = (list = []) => list.some(({ line_id, fact_id }) => line_id === id && (!fact || !fact_id || fact_id === fact.id));
    const reason = fact ? 'fact_changed' : 'line_gone';
    if (this.card && stands([this.card.why, ...(this.card.proof ?? [])])) this.close(reason);
    if (this.sentence && stands([this.sentence.why, ...(this.sentence.points ?? [])])) this.unsay(reason);
    this.#takeBack(reason, ({ why }) => stands([why]));
    const { items } = this.deal;
    if (items.some(({ offer }) => stands(offer?.proof))) {
      this.agree('draft', items.map(({ offer, ...item }) => (stands(offer?.proof) ? item : { ...item, offer })));
    }
  }
}
