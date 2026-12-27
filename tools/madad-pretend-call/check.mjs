// Checks a saved call against docs/MADAD_CONTRACT.md: every row against the schema, and what a schema cannot see: the
// order, the clock, the time limits, the places in every text, and that nothing is used before it is settled and clear.
//
// A mistake is { line, rule, text }: the row of the file, one of RULES, and what is wrong there. A note is something the
// contract allows and somebody should know. Neither ever holds what people said, only ids, states, counts and times.

import { isUtf8 } from 'node:buffer';
import { readFileSync } from 'node:fs';
import { isDeepStrictEqual } from 'node:util';
import { Cards } from './cards.mjs';
import { checkRecord, checkStep } from './line.mjs';
import { checker } from './schema.mjs';
import { later, LINE_TYPES } from './state.mjs';

const SCHEMA = JSON.parse(readFileSync(new URL('../../docs/madad-contract.schema.json', import.meta.url), 'utf8'));
const [asHeader, asEnvelope, asRow] = ['header', 'envelope', 'row'].map((name) => checker(SCHEMA, `#/$defs/${name}`));

/** Every rule, with the section of the contract it comes from. */
export const RULES = {
  // the file
  json: 'each row is one JSON object, in UTF-8 without a byte order mark (10)',
  header: 'the first row says what call this is, and the call keeps to it (10)',
  writing: 'letters stand as letters, whole numbers have no decimal point (3)',
  size: 'a message is at most 64 KiB (3)',
  schema: 'a message looks like docs/madad-contract.schema.json says',
  'unknown-field': 'the contract does not name this field; readers ignore it, only --strict refuses it',
  // the call
  seq: 'seq starts at 1 and grows by exactly 1 (3)',
  'call-id': 'every message has the name of the same record (3)',
  clock: 'at_ms never goes down, stands still in a pause and after the recording, and only then a row may wait (2, 10)',
  'call-state': 'a call starts with call.state, goes on in order and ends with the state ended (3, 6.4)',
  wall: 'wall is the time of day at at_ms (6.4)',
  snapshot: 'a saved call holds no snapshot: the player makes it for a late reader (8)',
  // a line
  'line-id': 'a line is <side>-<n>, and n is never used again (4.1)',
  rev: 'rev starts at 1 and grows by 1 with every message about the line (4.1)',
  order: 'line.words, line.final, line.settled once, then the rest; nothing after line.gone (6)',
  'one-moving': 'a side has at most one moving line (6)',
  pace: 'at most 10 line.words a second for each side (6)',
  ends: 'every line that began ends, at the latest 2 s after a break; nothing stays open when the call ends (5, 6)',
  limit: 'settled 1.5 s after the end, held 6.0 s, checking 6.0 s, a new translation 3.0 s, one that never comes 6.0 s after the end, each at most (4.2, 5)',
  times: 'start_ms and end_ms never change and are not in the future; the sound of a fact is inside its line (4)',
  length: 'a line has at most 2,000 units and 18 seconds (6)',
  echo: 'only a line of fewer than 3 words can be an echo (4.1)',
  cut: 'a line that was cut says so from line.final until our user taps a value in it, and only that tap makes a value of it clear (4.1, 5)',
  heard: 'heard never changes after line.final (2)',
  words: 'shown.text changes once at line.settled, and then only the words of a fact in doubt (4.2)',
  changed: 'changed says whether the text, or the value of the fact, is another one (6)',
  stable: 'stable ends after a whole word and never goes down; what is stable stays, and a moving text only grows (4.2)',
  translation: 'a translation is there from the first message; a settled one says every fact or has a doubt there (4.2)',
  'line-state': 'a finished line has the state of its worst fact (5)',
  // a fact
  place: 'a place covers whole words inside its text and is never empty (2)',
  covers: 'a place covers exactly the words that say the fact (4.3)',
  'fact-list': 'facts are numbered in the order they were found, stand in the order of the text and never go away (4.3)',
  readings: 'the value of a fact is one of its readings; no reading stands twice, changes or goes away (4.3)',
  ears: 'ears counts the different engines that heard the value: those of the line, and each other one that listened again; a not, a yes and a name need two (4.3, 5)',
  tries: 'tries counts up one by one, and starts again only when our user asks (4.3)',
  partners: 'the two ends of a range become clear together, an amount not before its per (4.3)',
  'fact-state': 'a fact goes only the ways of section 5, and only with the message about it',
  doubt: 'when two ears hear two values, fact.checking comes first: such a fact is never clear in silence (5, 6)',
  question: 'an open question holds both readings, in shown.text and in the translation (5)',
  'late-doubt': 'later than 6.0 s after the line an ear opens no doubt any more (5)',
  answer: 'a question is answered by the side that said it, with one of the readings, and both ears hear it (5)',
  command: 'what our user wanted heard again names his command in every message of that round, and nothing else about a fact does (7)',
  // cards, sentences and the deal
  'one-card': 'one card at a time: check.gone comes before the next check.card (6.1)',
  say: 'a sentence never changes, and another one has another id; after it has left the strip only an answer that is not right any more is taken back (6.2)',
  missed: '"What did I miss?" has points from lines that ended in the last 60 s, the oldest first, and why names the newest (6.2)',
  used: 'only a settled line and a clear fact is used, and nothing of a line with an open not or yes (2)',
  proof: 'a proof from this call says what the line says (6.1)',
  card: 'what a card says fits the fact it comes from, the deal of its topic and the day that was said (6.1)',
  withdrawn: 'a card, a sentence, an earlier answer and an agreed point go before the fact or line they stand on changes (6)',
  private: 'nothing from a rule of our user stands in a sentence; a saved call has the whole private card (6.1)',
  file: 'cards, sentences, earlier answers and the deal belong to the file of the last call.state (6.1, 6.4)',
  agreed: 'a yes counts only inside a read back, for exactly the values that were read; theirs needs two ears, or our user while ear 2 is off (6.3)',
};

