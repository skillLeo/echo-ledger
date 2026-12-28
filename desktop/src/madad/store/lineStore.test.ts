import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import * as example from "./contractExamples";
import type { CallEvent, Fact, FinishedLine, HiddenCard, LineRecord, Payloads, Side, SnapshotPart } from "./events";
import { createLineList, PAGE_LINES } from "./lineList";
import { ASK_AGAIN_MS, browserClock, createLineStore, MOMENT_MS, type Clock, type LineStore } from "./lineStore";
import { newWords } from "./newWords";
import { CALL, callState, cardOf, fastCall, LINE_WORDS, snapshotParts, SPEED } from "./testCall";

/** A 60 Hz screen on fake time. `after` runs when a frame is done. */
function screen60(after: () => void = () => undefined): Clock {
  const frameMs = 1000 / 60; // frame 111 is at 1850 ms, not at 1850.0000000000002, which would round up to 1851
  return {
    now: () => performance.now(),
    later: (run, ms) => void setTimeout(run, ms),
    frame: (run) => {
      const now = performance.now();
      const next = (Math.floor(now / frameMs + 1e-6) + 1) * frameMs;
      setTimeout(() => {
        run(performance.now());
        after();
      }, Math.ceil(next - now - 1e-6));
    },
  };
}

/** Gives every message to the store at its own time, then lets the last moments pass. */
function play(events: CallEvent[], store: LineStore, push: (event: CallEvent) => void = store.push) {
  const start = performance.now();
  for (const event of events) {
    const wait = start + event.at_ms - performance.now();
    if (wait > 0) vi.advanceTimersByTime(wait);
    push(event);
  }
  vi.advanceTimersByTime(3000);
}

/** Everything the store holds but the number of its last whole call: only a reader who came late took one. */
const all = (store: LineStore) => ({
  ids: [store.lists.all.ids(), store.lists.me.ids(), store.lists.them.ids()],
  lines: store.lists.all.ids().map(store.line),
  call: { ...store.call(), whole: undefined },
  last: store.last(),
  skipped: store.skipped(),
});

/** The most entries of `times` in any stretch of one second. */
function mostInASecond(times: number[]): number {
  let most = 0;
  for (let i = 0, from = 0; i < times.length; i++) {
    while (times[i] - times[from] >= 1000) from++;
    most = Math.max(most, i - from + 1);
  }
  return most;
}

/** A finished line that starts at second `n`. */
const line = (id: string, more: Partial<FinishedLine> = {}): FinishedLine => {
  const [side, n] = [id.split("-")[0] as Side, Number(id.split("-")[1])];
  return { id, side, n, rev: 1, state: "clear", start_ms: n * 1000, end_ms: n * 1000 + 900, lang: "en", ears: 2, heard: { text: `line ${id}` }, shown: { text: `line ${id}`, from: "ear1" }, facts: [], ...more };
};
const fact = (id: string, state: Fact["state"], more: Partial<Extract<Fact, { kind: "percent" }>> = {}): Fact => ({
  id, kind: "percent", value: 15, state, ears: 1, tries: 0, in_heard: [0, 4], in_shown: [0, 4], sound: [0, 1], readings: [], ...more,
});

/** A store with a page that is painted at once. `say` numbers the messages; `told` holds who was told. */
function open() {
  const asked: (number | undefined)[] = [];
  const told: string[] = [];
  const store = createLineStore({ clock: screen60(), needsCatchUp: (from) => asked.push(from) });
  const watch = (...ids: string[]) => ids.forEach((id) => store.subscribeLine(id, () => told.push(id)));
  for (const name of ["all", "me", "them"] as const) store.lists[name].subscribe(() => told.push(name));
  const paint = () => vi.advanceTimersByTime(100);
  let at_ms = 0;
  const push = <T extends keyof Payloads>(type: T, data: Payloads[T], seq = store.last() + 1) => store.push({ v: 1, seq, type, call: CALL, at_ms, data } as CallEvent);
  const say = <T extends keyof Payloads>(type: T, data: Payloads[T]) => {
    push(type, data);
    paint();
  };
  const part = (data: SnapshotPart, seq = store.last()) => push("call.snapshot", data, seq);
  return { store, asked, told, watch, paint, push, say, part, ids: (name: "all" | "me" | "them" = "all") => store.lists[name].ids(), at: (ms: number) => void (at_ms = ms) };
}

