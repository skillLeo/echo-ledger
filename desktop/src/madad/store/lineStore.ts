// The lines of one call, kept outside React. Every message is taken as it comes, in the order of its number; the page is
// told at most 12 times a second and only of what changed, so one new word draws one line again.
// The store decides nothing about words. A record replaces the one before it; what the page needs beyond it (a line
// taken back, the colour of the open card, a short moment) stands beside the record, never in it.
import type { Mark } from "../CaptionLine";
import { DOUBTS, doubtOf, type Doubt } from "./doubt";
import type { Agreed, CallEvent, CallState, CheckCard, HiddenCard, LineRecord, Message, Payloads, Say, TextRange } from "./events";
import { createLineList, type LineList } from "./lineList";
import { newWords } from "./newWords";

/** At most so many paints in any second. */
export const PAINTS = 12;
/** So many go one directly behind the other, so a new word is there with the next frame. What is left of the second is shared
 *  out evenly, and nothing stands still for long. */
const AT_ONCE = 6;
/** When the next paint may be, after these of the last second. */
function nextPaint(paints: readonly number[]): number {
  if (paints.length < AT_ONCE) return -Infinity;
  const left = PAINTS - paints.length;
  // Without the division: it can give a hair less than a second. Then one paint too many is counted, and the next is never due.
  if (left <= 0) return paints[0] + 1000;
  const last = paints[paints.length - 1];
  return last + (paints[0] + 1000 - last) / (left + 1);
}
/** What is still missing after this long is asked for again. */
export const ASK_AGAIN_MS = 2000;
/** How long each moment is seen. */
export const MOMENT_MS = { cleared: 1500, corrected: 1200, soft: 150 } as const;

/** What is seen only for a moment. */
export type Moment =
  /** A red fact is clear now. `changed`: with another value than the one that was written first. */
  | { kind: "cleared"; fact_id: string; changed: boolean }
  | { kind: "corrected"; fact_id: string }
  /** Places in the shown text that got better words when the line settled. */
  | { kind: "soft"; at: readonly TextRange[] };

/** A line as the window keeps it: its record and, beside it, what only the painting needs. Never changed in place. */
export interface StoredLine {
  readonly record: LineRecord;
  /** Taken back. It keeps its place until the next new line of its list, so nothing moves twice. */
  readonly gone?: boolean;
  /** Ear 1 never finished it. The first tap takes `cut` out of the record, but every other value in it still needs its own
   *  (docs/MADAD_CONTRACT.md, section 5), so it is remembered here. A window that opens later knows only what the record says. */
  readonly wasCut?: true;
  /** The translation that stood here before a better one said something else, until our user has put it away. */
  readonly was?: string;
  /** By fact: the colour of the open card or of the deal. */
  readonly marks?: Readonly<Record<string, Mark>>;
  readonly moments?: readonly Moment[];
}

/** The call around its lines. */
export interface CallView {
  state?: CallState;
  /** The one open card. */
  card?: CheckCard | HiddenCard;
  say?: Say;
  /** The last sentence that was taken away, and why. The one on the screen may be another by then. */
  sayGone?: Payloads["say.gone"];
  agreed?: Agreed;
  /** Something is still open in a line of the call, however old it is. */
  doubt?: Doubt;
  /** The number of the last whole call taken. It says all there is: what was kept from before, such as earlier answers, is void. */
  whole?: number;
}

/** One column with everybody, or two sides. A line of `both` stands in `them`. */
export type ListName = "all" | "me" | "them";
export const columnOf = ({ side }: LineRecord) => (side === "me" ? "me" : "them");

export interface Clock {
  now(): number;
  later(run: () => void, ms: number): void;
  /** Runs once before the next paint, with the time of that frame. A hidden window has no frames. */
  frame(run: (now: number) => void): void;
}
export const browserClock: Clock = {
  now: () => performance.now(),
  later: (run, ms) => void setTimeout(run, ms),
  frame: (run) => void requestAnimationFrame(run),
};
/** One frame of a 60 Hz screen: a timer hands over to the frames this long before the next paint is due. */
const FRAME_MS = 17;

