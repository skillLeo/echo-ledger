// What a reader of a call knows (docs/MADAD_CONTRACT.md, section 3), and what a late reader gets (section 8).

/** The messages that carry a whole line. */
export const LINE_TYPES = new Set(
  ['line.words', 'line.final', 'line.settled', 'line.translation', 'fact.checking', 'fact.clear', 'fact.ask', 'fact.unsure', 'fact.not_checked'],
);
/** A late reader gets the messages again when the app still has them, about the last two minutes. */
const KEPT_MS = 120_000;
/** The largest message. */
const LARGEST = 64 * 1024;

/**
 * Follows a call message by message. It keeps the newest record of each line and no messages, so its memory stays flat
 * however long the call is.
 */
export class Reader {
  /** The seq and the time of the newest message in it. */
  last = 0;
  at_ms = 0;
  call = null;
  state = null;
  agreed = { state: 'none', items: [] };
  card = null;
  sentence = null;
  lines = new Map();
  /** The lines that were in the parts of a snapshot so far. */
  #inParts = new Set();

  /**
   * Takes one message and says what became of it: `taken`; a `repeat`; `missing` when something was lost before it (then
   * nothing is taken: the reader asks from `last + 1`); or `skipped` when it does not know the type or cannot read it.
   */
  take({ seq, type, call, at_ms, data }) {
    if (call !== this.call) Object.assign(this, new Reader(), { call });
    if (type === 'call.snapshot') return this.#replace(seq, at_ms, data);
    if (seq <= this.last) return 'repeat';
    if (seq > this.last + 1) return 'missing';
    [this.last, this.at_ms] = [seq, at_ms];
    if (LINE_TYPES.has(type)) {
      const { id, rev } = data.line ?? {};
      if (!id) return 'skipped';
      if (!(this.lines.get(id)?.rev >= rev)) this.lines.set(id, data.line);
    } else if (type === 'line.gone') this.lines.delete(data.line_id);
    else if (type === 'call.state') this.state = data;
    else if (type === 'agreed.changed') this.agreed = data;
    else if (type === 'check.card') this.card = data.card;
    else if (type === 'say.text') this.sentence = data;
    else if (type === 'check.gone') this.card = this.card?.id === data.card_id ? null : this.card;
    else if (type === 'say.gone') this.sentence = this.sentence?.id === data.id ? null : this.sentence;
    else return 'skipped';
    return 'taken';
  }

  /** A part of a snapshot. Old lines stay until the last part is there; then those that were in no part go. */
  #replace(seq, at_ms, { part, last, older, call, agreed, card = null, say = null, lines }) {
    if (part === 1) {
      Object.assign(this, { last: seq, at_ms, state: call, agreed, card, sentence: say });
      this.#inParts = new Set();
    }
    for (const line of lines) {
      this.lines.set(line.id, line);
      this.#inParts.add(line.id);
    }
    if (last && older === 0) for (const id of this.lines.keys()) if (!this.#inParts.has(id)) this.lines.delete(id);
    return 'taken';
  }

  /** Both sides in the order they spoke. Two lines that start together stand in the order of their ids. */
  inOrder() {
    return [...this.lines.values()].sort((a, b) => a.start_ms - b.start_ms || a.side.localeCompare(b.side) || a.n - b.n);
  }

  /** All it knows as text, with each line on a row of its own, so two of them are easy to compare. */
  toString() {
    const { last: seq, state: call, agreed, card, sentence: say } = this;
    const head = Object.entries({ seq, call, agreed, card, say }).map(([name, value]) => `${JSON.stringify(name)}: ${JSON.stringify(value)},\n`);
    return `{\n${head.join('')}"lines": [\n${this.inOrder().map((line) => JSON.stringify(line)).join(',\n')}\n]\n}\n`;
  }
}

/** Every line one of these stands on: the `line_id` of a reason or of a proof, wherever it is. */
function pointedAt(value, found = new Set()) {
  if (typeof value !== 'object' || value === null) return found;
  if (typeof value.line_id === 'string') found.add(value.line_id);
  for (const part of Object.values(value)) pointedAt(part, found);
  return found;
}