beforeEach(() => void vi.useFakeTimers());
afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe("the contract's own examples", () => {
  it("section 4: the finished line replaces the same line while it moved", () => {
    const { store, say, ids } = open();
    say("line.words", { line: example.movingLine });
    expect(store.line("them-142")?.record).toBe(example.movingLine);
    say("fact.clear", { line: example.finishedLine, fact_id: "them-142/f1", changed: true, by: "listen_again" });
    expect(store.line("them-142")?.record).toBe(example.finishedLine);
    expect(ids("them")).toEqual(["them-142"]);
  });

  it("every message about a line brings the whole line", () => {
    const { store, say } = open();
    const types = ["line.final", "line.settled", "line.translation", "fact.checking", "fact.clear", "fact.ask", "fact.unsure", "fact.not_checked"] as const;
    types.forEach((type, i) => {
      const next = line("me-1", { rev: i + 1 });
      say(type, { line: next, fact_id: "me-1/f1", changed: false, by: "ears" } as unknown as Payloads[typeof type]);
      expect(store.line("me-1")?.record).toBe(next);
    });
  });

  it("sections 6.1 to 6.4: a card, a sentence, the deal and the state of the call", () => {
    const { store, say } = open();
    say("call.state", example.callState);
    say("check.card", { card: example.card });
    say("say.text", example.say);
    say("agreed.changed", example.agreed);
    expect(store.call()).toEqual({ state: example.callState, card: example.card, say: example.say, agreed: example.agreed });
  });

  it("a sentence that is taken away says why, also when another one is on the screen already", () => {
    const { store, say } = open();
    say("say.text", example.say);
    say("say.gone", { id: example.say.id, reason: "fact_changed" });
    expect(store.call()).toEqual({ say: undefined, sayGone: { id: example.say.id, reason: "fact_changed" } });
    const next = { ...example.say, id: "say-99" };
    say("say.text", next);
    say("say.gone", { id: example.say.id, reason: "wrong" });
    expect(store.call()).toEqual({ say: next, sayGone: { id: example.say.id, reason: "wrong" } });
  });

  it("section 8: a snapshot replaces everything, also what was said of an earlier answer", () => {
    const { store, say, part, paint, ids } = open();
    say("line.final", { line: line("me-1") });
    say("say.text", example.say);
    say("say.gone", { id: example.say.id, reason: "wrong" });
    part(example.snapshot, 70);
    paint();
    expect([ids(), store.line("me-1"), store.last()]).toEqual([[], undefined, 70]);
    expect(store.call()).toEqual({ state: example.snapshot.call, agreed: example.snapshot.agreed, whole: 70 });
  });

  it("section 5: remembers that a line was cut after a tap took that away, for the values that still wait for theirs", () => {
    const { store, say } = open();
    const line = { ...example.finishedLine, id: "them-900", state: "not_checked", cut: true } as FinishedLine;
    const { cut: _, ...whole } = line;
    say("line.settled", { line, changed: false });
    expect(store.line("them-900")!.wasCut).toBe(true);
    say("fact.clear", { line: { ...whole, rev: line.rev + 1 }, fact_id: line.facts[0].id, changed: false, by: "tap" });
    expect(store.line("them-900")!.record).not.toHaveProperty("cut");
    expect(store.line("them-900")!.wasCut).toBe(true);
    say("line.settled", { line: { ...whole, id: "them-901" }, changed: false });
    expect(store.line("them-901")!.wasCut).toBeUndefined();
  });

  it("section 3: a message without its content is skipped, and counts as received", () => {
    const { store, asked } = open();
    store.push({ v: 1, seq: 1180, type: "call.snapshot", call: "c_7f3k", at_ms: 259_000, data: example.snapshot });
    store.push(example.message as unknown as CallEvent);
    expect([store.last(), store.skipped(), asked]).toEqual([1181, 1, []]);
  });
});

describe("the fast call: 6 words a second on both sides for 30 minutes", () => {
  it("paints at most 12 times a second, tells only the line a word belongs to, and the list once for each new line", () => {
    const events = fastCall({ minutes: 30 });
    const spoken = events.filter((e) => e.type === "line.words");
    const paints = new Set<number>();
    /** Lines that got a message since the last frame, and those told in this one. */
    const due = new Set<string>();
    const told = new Set<string>();
    let strays = 0;
    let twice = 0;
    let missed = 0;
    let lineCalls = 0;
    let listCalls = 0;
    const store = createLineStore({
      clock: screen60(() => {
        if (!told.size) return;
        missed += [...due].filter((id) => !told.has(id)).length;
        due.clear();
        told.clear();
      }),
    });
    for (const id of new Set(spoken.map((e) => e.data.line.id))) {
      store.subscribeLine(id, () => {
        lineCalls++;
        if (!due.has(id)) strays++;
        if (told.has(id)) twice++;
        told.add(id);
        paints.add(performance.now());
      });
    }
    store.lists.all.subscribe(() => {
      listCalls++;
      paints.add(performance.now());
    });
    play(events, store, (event) => {
      if ("line" in event.data) due.add(event.data.line.id);
      store.push(event);
    });

    const newLines = new Set(spoken.map((e) => e.data.line.id)).size;
    expect(spoken.length / (30 * 60)).toBeCloseTo(2 * SPEED, 1);
    expect({ words: spoken.length, newLines, most: mostInASecond([...paints]), strays, twice, missed, listCalls }).toEqual({
      words: newLines * LINE_WORDS, newLines: 1799, most: 12, strays: 0, twice: 0, missed: 0, listCalls: 1799,
    });
    // Two words of one line may share a paint, so a line is never told more often than it has messages.
    expect(lineCalls).toBeLessThanOrEqual(events.length);
    expect(store.last()).toBe(events.length);
  });

  it("paints 12 times a second, not more, when a thousand messages a second come", () => {
    const paints: number[] = [];
    const store = createLineStore({ clock: screen60() });
    store.subscribeLine("me-1", () => paints.push(performance.now()));
    play(Array.from({ length: 10_000 }, (_, i) => ({ v: 1, seq: i + 1, type: "line.final", call: CALL, at_ms: i, data: { line: line("me-1", { rev: i + 1, end_ms: i }) } })), store);
    expect(mostInASecond(paints)).toBe(12);
    expect(paints.length).toBeGreaterThanOrEqual(115); // ten seconds: it keeps up, too
    expect(paints.length).toBeLessThanOrEqual(121);
    expect(store.line("me-1")?.record).toMatchObject({ end_ms: 9999 });
  });

  it("never stops painting at the frame times a browser really gives: tenths of a millisecond, and often a whole second apart", () => {
    let now = 0;
    let timers: { at: number; run: () => void }[] = [];
    let frames: ((now: number) => void)[] = [];
    const store = createLineStore({ clock: { now: () => now, later: (run, ms) => void timers.push({ at: now + (ms < Infinity ? ms : 0), run }), frame: (run) => void frames.push(run) } });
    /** In tenths of a millisecond. */
    const paints: number[] = [];
    store.subscribeLine("me-1", () => paints.push(Math.round(now * 10)));
    // Ten minutes in which something new comes for every frame.
    for (let i = 1; i <= 600 * 60; i++) {
      now = Math.round((i * 10_000) / 60) / 10;
      store.push({ v: 1, seq: i, type: "line.final", call: CALL, at_ms: i, data: { line: line("me-1", { rev: i }) } });
      const due = timers.filter(({ at }) => at <= now);
      timers = timers.filter(({ at }) => at > now);
      due.forEach(({ run }) => run());
      frames.splice(0).forEach((run) => run(now));
    }
    const most = paints.reduce((most, at, i) => Math.max(most, paints.slice(i, i + 20).filter((next) => next < at + 10_000).length), 0);
    expect({ seconds: Math.round(paints[paints.length - 1] / 10_000), most }).toEqual({ seconds: 600, most: 12 });
  });

  it("paints a new word with the next frame while few come, also when both sides speak at the same moment", () => {
    // Two words of each side in a second, theirs right behind ours: more than people say while they listen to each other.
    const words = Array.from({ length: 120 }, (_, i) => ({ at_ms: 500 * (i >> 1) + (i % 2) * 40, id: i % 2 ? "them-1" : "me-1", rev: i + 1 }));
    const waits: number[] = [];
    const store = createLineStore({ clock: screen60() });
    const start = performance.now();
    for (const id of ["me-1", "them-1"]) store.subscribeLine(id, () => waits.push(performance.now() - start - store.line(id)!.record.end_ms!));
    play(words.map(({ at_ms, id, rev }, i) => ({ v: 1, seq: i + 1, type: "line.final", call: CALL, at_ms, data: { line: line(id, { rev, end_ms: at_ms }) } })), store);
    expect(waits.length).toBe(120);
    expect(Math.max(...waits)).toBeLessThanOrEqual(17);
  });

  it("takes every message in a hidden window too, which gets no frames, and paints once when it is shown", () => {
    const frames: FrameRequestCallback[] = [];
    vi.stubGlobal("requestAnimationFrame", (run: FrameRequestCallback) => frames.push(run));
    const store = createLineStore({ clock: browserClock });
    let list = 0;
    store.lists.all.subscribe(() => list++);
    const events = fastCall({ minutes: 1 });
    play(events, store);
    expect([store.last(), frames.length, list]).toEqual([events.length, 1, 0]);
    frames[0](performance.now());
    expect(list).toBe(1);
  });
});