/** Words that come so long after the end of their line were held up by a break: all its times count from then. */
const HELD_UP_MS = 1450;
const LIMIT = { settled: 1500, held: 6000, checking: 6000, translation: 3000, untranslated: 6000, ends: 2000, doubt: 6000, wall: 1000 };
const LARGEST = 64 * 1024;
const WORDS_A_SECOND = 10;
/** What a message with a line needs to have come before it, and what the line is after it. The others come after line.settled. */
const PHASE = { 'line.words': [['new', 'words'], 'words'], 'line.final': [['new', 'words'], 'final'], 'line.settled': [['final'], 'settled'] };
const LATER = [['settled'], 'settled'];
/** Fields that are no secret, so a mistake may show their value. */
const OPEN = new Set(
  ('v seq type call at_ms wait_ms id side n rev state start_ms end_ms lang ears ms from stable conf kind tries by reason check level title_key purpose card_id line_id ' +
    'fact_id command_id contract captions checks checks_why sentences sentences_why looks part last older version madad_call duration_ms invented echo cut tries sound in_heard in_shown in_translation wall agreed_at since_ms').split(' '),
);

/**
 * Checks the bytes of a saved call: { name, messages, errors, notes }. `asleep`: the computer slept `ms` at the place `at_ms` of
 * the recording, which stood still then. The time of day did not, and the call has to say the right one afterwards.
 */
export function checkCall(bytes, { strict = false, asleep } = {}) {
  const check = new Check(strict, asleep);
  const text = Buffer.from(bytes).toString();
  const rows = text.replace(/^\ufeff/, '').split(/\r?\n/);
  if (rows.at(-1) === '') rows.pop();
  if (text.startsWith('\ufeff')) check.refuse('json', 'the file starts with a byte order mark');
  if (!isUtf8(bytes)) {
    check.row = rows.findIndex((row) => row.includes('\ufffd')) + 1;
    check.refuse('json', 'these bytes are not UTF-8');
    return check.result();
  }
  for (const row of rows) check.next(row);
  check.end();
  return check.result();
}