/** The time of day `ms` later, with the same offset. */
export function later(wall, ms) {
  const [, sign, hours, minutes] = wall.match(/([+-])(\d\d):(\d\d)$/) ?? [null, '+', '00', '00'];
  const offset = (sign === '-' ? -1 : 1) * (Number(hours) * 60 + Number(minutes)) * 60_000;
  const local = new Date(Date.parse(wall) + ms + offset).toISOString();
  return local.replace(/(?:\.000)?Z$/, '') + wall.match(/(?:Z|[+-]\d\d:\d\d)$/)[0];
}

/**
 * The messages that say all a reader knows, in parts of at most 64 KiB: first the open card, the sentence and the deal
 * with the lines they stand on, then line after line, the newest first. `most`: at most so many of the newest lines.
 * `waited`: the time since the last call.state, because `wall` is the time of day at the moment of the snapshot.
 */
export function snapshot(reader, { most = Infinity, waited = 0 } = {}) {
  const { last: seq, at_ms, call: id, state, agreed, card, sentence: say } = reader;
  const call = { ...state, wall: later(state.wall, waited) };
  const newest = reader.inOrder().reverse();
  const place = new Map(newest.map((line, i) => [line, i]));
  const pointed = pointedAt([card, say, agreed]);
  const lines = newest.filter((line, i) => i < most || pointed.has(line.id));
  const older = newest.length - lines.length;
  const message = (data) => ({ v: 1, seq, type: 'call.snapshot', call: id, at_ms, data });

  const parts = [];
  let part;
  let room;
  const open = () => {
    const first = parts.length === 0 && { call, agreed, ...(card && { card }), ...(say && { say }) };
    part = { part: parts.length + 1, last: false, older, ...first, lines: [] };
    room = LARGEST - Buffer.byteLength(JSON.stringify(message(part)));
    parts.push(part);
  };
  open();
  for (const line of [...lines.filter(({ id: line }) => pointed.has(line)), ...lines.filter(({ id: line }) => !pointed.has(line))]) {
    const size = Buffer.byteLength(JSON.stringify(line)) + 1;
    if (size > room) open();
    part.lines.push(line);
    room -= size;
  }
  part.last = true;
  for (const one of parts) {
    if (!one.last) delete one.older;
    one.lines.sort((a, b) => place.get(a) - place.get(b));
  }
  return parts.map(message);
}

/** The messages of a saved call as they go out: { seq, at, text }. `at` is their moment: at_ms and all the waiting so far. */
export function readCall(bytes) {
  let waited = 0;
  const messages = [];
  Buffer.from(bytes).toString().split(/\r?\n/).forEach((row, i) => {
    if (row === '') return;
    let value;
    try {
      value = JSON.parse(row);
    } catch {
      throw new SyntaxError(`row ${i + 1} is not JSON`);
    }
    if ('madad_call' in value) return;
    const { wait_ms, ...message } = value;
    waited += wait_ms ?? 0;
    messages.push({ seq: message.seq, at: message.at_ms + waited, text: wait_ms === undefined ? row : JSON.stringify(message) });
  });
  return messages;
}

/**
 * What one reader gets, as { id, at, text }. `now` is the seq of the message the call sends next. A reader that says from
 * which message on it wants them gets them all again, when the app still has them; any other gets a snapshot first.
 */
export function answer(messages, { now = 1, from, lines = Infinity } = {}) {
  const first = (seq) => messages.findIndex((message) => message.seq >= seq);
  const next = first(Math.max(now, from ?? now));
  if (next < 0) return [];
  const start = from === undefined ? next : first(from);
  const to = ({ seq, at, text }) => ({ id: seq, at: Math.max(at, messages[next].at), text });
  if (next === 0 || (from !== undefined && messages[next].at - messages[start].at <= KEPT_MS)) return messages.slice(start).map(to);

  const reader = new Reader();
  let wallAt;
  for (const { at, text } of messages.slice(0, next)) {
    const message = JSON.parse(text);
    if (message.type === 'call.state') wallAt = at;
    reader.take(message);
  }
  const parts = snapshot(reader, { most: lines, waited: messages[next - 1].at - wallAt });
  // Only the last part has an id: a reader that loses the connection before it asks for all of them again.
  return [...parts.map((part, i) => ({ id: parts[i + 1] ? undefined : part.seq, at: messages[next].at, text: JSON.stringify(part) })), ...messages.slice(next).map(to)];
}