describe("order and gaps", () => {
  const events = fastCall({ minutes: 5, facts: true });
  const whole = () => {
    const store = createLineStore({ clock: screen60() });
    play(events, store);
    return store;
  };

  it("changes nothing when all messages come a second time", () => {
    const store = whole();
    const before = all(store);
    let calls = 0;
    store.lists.all.ids().forEach((id) => store.subscribeLine(id, () => calls++));
    store.lists.all.subscribe(() => calls++);
    store.subscribeCall(() => calls++);
    events.forEach(store.push);
    vi.advanceTimersByTime(3000);
    expect(calls).toBe(0);
    expect(all(store)).toEqual(before);
    store.lists.all.ids().forEach((id, i) => expect(store.line(id)).toBe(before.lines[i]));
    // 299 lines were spoken and 8 of them taken back.
    expect([before.last, before.skipped, before.ids[0].length]).toEqual([events.length, 0, 291]);
  });

  it("asks once from the first missing number, drops what comes until the answer is there, and loses nothing", () => {
    const asked: (number | undefined)[] = [];
    const store = createLineStore({ clock: screen60(), needsCatchUp: (from) => asked.push(from) });
    events.slice(0, 40).forEach(store.push);
    events.slice(41, 60).forEach(store.push);
    vi.advanceTimersByTime(500);
    expect([asked, store.last()]).toEqual([[41], 40]);
    events.slice(40).forEach(store.push);
    vi.advanceTimersByTime(3000);
    expect(asked).toEqual([41]);
    expect(all(store)).toEqual(all(whole()));
  });

  it("asks again every 2 s until the answer is there", () => {
    const asked: number[] = [];
    const store = createLineStore({ clock: screen60(), needsCatchUp: () => asked.push(performance.now()) });
    const start = performance.now();
    store.push(events[1]);
    vi.advanceTimersByTime(ASK_AGAIN_MS * 2 + 100);
    expect(asked.map((at) => at - start)).toEqual([0, 2000, 4000]);
    store.push(events[0]);
    vi.advanceTimersByTime(ASK_AGAIN_MS * 3);
    expect(asked).toHaveLength(3);
  });

  it("counts a message of an unknown type as received", () => {
    const { store, asked } = open();
    store.push(events[0]);
    store.push({ ...events[1], type: "line.new_kind" } as unknown as CallEvent);
    store.push(events[2]);
    expect([store.last(), store.skipped(), asked]).toEqual([3, 0, []]);
  });

  it("starts empty with a message of another call", () => {
    const { store, say, told, watch, paint, ids, asked } = open();
    say("call.state", callState);
    say("line.final", { line: line("me-1") });
    say("check.card", { card: cardOf("card-1", "amber", "me-1") });
    watch("me-1");
    told.length = 0;
    store.push({ v: 1, seq: 1, type: "call.state", call: "call-2", at_ms: 0, data: { ...callState, state: "before" } });
    paint();
    expect([ids(), store.line("me-1"), store.last(), asked]).toEqual([[], undefined, 1, []]);
    expect(store.call()).toEqual({ state: { ...callState, state: "before" } });
    expect(told).toEqual(["me-1", "all", "me"]);
  });
});