export interface LineStoreOptions {
  /** Something is missing: send every message from number `from` on, or without a number a snapshot. */
  needsCatchUp?: (from?: number) => void;
  clock?: Clock;
}

/** The states of a fact with a red line. */
export const RED: ReadonlySet<string> = new Set(["checking", "ask", "unsure"]);
/** The colour of a card on the fact it is about. Red is the fact's own look, not a mark. */
const MARK: Record<CheckCard["level"], Mark | undefined> = { amber: "diff", teal: "hint", green: "agreed", red: undefined };
/** Every card of the contract. Another one is not shown, and marks nothing. */
const TITLES: { [Card in CheckCard as Card["check"]]: Card["title_key"][] } = {
  1: ["check.price_changed", "check.deal_changed"],
  2: ["check.changed_in_call"],
  3: ["check.extra_work"],
  4: ["check.day_off"],
  5: ["check.promise"],
  6: ["check.your_rule"],
  7: ["check.not_sure"],
  8: ["check.other_words"],
  9: ["check.both_yes"],
};
function known(card: CallView["card"]) {
  const titles: readonly string[] | undefined = card && TITLES[card.check];
  return titles?.includes(card!.title_key) ? card : undefined;
}

/** A record that can be put in order and painted. */
const readable = ({ rev, start_ms, shown, translation, facts }: LineRecord) =>
  Number.isFinite(rev) && Number.isFinite(start_ms) && typeof shown.text === "string" && (!translation || typeof translation.text === "string") && Array.isArray(facts);

/** What is seen for a moment because of this message, next to the line as it was before. */
function momentsOf(message: CallEvent, before?: LineRecord): Moment[] {
  if (message.type === "line.settled" && message.data.changed && before) {
    const at = newWords(before.shown.text, message.data.line.shown.text);
    return at.length ? [{ kind: "soft", at }] : [];
  }
  if (message.type !== "fact.clear") return [];
  const { fact_id, changed } = message.data;
  const moments: Moment[] = changed ? [{ kind: "corrected", fact_id }] : [];
  if (before?.facts.some((fact) => fact.id === fact_id && RED.has(fact.state))) moments.push({ kind: "cleared", fact_id, changed });
  return moments;
}

export type LineStore = ReturnType<typeof createLineStore>;