class Check {
  row = 0;
  errors = [];
  notes = [];
  header = null;
  seq = 0;
  at_ms = 0;
  waited = 0;
  waits = [];
  state = null;
  /** line id → { line, phase, final, highest, sure, seq }: only the newest record of each line, and the facts that were clear once. */
  lines = new Map();
  newest = { me: 0, them: 0, both: 0 };
  /** What has to happen soon: name → { until, rule, text }. */
  limits = new Map();
  /** The facts that are heard again: fact id → the command of our user, undefined when the ears began it, null when nobody knows. */
  rounds = new Map();
  /** When something could not be read, the step from the record before it says nothing. */
  unread = 0;
  words = { me: [], them: [], both: [] };
  /** For the notes: how long things took, in ms. */
  took = { settled: [], translation: [], checking: [], card: [], sentence: [], green: [] };
  since = new Map();
  said = new Map();

  constructor(strict, asleep) {
    this.strict = strict;
    this.asleep = asleep;
    this.cards = new Cards(this.lines, (rule, text) => this.refuse(rule, text));
  }

  refuse(rule, text) {
    if (!Object.hasOwn(RULES, rule)) throw new Error(`there is no rule ${rule}`);
    this.errors.push({ line: this.row, rule, text });
  }

  note(text) {
    this.notes.push({ line: this.row, text });
  }

  result() {
    return { name: this.header?.name, messages: this.seq, errors: this.errors, notes: this.notes };
  }