describe("a late reader", () => {
  const events = fastCall({ minutes: 5, facts: true });

  it("ends in the same state from the messages of the last minutes", () => {
    const asked: (number | undefined)[] = [];
    const store = createLineStore({ clock: screen60(), needsCatchUp: (from) => asked.push(from) });
    events.slice(1000, 1020).forEach(store.push);
    vi.advanceTimersByTime(200);
    expect([asked, store.last()]).toEqual([[1], 0]);
    events.forEach(store.push);
    vi.advanceTimersByTime(3000);
    const live = createLineStore({ clock: screen60() });
    play(events, live);
    expect(all(store)).toEqual(all(live));
  });

  it("ends in the same state from a snapshot in parts and the messages after it", () => {
    const live = createLineStore({ clock: screen60() });
    play(events, live);
    // While a line is taken back, one listens again, a card is open: whatever stands there at that moment.
    for (const at of [500, 1500, 2500, 3500]) {
      const app = createLineStore({ clock: screen60() });
      play(events.slice(0, at), app);
      const { state, card, say, agreed } = app.call();
      const records = app.lists.all.ids().map((id) => app.line(id)!).filter((stored) => !stored.gone).map((stored) => stored.record);
      const parts = snapshotParts(records, { call: state, agreed, card, say }, { seq: at, at_ms: events[at - 1].at_ms }, 4000);
      expect(parts.length).toBeGreaterThan(3);
      const store = createLineStore({ clock: screen60() });
      [...parts, ...events.slice(at - 50)].forEach(store.push);
      vi.advanceTimersByTime(3000);
      expect(all(store)).toEqual(all(live));
    }
  });
});

describe("a snapshot in parts", () => {
  /** 100 lines in parts of about 10, the newest first. */
  const lines = Array.from({ length: 100 }, (_, i) => line(`${i % 2 ? "them" : "me"}-${i + 1}`));
  const parts = () => snapshotParts(lines, { call: callState }, { seq: 900, at_ms: 100_000 }, 2600);
  const newest = (count: number) => lines.slice(-count).map((l) => l.id);

  it("paints part 1 at once, and older parts come above without moving what stands in the page", () => {
    const { store, paint, ids } = open();
    const [first, ...older] = parts();
    expect(older.length).toBe(8);
    store.push(first);
    paint();
    const { all: list } = store.lists;
    expect(ids()).toEqual(newest(first.data.lines.length));
    ids().forEach((id) => list.setHeight(id, 40));
    const top = ids()[3];
    const page = { newest: list.window(undefined, 5), scrolled: list.window(top, 5) };
    let above = page.scrolled.above;
    for (const part of older) {
      store.push(part);
      paint();
      expect(list.window(undefined, 5)).toMatchObject({ ids: page.newest.ids, below: 0 });
      expect(list.window(top, 5)).toMatchObject({ ids: page.scrolled.ids, below: page.scrolled.below });
      above += part.data.lines.length * 40;
      expect(list.window(top, 5).above).toBe(above);
    }
    expect(ids()).toEqual(newest(100));
  });

  it("is one paint for all parts that came since the last one", () => {
    const { store, told, paint } = open();
    parts().forEach(store.push);
    paint();
    expect(told).toEqual(["all", "me", "them"]);
  });

  it("keeps the old lines until the last part, and then only those the call still has", () => {
    for (const older of [0, 7]) {
      const { store, say, paint, ids } = open();
      say("line.final", { line: line("me-0") });
      const sent = parts();
      const last = sent.pop()!;
      sent.forEach(store.push);
      paint();
      expect(ids()).toContain("me-0");
      store.push({ ...last, data: { ...last.data, older } });
      paint();
      expect([ids().includes("me-0"), store.line("me-0") !== undefined]).toEqual(older ? [true, true] : [false, false]);
    }
  });

  it("keeps a line of the same rev as the same object, and tells only the lines that changed", () => {
    const { store, told, watch, paint, part } = open();
    part({ part: 1, last: true, older: 0, lines: [line("me-3"), line("them-2"), line("me-1")] }, 5);
    paint();
    const kept = store.line("me-1");
    watch("me-1", "them-2", "me-3");
    told.length = 0;
    part({ part: 1, last: true, older: 0, lines: [line("me-3"), line("them-2", { rev: 2 }), line("me-1")] }, 9);
    paint();
    expect(told).toEqual(["them-2"]);
    expect(store.line("me-1")).toBe(kept);
  });

  it("starts over with a new part 1 in the middle", () => {
    const { store, part, paint, ids } = open();
    part({ part: 1, lines: [line("me-3")] }, 5);
    part({ part: 2, lines: [line("them-2")] }, 5);
    // The call has taken them-2 back since.
    part({ part: 1, lines: [line("me-4"), line("me-3")] }, 8);
    part({ part: 2, last: true, older: 0, lines: [line("me-1")] }, 8);
    paint();
    expect([ids(), store.last()]).toEqual([["me-1", "me-3", "me-4"], 8]);
  });

  it("asks for the whole call again when a part does not come, and then ends as if nothing was lost", () => {
    const { store, asked, paint, ids } = open();
    const sent = parts();
    store.push(sent[0]);
    expect(store.askFrom()).toBeUndefined();
    sent.slice(2).forEach(store.push);
    vi.advanceTimersByTime(ASK_AGAIN_MS - 1);
    expect(asked).toEqual([]);
    vi.advanceTimersByTime(1);
    expect(asked).toEqual([undefined]);
    sent.forEach(store.push);
    paint();
    expect([ids().length, store.askFrom()]).toEqual([100, 901]);
    vi.advanceTimersByTime(ASK_AGAIN_MS * 2);
    expect(asked).toHaveLength(1);
  });

  it("never takes a part of one snapshot for the missing part of another", () => {
    const { store, asked, part, ids } = open();
    part({ part: 1, lines: [line("me-5"), line("them-4")] }, 5);
    // Lost: part 2 of this one, and then part 1 of the next one.
    part({ part: 2, last: true, older: 0, lines: [line("me-1")] }, 8);
    expect([ids(), store.askFrom()]).toEqual([["them-4", "me-5"], undefined]);
    vi.advanceTimersByTime(ASK_AGAIN_MS);
    expect(asked).toEqual([undefined]);
  });

  it("asks when it starts with a later part, and loses only the one line that cannot be read", () => {
    const { store, asked, part, ids } = open();
    part({ part: 2, last: true, older: 0, lines: [line("me-1")] }, 5);
    expect([asked, ids()]).toEqual([[1], []]);
    part({ part: 1, last: true, older: 0, lines: [line("me-2"), {} as LineRecord, line("me-1")] }, 5);
    expect([ids(), store.skipped()]).toEqual([["me-1", "me-2"], 1]);
  });

  it("takes three hours in 160 parts of 64 KiB, first and again after a break, with no step over 10 ms", () => {
    vi.useRealTimers();
    // As heavy as the contract's own finished line: about one kilobyte each.
    const meta = { engine: "x".repeat(400) };
    const records = fastCall({ minutes: 180, facts: true, linesOnly: true }).flatMap((e) => (e.type === "line.final" ? [{ ...e.data.line, meta }] : []));
    const texts = [0, 200].map((missing) => snapshotParts(records.slice(missing), { call: callState }, { seq: 400_000 + missing, at_ms: 10_800_000 }).map((part) => JSON.stringify(part)));
    /** Each message with its JSON, and each paint with the two pages, one after the other. */
    const run = () => {
      const steps: number[] = [];
      const step = (work: () => void) => {
        const start = performance.now();
        work();
        steps.push(performance.now() - start);
      };
      let now = 0;
      let due: (() => void)[] = [];
      const store = createLineStore({ clock: { now: () => now, later: (go, ms) => void (ms < 100 && due.push(go)), frame: (go) => void due.push(() => go(now)) } });
      for (const list of [store.lists.me, store.lists.them]) list.subscribe(() => list.window().ids.forEach((id) => list.setHeight(id, 40)));
      for (const parts of texts) {
        parts.forEach((text, i) => {
          step(() => store.push(JSON.parse(text)));
          // The parts come faster than the page is painted.
          if (i % 5 && i < parts.length - 1) return;
          now += 100;
          while (due.length) {
            const work = due;
            due = [];
            step(() => work.forEach((go) => go()));
          }
        });
      }
      expect([store.lists.all.ids().length, store.skipped()]).toEqual([records.length - 200, 0]);
      return steps;
    };
    // The computer does other work too: the shortest of five runs is what a step takes.
    const runs = Array.from({ length: 5 }, run);
    const longest = Math.max(...runs[0].map((_, i) => Math.min(...runs.map((steps) => steps[i]))));
    expect([records.length, Math.round(texts[0].length / 10)]).toEqual([10_799, 16]);
    expect(longest).toBeLessThan(10);
  });
});