export function createLineStore({ needsCatchUp, clock = browserClock }: LineStoreOptions = {}) {
  /** Nobody looks at these lines any more: nothing goes on by itself. The page that had the frames may be gone. */
  let stopped = false;
  const later = (run: () => void, ms: number) => clock.later(() => void (stopped || run()), ms);

  let callId: string | undefined;
  /** The number and the recording's clock of the newest message taken. */
  let last = 0;
  let newest = 0;
  let skipped = 0;
  /** One line has settled: before that no window sends a question (docs/MADAD_CONTRACT.md). */
  let said = false;
  /** Set while a message or the next part of a snapshot is missing. */
  let missing: object | undefined;
  /** A snapshot under way: its number, the part that comes next, and the lines the call has. */
  let snapshot: { seq: number; next: number; seen: Set<string> } | undefined;

  const lines = new Map<string, StoredLine>();
  const starts = new Map<string, number>();
  const startOf = (id: string) => starts.get(id) ?? Infinity;
  const lists = { all: createLineList(startOf), me: createLineList(startOf), them: createLineList(startOf) };
  /** The lines with something open, and what it is. */
  const doubts = new Map<string, Doubt>();
  /** The old translations that our user has seen, by line. The next change of the same line is a new one. */
  const seenWas = new Map<string, string>();
  /** The lines whose change nobody has put away yet, the newest change last. */
  const unseen = new Set<string>();
  /** Lines taken back that still have their place. */
  const gone = new Set<string>();
  let view: CallView = {};
  let marked = new Map<string, Record<string, Mark>>();
  /** Each moment with its line, its message's time, and when it was first painted. */
  const running = new Map<Moment, { id: string; at_ms: number; since?: number }>();

  // What the next paint tells.
  const changed = new Set<string>();
  let viewChanged = false;
  let armed = false;
  /** When the page was painted in the last second. */
  let paints: number[] = [];

  /** By line id, and "call". */
  const listeners = new Map<string, Set<() => void>>();
  const ofLines = new Set<(ids: readonly string[]) => void>();
  const listen = (key: string, run: () => void) => {
    const set = listeners.get(key) ?? new Set();
    listeners.set(key, set.add(run));
    return () => {
      set.delete(run);
      if (!set.size && listeners.get(key) === set) listeners.delete(key);
    };
  };
  const tell = (key: string) => listeners.get(key)?.forEach((run) => run());

  function put(id: string, line: StoredLine) {
    lines.set(id, line);
    changed.add(id);
    const doubt = line.gone ? undefined : doubtOf(line.record);
    if (doubt) doubts.set(id, doubt);
    else doubts.delete(id);
    // A finished line stays "held" until it settles, or a little longer for a quiet check: its message says so then.
    said ||= line.record.state !== "moving" && line.record.state !== "held";
    if (line.was === undefined || line.gone) unseen.delete(id);
    else unseen.add(id);
  }

  /** The record replaces mine when its rev is higher. Says if the line is new here. */
  function take(record: LineRecord, moments: Moment[] = []): boolean {
    const { id, shown } = record;
    snapshot?.seen.add(id);
    if (!readable(record)) throw new TypeError("not a line");
    const mine = lines.get(id);
    if (mine && (mine.gone || record.rev <= mine.record.rev)) return false;
    for (const moment of moments) running.set(moment, { id, at_ms: newest });
    // A moment goes on in the next record, but a place belongs to one exact text.
    const still = mine?.moments?.filter((moment) => moment.kind !== "soft" || shown.text === mine.record.shown.text) ?? [];
    const now = [...still, ...moments];
    const wasCut = mine?.wasCut ?? ("cut" in record ? record.cut : undefined);
    const told = record.translation?.was;
    const was = typeof told === "string" && told !== "" && told !== seenWas.get(id) ? told : undefined;
    // Another change of it is the newest one again.
    if (was !== mine?.was) unseen.delete(id);
    put(id, { record, wasCut, was, marks: marked.get(id), moments: now.length ? now : undefined });
    if (!mine) starts.set(id, record.start_ms);
    return !mine;
  }

  /** New lines, in the order they start, go to their places. */
  function enter(fresh: LineRecord[], older = false) {
    for (const name of ["all", "me", "them"] as const) {
      const here = fresh.filter((line) => name === "all" || columnOf(line) === name);
      lists[name].insert(here.map((line) => line.id), older);
    }
  }

  function forget(ids: ReadonlySet<string>) {
    if (!ids.size) return;
    for (const list of Object.values(lists)) list.remove(ids);
    for (const id of ids) {
      lines.delete(id);
      doubts.delete(id);
      unseen.delete(id);
      seenWas.delete(id);
      gone.delete(id);
      changed.add(id);
    }
  }

  /** The lines taken back leave the lists that this new line goes to. */
  function sweep(line: LineRecord) {
    if (!gone.size) return;
    lists.all.remove(gone);
    forget(new Set([...gone].filter((id) => columnOf(lines.get(id)!.record) === columnOf(line))));
  }

  function around(change: CallView) {
    view = { ...view, ...change };
    viewChanged = true;
    mark();
  }

  /** What is open in any line, told only when it is another one. */
  function weigh() {
    const open = new Set(doubts.values());
    const doubt = DOUBTS.find((one) => open.has(one));
    if (doubt === view.doubt) return;
    view = { ...view, doubt };
    viewChanged = true;
  }

  /** The proof of the deal is green, and the fact the open card is about wears the card's colour. */
  function mark() {
    const next = new Map<string, Record<string, Mark>>();
    const give = (mark?: Mark, line_id?: string, fact_id?: string) => {
      if (mark && line_id && fact_id) next.set(line_id, { ...next.get(line_id), [fact_id]: mark });
    };
    for (const { deal } of view.agreed?.items ?? []) {
      for (const proof of deal?.proof ?? []) if (proof.kind === "this_call") give("agreed", proof.line_id, proof.fact_id);
    }
    if (view.card) give(MARK[view.card.level], view.card.why?.line_id, view.card.why?.fact_id);
    for (const id of new Set([...marked.keys(), ...next.keys()])) {
      const line = lines.get(id);
      const marks = next.get(id);
      if (line && JSON.stringify(line.marks) !== JSON.stringify(marks)) put(id, { ...line, marks });
    }
    marked = next;
  }

  function apply(message: CallEvent) {
    switch (message.type) {
      case "line.words":
      case "line.final":
      case "line.settled":
      case "line.translation":
      case "fact.checking":
      case "fact.clear":
      case "fact.ask":
      case "fact.unsure":
      case "fact.not_checked": {
        const { line } = message.data;
        const isNew = take(line, momentsOf(message, lines.get(line.id)?.record));
        said ||= message.type === "line.settled";
        if (!isNew) return;
        sweep(line);
        return enter([line]);
      }
      case "line.gone": {
        const id = message.data.line_id;
        const line = lines.get(id);
        if (!line) return;
        gone.add(id);
        return put(id, { ...line, gone: true });
      }
      case "check.card":
        return around({ card: known(message.data.card) });
      case "check.gone":
        return view.card?.id === message.data.card_id ? around({ card: undefined }) : undefined;
      case "say.text":
        return around({ say: message.data });
      case "say.gone":
        return around({ say: view.say?.id === message.data.id ? undefined : view.say, sayGone: message.data });
      case "agreed.changed":
        return around({ agreed: message.data });
      case "call.state":
        return around({ state: message.data });
    }
  }

  /** A message that cannot be read is skipped and counted. It never stops the call. */
  function read(how: () => void) {
    try {
      how();
    } catch {
      skipped += 1;
    }
  }

  /** One part of the whole call. The lines I have stay in the page until the last part has said which ones there are. */
  function takePart({ seq, at_ms, data }: Message<"call.snapshot">) {
    const { part, lines: sent, call: state, agreed, card, say } = data;
    if (part === 1) {
      last = seq;
      newest = at_ms;
      snapshot = { seq, next: 1, seen: new Set() };
      around({ state, agreed, card: known(card), say, sayGone: undefined, whole: seq });
    }
    // Not the part that is missing, or one of another snapshot, whose first parts were lost.
    if (part !== snapshot?.next || seq !== snapshot.seq) {
      if (!missing) ask();
      return;
    }
    snapshot.next += 1;
    const fresh: LineRecord[] = [];
    // The newest line comes first. Turned round, lines that start together stand as they came.
    for (const line of [...sent].reverse()) {
      read(() => {
        if (take(line)) fresh.push(line);
      });
    }
    enter(fresh.sort((a, b) => a.start_ms - b.start_ms), true);
    if (!data.last) return expectMore();
    const { seen } = snapshot;
    snapshot = missing = undefined;
    if (data.older === 0) forget(new Set([...lines.keys()].filter((id) => !seen.has(id))));
  }

  const askFrom = () => (snapshot ? undefined : last + 1);

  /** What does not come within 2 s is asked for again. */
  function expectMore() {
    const mine = (missing = {});
    later(() => missing === mine && ask(), ASK_AGAIN_MS);
  }
  function ask() {
    expectMore();
    needsCatchUp?.(askFrom());
  }

  function startEmpty(call: string) {
    forget(new Set(lines.keys()));
    for (const list of Object.values(lists)) list.forgetHeights();
    starts.clear();
    running.clear();
    callId = call;
    last = newest = skipped = 0;
    said = false;
    missing = snapshot = undefined;
    around({ state: undefined, card: undefined, say: undefined, sayGone: undefined, agreed: undefined, whole: undefined });
  }

  /** Ends the moments that were seen long enough. One that was over before it could be painted is never seen: a window
      that catches up shows no old "Clear". */
  function fade(now: number) {
    let next = Infinity;
    for (const [moment, run] of running) {
      const ms = MOMENT_MS[moment.kind];
      run.since ??= newest - run.at_ms < ms ? now : -Infinity;
      const left = run.since + ms - now;
      const line = lines.get(run.id);
      const seen = line?.moments?.includes(moment);
      if (seen && left > 0) {
        next = Math.min(next, left);
        continue;
      }
      running.delete(moment);
      if (!seen) continue;
      const moments = line!.moments!.filter((other) => other !== moment);
      put(run.id, { ...line!, moments: moments.length ? moments : undefined });
    }
    if (next < Infinity) later(arm, next);
  }

  function paint(now: number) {
    armed = false;
    fade(now);
    if (!changed.size && !viewChanged) return;
    paints = [...paints.filter((at) => at + 1000 > now), now];
    const told = [...changed];
    const tellCall = viewChanged;
    changed.clear();
    viewChanged = false;
    told.forEach(tell);
    for (const list of Object.values(lists)) list.tell();
    if (tellCall) tell("call");
    if (told.length) ofLines.forEach((run) => run(told));
  }

  function arm() {
    if (armed || stopped) return;
    armed = true;
    const wait = () => {
      const next = nextPaint(paints);
      const left = next - clock.now();
      if (left > FRAME_MS) later(wait, left - FRAME_MS);
      else clock.frame((now) => void (stopped || (now < next ? wait() : paint(now))));
    };
    wait();
  }

  return {
    /** Takes a message as it comes; the page is told with the next paint. A message of another call starts empty. */
    push(message: CallEvent) {
      if (message.call !== callId) startEmpty(message.call);
      if (message.type === "call.snapshot") read(() => takePart(message));
      else if (message.seq > last + 1) {
        // Dropped: the answer brings it again.
        if (!missing) ask();
      } else if (message.seq > last) {
        last = message.seq;
        newest = message.at_ms;
        if (!snapshot) missing = undefined;
        read(() => apply(message));
      }
      weigh();
      if (changed.size || viewChanged) arm();
    },
    /** The number of the newest message taken. */
    last: () => last,
    /** The call these lines are from. Nothing before its first message. */
    callId: () => callId,
    /** What to ask for after the connection was lost: messages from this number on, or without a number a snapshot. */
    askFrom,
    /** Messages and lines that could not be read. */
    skipped: () => skipped,
    /** Something was said in this call that settled. It changes only together with a line, or with the call. */
    said: () => said,

    line: (id: string) => lines.get(id),
    /** The lines whose translation says something else now, and nobody has put that away yet. The newest change is the last one. */
    unseen: (): readonly string[] => [...unseen],
    /** Our user has seen what stood in this line before. */
    seen(id: string) {
      const line = lines.get(id);
      if (line?.was === undefined) return;
      seenWas.set(id, line.was);
      put(id, { ...line, was: undefined });
      arm();
    },
    lists: lists as Record<ListName, LineList>,
    call: () => view,
    subscribeLine: listen,
    /** With each paint, the lines that changed in it: those in the page and all others. */
    subscribeLines(run: (ids: readonly string[]) => void): () => void {
      ofLines.add(run);
      return () => void ofLines.delete(run);
    },
    subscribeCall: (run: () => void) => listen("call", run),
    /** For good: paints nothing and asks for nothing from now on. */
    stop: () => void (stopped = true),
  };
}