  /** One row of the file. */
  next(row) {
    this.row += 1;
    let value;
    try {
      value = JSON.parse(row);
    } catch {
      this.refuse('json', row.trim() === '' ? 'an empty row' : 'not one whole JSON value');
      if (this.row > 1) this.skip();
      return;
    }
    if (row.includes('\\u') && /(?<!\\)(?:\\\\)*\\u(?!00[01])[0-9a-f]{4}/i.test(row)) this.refuse('writing', 'a letter is written as \\u and four digits');
    if (/\d\.0+(?!\d)|\d[eE]/.test(row.replace(/"(?:[^"\\]|\\.)*"/g, '""'))) this.refuse('writing', 'a whole number has a decimal point or an exponent');
    if (this.row === 1) this.readHeader(value);
    else this.readMessage(value, row);
  }

  readHeader(value) {
    const { errors, unknown } = asHeader(value);
    this.report(errors, unknown, 'header');
    if (errors.length === 0) this.header = value;
  }

  readMessage(message, row) {
    const envelope = asEnvelope(message);
    const { errors, unknown } = envelope.errors.length > 0 ? envelope : asRow(message);
    const { wait_ms = 0, ...sent } = message ?? {};
    const size = Buffer.byteLength('wait_ms' in Object(message) ? JSON.stringify(sent) : row);
    if (size > LARGEST) this.refuse('size', `the message has ${size} bytes, more than ${LARGEST}`);
    this.report(errors, unknown, 'schema');
    if (envelope.errors.length > 0) return this.skip();

    const { seq, call } = message;
    if (seq !== this.seq + 1) this.refuse('seq', `seq ${seq} comes after ${this.seq}`);
    this.seq = seq;
    this.call ??= call;
    if (call !== this.call) this.refuse('call-id', `call ${call} in a file of ${this.call}`);
    this.tick(message.at_ms, wait_ms);
    if (errors.length > 0) this.lose(message);
    else this.take(message);
    return undefined;
  }

  report(errors, unknown, rule) {
    for (const { path, text, value } of errors) this.refuse(rule, `${path || 'the row'} ${text}${value === undefined ? '' : `: ${plain(path, value)}`}`);
    if (this.strict) for (const path of unknown) this.refuse('unknown-field', path);
    else if (unknown.length > 0) this.unknown = (this.unknown ?? 0) + unknown.length;
  }

  /** A row nobody can read counts as received, so its mistake is said once and not again for all that follows. */
  skip() {
    this.seq += 1;
    this.unread = this.seq;
  }

  /** A message that breaks the schema: the same, and nothing is expected any more of the line or the card in it. */
  lose({ seq, type, data }) {
    this.unread = seq;
    this.cards.lose(type, data);
    const id = data?.line?.id;
    if (!this.lines.has(id)) return;
    this.lines.set(id, { ...this.lines.get(id), lost: true });
    for (const name of [...this.limits.keys()]) if (name.startsWith(`${id} `) || name.startsWith(`${id}/`)) this.limits.delete(name);
  }

  /** The two clocks: at_ms is the recording, `now` the steady clock that runs on in a pause. The limits are for `now`. */
  tick(at_ms, wait_ms) {
    const still = ['paused', 'after'].includes(this.state?.state);
    if (at_ms < this.at_ms) this.refuse('clock', `at_ms goes from ${this.at_ms} down to ${at_ms}`);
    else if (still && at_ms > this.at_ms) this.refuse('clock', `at_ms goes from ${this.at_ms} to ${at_ms} while the call is ${this.state.state}`);
    if (this.header && at_ms > this.header.duration_ms) this.refuse('clock', `at_ms ${at_ms} is behind the end of the recording at ${this.header.duration_ms}`);
    if (wait_ms > 0 && !still) this.refuse('clock', `wait_ms ${wait_ms} while the call is ${this.state?.state ?? 'not there'}: the recording clock does not wait then`);
    this.at_ms = Math.max(at_ms, this.at_ms);
    this.waited += wait_ms;
    if (wait_ms > 0) this.waits.push({ at_ms: this.at_ms, ms: wait_ms });
    this.now = this.at_ms + this.waited;
    for (const [name, { until, rule, text }] of this.limits) {
      if (this.now <= until) continue;
      this.refuse(rule, text);
      this.limits.delete(name);
    }
  }

  /** When the recording passed this place, on the steady clock. */
  passed(place) {
    return this.waits.reduce((time, { at_ms, ms }) => (at_ms < place ? time + ms : time), place);
  }

  take({ type, data }) {
    if (type !== 'call.state' && !this.state) {
      this.refuse('call-state', `the first message is a ${type}`);
      this.state = {};
    }
    if (this.state?.state === 'ended') this.refuse('call-state', `a ${type} comes after the end`);
    if (Object.hasOwn(TAKE, type)) TAKE[type](this, data);
    else if (LINE_TYPES.has(type)) this.takeLine(type, data);
    else this.note(`the type ${type} is not known; readers skip it`);
  }

  takeState(data) {
    const old = this.state;
    if (!old && this.header) {
      const { madad_call: version, sides } = this.header;
      if (version !== data.contract) this.refuse('header', `the header says contract ${version}, the call ${data.contract}`);
      for (const side of ['me', 'them']) if (sides[side].lang !== data.sides[side].lang) this.refuse('header', `the header says ${sides[side].lang} for ${side}, the call ${data.sides[side].lang}`);
    }
    if (!old?.state && data.state === 'ended') this.refuse('call-state', 'the call ends with its first message');
    if (old?.state && !NEXT[old.state].includes(data.state)) this.refuse('call-state', `the call goes from ${old.state} to ${data.state}`);
    if (this.wall !== undefined) {
      let off = Date.parse(data.wall) - this.wall - (this.now - this.wallAt);
      // The first time after the sleep, and only once. A program is not stopped at the very millisecond.
      if (this.asleep && this.at_ms >= this.asleep.at_ms - LIMIT.wall && Math.abs(off - this.asleep.ms) <= LIMIT.wall) [off, this.asleep] = [0, undefined];
      if (Math.abs(off) > LIMIT.wall) this.refuse('wall', `wall is ${Math.abs(off)} ms too ${off > 0 ? 'late' : 'early'} for this at_ms`);
    }
    [this.wall, this.wallAt] = [Date.parse(data.wall), this.now];
    this.cards.sides = data.sides;
    this.cards.checks = data.checks;
    this.cards.changeFile(data.file_id);
    this.state = data;
    if (data.captions !== 'on' || ['paused', 'after'].includes(data.state)) {
      for (const { line, phase } of this.lines.values()) {
        if (phase === 'words' && !this.limits.has(`${line.id} ends`)) this.must(`${line.id} ends`, LIMIT.ends, 'ends', `${line.id} is still moving 2 s after a break`);
      }
    }
    if (data.state === 'ended') this.close();
  }

  /** `within` ms from now, or from `start` on the steady clock, `name` has to be done. */
  must(name, within, rule, text, start = this.now) {
    this.limits.set(name, { until: start + within, rule, text });
  }

  takeLine(type, data) {
    const { line } = data;
    const { id, side, n } = line;
    const known = this.lines.get(id);
    const entry = known ?? { phase: 'new', highest: 0, seq: 0, sure: new Set() };
    const [from, phase] = PHASE[type] ?? LATER;
    // After a message nobody could read, the record before this one is not the one it was made from.
    const blind = this.unread > entry.seq;
    if (!known && !blind && line.rev !== 1) this.refuse('rev', `${id} starts with rev ${line.rev}`);
    if (known && !blind && line.rev !== entry.line.rev + 1) this.refuse('rev', `${id} has rev ${line.rev} after ${entry.line.rev}`);
    if (!known) this.begin(line);
    if (!blind && !from.includes(entry.phase)) this.refuse('order', entry.phase === 'new' ? `${id} starts with a ${type}` : `${id}: a ${type} after ${SAID[entry.phase]}`);
    for (const name of ['start_ms', 'end_ms']) if (line[name] > this.at_ms) this.refuse('times', `${id}: ${name} ${line[name]} is in the future, at_ms is ${this.at_ms}`);

    const refuse = (rule, text) => this.refuse(rule, text);
    const before = blind ? undefined : entry.line;
    const unseen = unseenEars(type, data, entry, blind);
    checkRecord(line, refuse, unseen);
    if (!blind) checkStep({ type, data, before, final: entry.final, highest: entry.highest, sure: entry.sure }, refuse);
    if (before && phase === 'settled') this.cards.before(before, changedFacts(before, line), line);
    if (type.startsWith('fact.')) this.names(type, data, before);
    if (type === 'fact.checking') this.lateDoubt(data, before, entry.came ?? 0);
    if (type === 'fact.clear' && data.by === 'answer') this.answered(data);
    if (type === 'line.words') this.pace(side);
    this.time(type, line, before, entry);

    const highest = Math.max(entry.highest, ...line.facts.map((fact) => Number(fact.id.split('/f')[1])));
    const sure = new Set([...entry.sure, ...line.facts.filter(({ state }) => state === 'clear').map((fact) => fact.id)]);
    this.lines.set(id, { line, phase, highest, unseen, sure, came: entry.came, seq: this.seq, final: type === 'line.final' ? line : entry.final });
    this.newest[side] = Math.max(this.newest[side], n);
  }

  /** A new line: its number is a new one, and the line before it has ended. */
  begin({ id, side, n }) {
    if (n <= this.newest[side]) this.refuse('line-id', `${id} is new, and ${side} had line ${this.newest[side]} already`);
    const open = this.lines.get(`${side}-${this.newest[side]}`);
    if (open?.phase === 'words') this.refuse('one-moving', `${id} starts while ${open.line.id} is still moving`);
  }

  /** From the first fact.checking of a round to the message that ends it, all of them name the command that began it, or none does. */
  names(type, { line, fact_id, by, command_id }, before) {
    const [old, now] = [before, line].map((record) => record?.facts.find((fact) => fact.id === fact_id));
    const begins = type === 'fact.checking' && before && (old?.state !== 'checking' || (by === 'user' && now?.tries <= old.tries));
    if (begins) this.rounds.set(fact_id, by === 'user' ? command_id : undefined);
    else if (!before) this.rounds.set(fact_id, null);
    const command = this.rounds.get(fact_id);
    if (command !== null && command_id !== command) {
      this.refuse('command', `${fact_id}: this ${type} names ${command_id ?? 'no command'}, and ${command ?? 'no command'} began the round`);
    }
    for (const { id, state } of line.facts) if (state !== 'checking') this.rounds.delete(id);
  }

  lateDoubt({ line, fact_id, by }, before, came) {
    const old = before?.facts.find((fact) => fact.id === fact_id)?.state;
    const late = this.now - Math.max(this.passed(line.end_ms), came);
    if (by === 'ears' && !['held', 'checking'].includes(old) && late > LIMIT.doubt) this.refuse('late-doubt', `${fact_id} is doubted by the ears ${late} ms after the end of its line`);
  }

  /** An open question is closed by a later line of the same side that says the value, clear and with both ears. */
  answered({ line, fact_id }) {
    const { value } = line.facts.find((fact) => fact.id === fact_id) ?? {};
    const says = (fact) => fact.state === 'clear' && fact.ears >= 2 && isDeepStrictEqual(fact.value, value);
    const said = [...this.lines.values()].reverse().some(({ line: other, phase }) => phase === 'settled' && other.side === line.side && other.n > line.n && !other.echo && other.facts.some(says));
    if (!said) this.refuse('answer', `${fact_id}: no later line of ${line.side} says this value with both ears`);
  }

  pace(side) {
    const times = this.words[side];
    times.push(this.now);
    if (times.length > WORDS_A_SECOND && this.now - times.shift() < 1000) this.refuse('pace', `${side} has more than ${WORDS_A_SECOND} line.words in one second`);
  }

  /** The time limits of section 5: what is open now, and how long the rest took. */
  time(type, line, before, entry) {
    const { id, facts, translation } = line;
    if (type === 'line.words') return;
    if (type === 'line.final') entry.came = this.now >= this.passed(line.end_ms) + HELD_UP_MS ? this.now : 0;
    const end = line.end_ms === undefined ? undefined : Math.max(this.passed(line.end_ms), entry.came ?? 0);
    this.limits.delete(`${id} ends`);
    if (type === 'line.final') {
      this.must(`${id} settled`, LIMIT.settled, 'limit', `${id} is not settled 1.5 s after its end`, end);
      if (translation?.state === 'moving') this.must(`${id} translation`, LIMIT.untranslated, 'limit', `${id}: 6.0 s after its end nobody says whether it has a translation`, end);
    }
    // A piece that went into the number beside it waits for nothing any more.
    for (const { id: fact } of before?.facts ?? []) if (!facts.some((one) => one.id === fact)) this.limits.delete(fact);
    if (type === 'line.settled') {
      this.limits.delete(`${id} settled`);
      this.took.settled.push(this.now - end);
    }
    for (const { id: fact, state } of facts) {
      const old = entry.phase === 'words' ? undefined : before?.facts.find((one) => one.id === fact)?.state;
      if (state === old) continue;
      if (old === 'checking') this.took.checking.push(this.now - this.since.get(fact));
      this.since.set(fact, this.now);
      if (state === 'held' || state === 'checking') this.must(fact, LIMIT[state], 'limit', `${fact} is ${state} for more than 6.0 s`);
      else this.limits.delete(fact);
    }
    if (translation?.state === 'settled') {
      this.limits.delete(`${id} translation`);
      if (before?.translation?.state === 'moving' && ['line.final', 'line.settled', 'line.translation'].includes(type)) {
        const most = entry.final && line.shown.text !== entry.final.shown.text ? 3000 : 2000;
        if (translation.text) this.took.translation.push(this.now - end - most);
      }
    } else if (translation?.text && before && type.startsWith('fact.') && line.shown.text !== before.shown.text) {
      this.must(`${id} translation`, LIMIT.translation, 'limit', `${id}: the translation is not settled 3.0 s after its fact changed`);
    }
  }

  takeGone({ line_id }) {
    const entry = this.lines.get(line_id);
    if (!entry || entry.phase === 'gone') {
      if (this.unread < 1) this.refuse('order', `line.gone names ${line_id}, which is not there`);
      return;
    }
    this.cards.before(entry.line, entry.line.facts, null);
    for (const name of [`${line_id} ends`, `${line_id} settled`, `${line_id} translation`, ...entry.line.facts.map((fact) => fact.id)]) this.limits.delete(name);
    this.lines.set(line_id, { ...entry, line: { ...entry.line, facts: [] }, phase: 'gone', seq: this.seq });
  }

  takeCard({ card }) {
    if (card.since_ms > this.at_ms) this.refuse('times', `card ${card.id}: since_ms ${card.since_ms} is in the future, at_ms is ${this.at_ms}`);
    if (card.id !== this.cards.card?.id) {
      const start = card.check === 9 ? this.agreedAt : this.since.get(card.why?.fact_id);
      const late = this.now - Math.max(start ?? this.now, this.goneAt ?? 0);
      if (card.check === 9) this.took.green.push(late);
      else if (card.check !== 7) this.took.card.push(late);
    }
    this.cards.open(card, later(this.state.wall, this.now - this.wallAt));
  }

  takeSentence(sentence) {
    const { purpose, why: { fact_id } } = sentence;
    const start = this.since.get(fact_id);
    // Only the first sentence for a fact is late or in time. Another one comes when our user wants it.
    if (purpose === 'reply' && start !== undefined && this.said.get(fact_id) !== start) this.took.sentence.push(this.now - Math.max(start, this.goneAt ?? 0));
    this.said.set(fact_id, start);
    this.cards.say(sentence, this.at_ms);
  }

  /** call.state ended: nothing is open any more. */
  close() {
    for (const { line, phase, lost } of this.lines.values()) {
      if (phase === 'gone' || lost) continue;
      if (phase !== 'settled') this.refuse('ends', `${line.id} is not settled when the call ends`);
      for (const { id, state } of phase === 'settled' ? line.facts : []) if (['held', 'checking'].includes(state)) this.refuse('ends', `${id} is ${state} when the call ends`);
      if (phase === 'settled' && line.translation?.state === 'moving') this.refuse('ends', `${line.id}: the translation is still moving when the call ends`);
    }
    if (this.cards.card) this.refuse('ends', `card ${this.cards.card.id} is open when the call ends`);
    if (this.cards.sentence) this.refuse('ends', `sentence ${this.cards.sentence.id} is there when the call ends`);
    this.limits.clear();
  }

  /** After the last row. */
  end() {
    if (this.row < 2) this.refuse('call-state', 'there is no message');
    else if (this.state?.state !== 'ended' && this.unread !== this.seq) this.refuse('call-state', `the last state of the call is ${this.state?.state ?? 'not there'}, not ended`);
    if (this.asleep) this.refuse('wall', `the computer slept for ${this.asleep.ms} ms, and no call.state says the time of day after it`);
    const { settled, translation, checking, card, sentence, green } = this.took;
    const over = (list, ms) => list.filter((time) => time > ms).length;
    this.row = 0;
    if (over(settled, 1200) > settled.length * 0.05) this.note(`${over(settled, 1200)} of ${settled.length} lines settled later than 1.2 s; the goal is 5 of 100`);
    if (over(checking, 2500) > checking.length / 2) this.note(`${over(checking, 2500)} of ${checking.length} doubts took longer than 2.5 s; the goal is half of them`);
    if (over(translation, 0) > 0) this.note(`${over(translation, 0)} of ${translation.length} translations were settled later than 2.0 s, or 3.0 s when a word changed`);
    if (over(card, 300) > 0) this.note(`${over(card, 300)} of ${card.length} cards came later than 0.3 s after their fact was clear`);
    if (over(sentence, 3000) > 0) this.note(`${over(sentence, 3000)} of ${sentence.length} sentences came later than 3.0 s after their fact was clear`);
    if (over(green, 1000) > 0) this.note(`${over(green, 1000)} of ${green.length} green cards came later than 1.0 s after both said yes`);
    if (this.unknown) this.note(`${this.unknown} fields are not in the contract; --strict names them`);
  }
}

const SAID = { words: 'line.words', final: 'line.final', settled: 'line.settled', gone: 'line.gone' };
/** Where the call may go from each state. */
const NEXT = {
  before: ['before', 'live', 'paused', 'after', 'ended'],
  live: ['live', 'paused', 'after', 'ended'],
  paused: ['paused', 'live', 'after', 'ended'],
  after: ['after', 'ended'],
  ended: [],
};
/** The messages that are not about a line. */
const TAKE = {
  'call.state': (check, data) => check.takeState(data),
  'call.snapshot': (check) => check.refuse('snapshot', 'a snapshot has no number of its own'),
  'line.gone': (check, data) => check.takeGone(data),
  'check.card': (check, data) => check.takeCard(data),
  'check.gone': (check, data) => {
    check.goneAt = check.now;
    check.cards.close(data);
  },
  'say.text': (check, data) => check.takeSentence(data),
  'say.gone': (check, data) => check.cards.unsay(data),
  'agreed.changed': (check, data) => {
    if (data.state === 'agreed') check.agreedAt = check.now;
    check.cards.agree(data);
  },
};

/** The facts, as they were, that have another state or value in the next record. */
const changedFacts = (before, line) =>
  before.facts.filter((old) => {
    const now = line.facts.find((fact) => fact.id === old.id);
    return !now || ['state', 'kind', 'value', 'unit', 'per'].some((field) => !isDeepStrictEqual(old[field], now[field]));
  });

/**
 * fact id → how many more engines can have heard it than the ones of its line and its `tries`. The tries start at 1 again
 * when our user wants it heard once more, and a fact that is still held can have its quiet check, which nobody sees. When a
 * message about the line could not be read (`blind`), nobody knows.
 */
function unseenEars(type, { line, fact_id, by }, { line: before, final, unseen = new Map() }, blind) {
  if (blind) return new Map(line.facts.map(({ id }) => [id, Infinity]));
  const [old, now] = [before, line].map((record) => record?.facts.find(({ id }) => id === fact_id));
  if (!old || !now) return unseen;
  const again = type === 'fact.checking' && by === 'user' && now.tries <= old.tries;
  const quiet = old.state === 'held' && ((type === 'fact.clear' && by === 'listen_again') || (type === 'fact.not_checked' && final?.cut));
  return again || quiet ? new Map(unseen).set(fact_id, (unseen.get(fact_id) ?? 0) + (again ? old.tries : 1)) : unseen;
}

/** A value for a mistake: as it is when the field is no secret, otherwise only what kind of value it is. */
function plain(path, value) {
  const field = path.replace(/\[\d+\]$/, '').split('.').at(-1);
  if (OPEN.has(field) && (typeof value !== 'object' || Array.isArray(value))) return JSON.stringify(value).slice(0, 60);
  if (Array.isArray(value)) return `a list of ${value.length}`;
  if (typeof value === 'string') return `a text of ${value.length} units`;
  return value === null ? 'null' : typeof value === 'object' ? 'an object' : `a ${typeof value}`;
}