describe("the three lists", () => {
  it("hold everybody, or one side each, in the order of their start; what one microphone heard stands with theirs", () => {
    const { say, ids } = open();
    for (const id of ["me-1", "them-2", "both-3", "me-4"]) say("line.final", { line: line(id) });
    expect([ids(), ids("me"), ids("them")]).toEqual([["me-1", "them-2", "both-3", "me-4"], ["me-1", "me-4"], ["them-2", "both-3"]]);
  });

  it("put a line that comes late in its place, and lines that start together as they came", () => {
    const live = open();
    for (const id of ["me-1", "me-9", "them-5"]) live.say("line.final", { line: line(id) });
    live.say("line.final", { line: line("me-6", { start_ms: 5000 }) });
    expect(live.ids()).toEqual(["me-1", "them-5", "me-6", "me-9"]);
    // From a snapshot too, where the newest line comes first: beside the lines that are there, and in an empty window.
    for (const { part, ids } of [live, open()]) {
      part({ part: 1, lines: [line("me-9"), line("me-6", { start_ms: 5000 })] }, 50);
      part({ part: 2, last: true, older: 0, lines: [line("them-5"), line("me-4", { start_ms: 5000 }), line("me-1")] }, 50);
      expect(ids()).toEqual(["me-1", "me-4", "them-5", "me-6", "me-9"]);
    }
  });

  it("find the place of the newest line without looking through the others", () => {
    let looks = 0;
    const list = createLineList((id) => {
      looks++;
      return Number(id);
    });
    list.insert(Array.from({ length: 10_000 }, (_, i) => String(i * 10)));
    looks = 0;
    list.insert(["100000"]);
    expect(looks).toBe(2); // its own start, and that of the newest line before it
    looks = 0;
    list.insert(["50005"]);
    expect(looks).toBeLessThan(40);
    expect(list.ids().slice(5000, 5003)).toEqual(["50000", "50005", "50010"]);
  });

  it("never put more than 60 lines in the page in three hours, and keep every line as data", () => {
    const events = fastCall({ minutes: 180, linesOnly: true });
    const store = createLineStore({ clock: screen60() });
    const { all: list } = store.lists;
    let most = 0;
    let looks = 0;
    list.subscribe(() => {
      const page = list.window();
      most = Math.max(most, page.ids.length);
      looks++;
      // The page measures a line when it stands there: 50 px for theirs, 40 px for yours.
      const newest = page.ids[page.ids.length - 1];
      list.setHeight(newest, newest.startsWith("them") ? 50 : 40);
    });
    play(events, store);

    const ids = list.ids();
    const total = ids.length;
    expect({ total, most, looks, page: list.window().ids.length }).toEqual({ total: 10_799, most: PAGE_LINES, looks: 10_799, page: 60 });
    const said = events.flatMap((e) => (e.type === "line.final" ? [e.data.line] : []));
    expect(ids.map((id) => store.line(id)!.record)).toEqual(said);

    // Scrolled back: the same 60, with the height of all others above and below.
    const height = (from: number, to: number) => ids.slice(from, to).reduce((sum, id) => sum + (id.startsWith("them") ? 50 : 40), 0);
    expect(list.window(5000, 500)).toEqual({ start: 5000, ids: ids.slice(5000, 5060), above: height(0, 5000), below: height(5060, total) });
    expect(list.window(ids[5000])).toEqual(list.window(5000));
    expect(list.window()).toMatchObject({ start: total - 60, below: 0, above: height(0, total - 60) });
    expect(list.window(-5).start).toBe(0);
    expect(list.window("me-0").start).toBe(total - 60);
  });

  it("each have heights of their own; a line never measured counts as an average one, guessed once", () => {
    const { store, told, part, paint } = open();
    part({ part: 1, last: true, older: 0, lines: Array.from({ length: 100 }, (_, i) => line(`me-${100 - i}`)) }, 5);
    paint();
    told.length = 0;
    const { all: list, me } = store.lists;
    expect(list.window().above).toBe(0);
    list.window().ids.forEach((id, i) => list.setHeight(id, i % 2 ? 50 : 30));
    list.setHeight("them-9999", 500);
    expect([list.window().above, me.window().above]).toEqual([40 * 40, 0]);
    // Another height in the page moves nothing above it.
    list.setHeight(list.window().ids[0], 90);
    expect(list.window().above).toBe(40 * 40);
    // At the top stand the 40 that were never measured and 20 others; the newest 40 are below.
    expect(list.window(0)).toMatchObject({ above: 0, below: 20 * 30 + 20 * 50 });

    // Bigger letters: the old average stands in until the page is measured again.
    list.window().ids.forEach((id) => list.setHeight(id, 40));
    list.forgetHeights();
    expect(list.window().above).toBe(40 * 40);
    list.window().ids.forEach((id) => list.setHeight(id, 100));
    expect(list.window().above).toBe(40 * 100);
    paint();
    expect(told).toEqual([]);
  });
});

describe("something was said", () => {
  it("from the first line that settled, not while it moves or waits for the second ear, and the next call begins without", () => {
    const { store, say } = open();
    say("call.state", callState);
    say("line.final", { line: line("me-1", { state: "held", ears: 1 }) });
    expect(store.said()).toBe(false);
    // Still held, for one more quiet check: it settled all the same.
    say("line.settled", { line: line("me-1", { state: "held", rev: 2 }), changed: false });
    expect(store.said()).toBe(true);
    store.push({ v: 1, seq: 1, type: "call.state", call: "call-2", at_ms: 0, data: callState });
    expect(store.said()).toBe(false);
  });

  it("is known to a window that opens in the middle of the call", () => {
    const { store, part, paint } = open();
    part({ part: 1, last: true, older: 0, call: callState, lines: [line("them-9")] }, 40);
    paint();
    expect(store.said()).toBe(true);
  });
});

describe("a line taken back", () => {
  it("keeps its place, marked gone, and leaves each list with the next new line of that list", () => {
    const { store, say, ids, told, watch } = open();
    for (const id of ["me-1", "them-2", "me-3"]) say("line.final", { line: line(id) });
    watch("me-3");
    told.length = 0;
    say("line.gone", { line_id: "me-3", reason: "echo" });
    expect([store.line("me-3")?.gone, ids(), ids("me"), told]).toEqual([true, ["me-1", "them-2", "me-3"], ["me-1", "me-3"], ["me-3"]]);
    say("line.final", { line: line("them-4") });
    expect([ids(), ids("me"), store.line("me-3")?.gone]).toEqual([["me-1", "them-2", "them-4"], ["me-1", "me-3"], true]);
    say("line.final", { line: line("me-5") });
    expect([ids(), ids("me"), store.line("me-3")]).toEqual([["me-1", "them-2", "them-4", "me-5"], ["me-1", "me-5"], undefined]);
  });

  it("does not come back with a late message, and a line nobody has cannot be taken back", () => {
    const { store, say, ids } = open();
    say("line.final", { line: line("me-1") });
    say("line.gone", { line_id: "me-1", reason: "empty" });
    say("line.settled", { line: line("me-1", { rev: 9 }), changed: false });
    say("line.gone", { line_id: "me-7", reason: "empty" });
    expect([store.line("me-1")?.gone, store.line("me-1")?.record.rev, ids(), store.skipped()]).toEqual([true, 1, ["me-1"], 0]);
  });
});

describe("short moments", () => {
  const red = line("me-1", { state: "checking", facts: [fact("me-1/f1", "checking")] });
  const clear = { ...red, rev: 2, state: "clear", facts: [fact("me-1/f1", "clear")] } as FinishedLine;
  /** How long after `now` the line's moments went by themselves. */
  const until = (store: LineStore, kind: string) => {
    const start = performance.now();
    while (store.line("me-1")?.moments?.some((moment) => moment.kind === kind) && performance.now() - start < 9000) vi.advanceTimersByTime(1);
    return performance.now() - start;
  };

  it("'Clear' stays 1.5 s, the corrected word 1.2 s, and both go without another message", () => {
    const { store, say, told, watch, push } = open();
    say("fact.checking", { line: red, fact_id: "me-1/f1", by: "ears" });
    watch("me-1");
    told.length = 0;
    push("fact.clear", { line: clear, fact_id: "me-1/f1", changed: true, by: "listen_again" });
    expect(store.line("me-1")?.moments).toEqual([{ kind: "corrected", fact_id: "me-1/f1" }, { kind: "cleared", fact_id: "me-1/f1", changed: true }]);
    const [corrected, cleared] = [until(store, "corrected"), until(store, "cleared")];
    expect(corrected).toBeGreaterThanOrEqual(MOMENT_MS.corrected);
    expect(corrected).toBeLessThan(MOMENT_MS.corrected + 200);
    expect(corrected + cleared).toBeGreaterThanOrEqual(MOMENT_MS.cleared);
    expect(corrected + cleared).toBeLessThan(MOMENT_MS.cleared + 200);
    expect([told, store.line("me-1")]).toEqual([["me-1", "me-1", "me-1"], { record: clear }]);
  });

  it("stopped, a store asks for no frame any more: its page may be gone before a moment is over", () => {
    let frames = 0;
    vi.stubGlobal("requestAnimationFrame", (run: FrameRequestCallback) => { frames += 1; setTimeout(() => run(performance.now()), 16); });
    const store = createLineStore({ clock: browserClock });
    const say = (seq: number, type: string, data: unknown) => store.push({ v: 1, seq, type, call: CALL, at_ms: 0, data } as CallEvent);
    say(1, "fact.checking", { line: red, fact_id: "me-1/f1", by: "ears" });
    say(2, "fact.clear", { line: clear, fact_id: "me-1/f1", changed: true, by: "listen_again" });
    vi.advanceTimersByTime(100);
    expect([frames, vi.getTimerCount()]).toEqual([1, 1]);
    store.stop();
    // A message that was on its way is taken without a paint.
    say(3, "line.final", { line: line("me-2") });
    vi.advanceTimersByTime(MOMENT_MS.cleared + 1000);
    expect([frames, vi.getTimerCount(), store.last()]).toEqual([1, 0, 3]);
  });

  it("nothing is said when the fact was not red in this copy and did not change", () => {
    const { store, say, push } = open();
    say("line.settled", { line: { ...red, state: "held", facts: [fact("me-1/f1", "held")] }, changed: false });
    push("fact.clear", { line: clear, fact_id: "me-1/f1", changed: false, by: "ear2" });
    expect(store.line("me-1")).toEqual({ record: clear });
  });

  it("two facts that become clear together both show it", () => {
    const { store, say, push } = open();
    const facts = [fact("me-1/f1", "checking"), fact("me-1/f2", "checking")];
    say("fact.checking", { line: { ...red, facts }, fact_id: "me-1/f1", by: "ears" });
    push("fact.clear", { line: { ...red, rev: 2, facts: [fact("me-1/f1", "clear"), facts[1]] }, fact_id: "me-1/f1", changed: true, by: "listen_again" });
    push("fact.clear", { line: { ...red, rev: 3, facts: [fact("me-1/f1", "clear"), fact("me-1/f2", "clear")] }, fact_id: "me-1/f2", changed: true, by: "listen_again" });
    expect(store.line("me-1")?.moments?.flatMap((moment) => (moment.kind === "corrected" ? moment.fact_id : []))).toEqual(["me-1/f1", "me-1/f2"]);
  });

  it("the better words of line.settled are soft for 150 ms, also in the next record while the text stays", () => {
    const { store, say, push, paint } = open();
    const text = (said: string, rev: number) => line("me-1", { rev, shown: { text: said, from: "ear2" } });
    say("line.final", { line: text("we meet at the bank on Monday", 1) });
    push("line.settled", { line: text("we meet at the bakery on Monday", 2), changed: true });
    push("line.translation", { line: text("we meet at the bakery on Monday", 3) });
    expect(store.line("me-1")).toMatchObject({ record: { rev: 3 }, moments: [{ kind: "soft", at: [[15, 21]] }] });
    const soft = until(store, "soft");
    expect(soft).toBeGreaterThanOrEqual(MOMENT_MS.soft);
    expect(soft).toBeLessThan(MOMENT_MS.soft + 200);

    push("line.settled", { line: text("we meet at the bank on Monday", 4), changed: true });
    push("line.translation", { line: text("we meet on Monday", 5) });
    paint();
    expect(store.line("me-1")?.moments).toBeUndefined();
  });

  it("a moment that was over before it could be painted is never seen", () => {
    const { store, push, at, paint, told, watch } = open();
    watch("me-1");
    push("fact.checking", { line: red, fact_id: "me-1/f1", by: "ears" });
    at(1000);
    push("fact.clear", { line: clear, fact_id: "me-1/f1", changed: true, by: "listen_again" });
    at(1000 + MOMENT_MS.cleared);
    push("call.state", callState);
    paint();
    expect([told, store.line("me-1")]).toEqual([["me-1", "all", "me"], { record: clear }]);
  });

  it("new words are found word by word, and words side by side are one place", () => {
    const found = (before: string, after: string) => newWords(before, after).map((place) => after.slice(...place));
    expect(found("a b c d e", "a x c d y")).toEqual(["x", "y"]);
    expect(found("we pay fifteen for it", "we can pay fifty now for it")).toEqual(["can", "fifty now"]);
    expect(found("السعر سبعة آلاف ريال", "السعر تسعة آلاف ريال")).toEqual(["تسعة"]);
    expect(found("the same words", "the same words")).toEqual([]);
    expect(found("one word less now", "one word now")).toEqual([]);
    expect(found("", "all new")).toEqual(["all new"]);
    expect(newWords("👍🏽 b", "👍🏽 c")).toEqual([[5, 6]]);
  });
});

describe("the colours of the open card and of the deal", () => {
  const two = [fact("me-1/f1", "clear"), fact("me-1/f2", "clear")];

  it("the fact the card is about wears its colour until the card goes or changes", () => {
    const { store, say } = open();
    say("line.final", { line: line("me-1", { facts: two }) });
    say("line.final", { line: line("them-2", { facts: [fact("them-2/f1", "clear")] }) });
    const marks = () => [store.line("me-1")?.marks, store.line("them-2")?.marks];
    say("check.card", { card: cardOf("c1", "amber", "me-1", "me-1/f1") });
    expect(marks()).toEqual([{ "me-1/f1": "diff" }, undefined]);
    say("check.card", { card: cardOf("c2", "teal", "them-2", "them-2/f1") });
    expect(marks()).toEqual([undefined, { "them-2/f1": "hint" }]);
    say("check.card", { card: cardOf("c3", "green", "me-1", "me-1/f2") });
    expect(marks()).toEqual([{ "me-1/f2": "agreed" }, undefined]);
    say("check.card", { card: cardOf("c4", "red", "me-1", "me-1/f2") });
    expect(marks()).toEqual([undefined, undefined]);
    say("check.card", { card: cardOf("c5", "amber", "me-1") });
    expect(marks()).toEqual([undefined, undefined]);
    say("check.card", { card: cardOf("c6", "amber", "me-1", "me-1/f1") });
    say("check.gone", { card_id: "c6", reason: "closed" });
    expect(marks()).toEqual([undefined, undefined]);
  });

  it("a fact that proves the deal is green, and wears the card's colour while a card is about it", () => {
    const { store, say } = open();
    say("line.final", { line: line("me-1", { facts: two }) });
    const value = { kind: "percent", value: 15 } as const;
    const proof = (fact_id?: string) => ({ kind: "this_call", line_id: "me-1", fact_id, start_ms: 0, end_ms: 1, said_by: "me", quote: "", quote_lang: "en" }) as const;
    const item = { id: "ag-1", version: 1, topic: { id: "t", names: { en: "", ar: "", ur: "" } } };
    say("agreed.changed", { state: "draft", items: [{ ...item, offer: { value, by: "me", state: "proposed", proof: [proof("me-1/f2")] } }, { ...item, deal: { value, proof: [proof("me-1/f1"), proof()] } }] });
    expect(store.line("me-1")?.marks).toEqual({ "me-1/f1": "agreed" });
    say("check.card", { card: cardOf("c1", "amber", "me-1", "me-1/f1") });
    expect(store.line("me-1")?.marks).toEqual({ "me-1/f1": "diff" });
    say("check.gone", { card_id: "c1", reason: "closed" });
    expect(store.line("me-1")?.marks).toEqual({ "me-1/f1": "agreed" });
    say("agreed.changed", { state: "none", items: [] });
    expect(store.line("me-1")?.marks).toBeUndefined();
  });

  it("tells only the lines whose colours changed, and colours a line that comes after its card", () => {
    const { store, say, told, watch } = open();
    for (const id of ["me-1", "them-2"]) say("line.final", { line: line(id, { facts: [fact(`${id}/f1`, "clear")] }) });
    watch("me-1", "them-2", "me-3");
    told.length = 0;
    say("check.card", { card: cardOf("c1", "amber", "me-1", "me-1/f1") });
    say("check.card", { card: cardOf("c1", "amber", "me-1", "me-1/f1") });
    expect(told).toEqual(["me-1"]);
    say("check.card", { card: cardOf("c2", "amber", "me-3", "me-3/f1") });
    say("line.final", { line: line("me-3", { facts: [fact("me-3/f1", "clear")] }) });
    expect(told).toEqual(["me-1", "me-1", "me-3", "all", "me"]);
    expect(store.line("me-3")?.marks).toEqual({ "me-3/f1": "diff" });
  });
});

describe("the call around the lines", () => {
  it("a card and a sentence go only with their own id", () => {
    const { store, say } = open();
    const card = cardOf("c1", "amber", "me-1");
    say("check.card", { card });
    say("say.text", example.say);
    const before = store.call();
    say("check.gone", { card_id: "c0", reason: "replaced" });
    expect(store.call()).toBe(before);
    say("check.gone", { card_id: "c1", reason: "closed" });
    expect(store.call()).toEqual({ say: example.say });
    const gone = { id: "say-0", reason: "replaced" } as const;
    say("say.gone", gone);
    expect(store.call()).toEqual({ say: example.say, sayGone: gone });
    say("say.gone", { id: "say-12", reason: "closed" });
    expect(store.call()).toEqual({ sayGone: { id: "say-12", reason: "closed" } });
  });

  it("a card of an unknown check or title is not kept and marks nothing", () => {
    const { store, say } = open();
    say("line.final", { line: line("me-1", { facts: [fact("me-1/f1", "clear")] }) });
    const card = cardOf("c1", "amber", "me-1", "me-1/f1");
    for (const strange of [{ ...card, check: 12 }, { ...card, title_key: "check.new" }]) {
      say("check.card", { card: strange as unknown as typeof card });
      expect([store.call().card, store.line("me-1")?.marks]).toEqual([undefined, undefined]);
    }
    // A private card on a web page: its content was taken out on the way.
    const hidden: HiddenCard = { id: "c2", check: 6, level: "amber", title_key: "check.your_rule", private: true };
    say("check.card", { card: hidden });
    expect([store.call().card, store.skipped()]).toEqual([hidden, 0]);
  });
});
