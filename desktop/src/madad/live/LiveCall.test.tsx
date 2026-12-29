// @vitest-environment jsdom
// The call in the window: from the core's messages to what the frame gets. The words of the lines and the look of the frame
// have their own tests; here it is the joining, and that nothing of a call is lost, doubled or left behind.
import { act, cleanup, fireEvent, render } from "@testing-library/react";
import { useState } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api, type CallMessage } from "../../lib/ipc";
import { NORMAL, type CallChoices } from "../adjust/choices";
import type { CallEvent, CallState, CheckCard, LineRecord } from "../store/events";
import { cardOf, fastCall, snapshotParts } from "../store/testCall";
import { follow, type Follower } from "../web/follow";
import type { CallListener } from "../web/source";
import type { LinesProps } from "../web/Lines";
import { word } from "../words";
import { coreCall } from "./core";
import { CallLines, LATE_MS, LiveCall, type LiveView } from "./LiveCall";

const broken = vi.hoisted(() => ({ lines: false }));
vi.mock("../web/Lines", async (original) => {
  const real = await original<typeof import("../web/Lines")>();
  return { Lines: (props: LinesProps) => { if (broken.lines) throw new Error("Marker words of the call"); return real.Lines(props); } };
});

const CALL = fastCall({ minutes: 1, facts: true });
const [first] = CALL;
if (first.type !== "call.state") throw new Error("a call says first how it stands");
const stateOf = (change: Partial<CallState> = {}): CallState => ({ ...first.data, app: "Google Meet", ...change, sides: { ...first.data.sides, them: { ...first.data.sides.them, name: "James" } } });
const says = (seq: number, change: Partial<CallState> = {}, more: Partial<CallEvent> = {}): CallEvent => ({ ...first, seq, data: stateOf(change), ...more }) as CallEvent;

/** A core in the test's hand: how often it was asked, from which message on, and how to give one. */
function handCore() {
  const asked: { from: number | undefined; give: (message: unknown) => void }[] = [];
  const core = (onMessage: (message: CallMessage) => void, from?: number) => {
    asked.push({ from, give: onMessage as (message: unknown) => void });
    return Promise.resolve();
  };
  return { asked, core, newest: () => asked[asked.length - 1] };
}

let hand: ReturnType<typeof handCore>;
let follower: Follower;
let live: LiveView;
const page = () => (
  <LiveCall of={follower}>
    {(now) => {
      live = now;
      return now.moment === "before" ? null : <CallLines lang="en" them={now.them} stacked={false} choices={NORMAL} onChange={() => {}} />;
    }}
  </LiveCall>
);
const give = (...messages: unknown[]) => act(() => {
  messages.forEach((message) => hand.newest().give(message));
  vi.advanceTimersByTime(200);
});
const shown = () => [...document.querySelectorAll(".mdw-line")].map((line) => line.textContent);
const text = () => document.body.textContent ?? "";
/** What the store knows now. */
const known = () => {
  const store = follower.store();
  return { lines: store.lists.all.ids().map((id) => store.line(id)!.record), call: store.call(), last: store.last() };
};

beforeEach(() => {
  vi.useFakeTimers();
  broken.lines = false;
  hand = handCore();
  follower = follow(coreCall(hand.core));
});
afterEach(() => {
  cleanup();
  follower.stop();
  vi.useRealTimers();
});

describe("the core as a source", () => {
  const listener = () => ({ message: vi.fn(), found: vi.fn(), lost: vi.fn(), over: vi.fn(), refused: vi.fn() }) satisfies CallListener;

  it("asks from the number it is told and hands on what is a message, and nothing after it was stopped", () => {
    const heard = listener();
    const stop = coreCall(hand.core).open(58, heard);
    expect(hand.newest().from).toBe(58);
    for (const not of [null, "text", {}, { ...first, v: 2 }, { ...first, seq: "1" }, { ...first, data: null }, { ...first, call: undefined }]) hand.newest().give(not);
    expect(heard.message).not.toHaveBeenCalled();
    hand.newest().give(first);
    stop();
    hand.newest().give(CALL[1]);
    expect(heard.message.mock.calls).toEqual([[first]]);
  });

  it("says nothing when the core fails, and nothing of what it said", async () => {
    const said = vi.spyOn(console, "error").mockImplementation(() => undefined);
    const heard = listener();
    coreCall(() => Promise.reject(new Error("Marker words of the call"))).open(undefined, heard);
    await act(async () => { await Promise.resolve(); });
    for (const what of Object.values(heard)) expect(what).not.toHaveBeenCalled();
    expect(said).not.toHaveBeenCalled();
    said.mockRestore();
  });
});

describe("the call around the frame", () => {
  it("knows of no call until the core says one", () => {
    render(page());
    act(() => void vi.advanceTimersByTime(60_000));
    expect(live).toMatchObject({ moment: "before", time: { ms: 0, running: false }, them: "", captionsOn: false, talking: null, catchingUp: false });
    expect([live.app, live.captionLang, live.call.state]).toEqual([undefined, undefined, undefined]);
    expect(shown()).toEqual([]);
  });

  it("gives the moment, the time, the names and the app as the call says them", () => {
    render(page());
    give(says(1, { state: "live" }, { at_ms: 61_000 }));
    expect(live).toMatchObject({ moment: "live", time: { ms: 61_000, running: true }, them: "James", app: "Google Meet", captionsOn: true, captionLang: "en" });
    for (const [seq, state, moment] of [[2, "paused", "paused"], [3, "live", "live"], [4, "after", "after"], [5, "ended", "after"]] as const) {
      give(says(seq, { state }, { at_ms: 70_000 + seq * 5_000 }));
      expect(live, state).toMatchObject({ moment, time: { ms: 70_000 + seq * 5_000, running: moment === "live" } });
    }
    give(says(6, { state: "live", captions: "off" }));
    expect(live.captionsOn).toBe(false);
  });

  it.each<[string, () => void]>([
    ["a click on it", () => fireEvent.click(document.querySelector(".mdw-line")!)],
    ["the Up key", () => fireEvent.keyDown(document.body, { key: "ArrowUp" })],
  ])("opens the whole of the last line in the normal view with %s, and there the keys read on", (_, ask) => {
    function Own() {
      const [choices, choose] = useState<CallChoices>({ ...NORMAL, layout: "focus" });
      return <LiveCall of={follower}>{(now) => now.moment !== "before" && <CallLines lang="en" them={now.them} stacked={false} choices={choices} onChange={(change) => choose((before) => ({ ...before, ...change }))} />}</LiveCall>;
    }
    render(<Own />);
    give(...CALL);
    const layout = () => document.querySelector<HTMLElement>(".mdb")!.dataset.layout;
    expect([layout(), shown().length]).toEqual(["focus", 1]);
    act(ask);
    expect(layout()).toBe("split");
    expect(document.activeElement?.closest<HTMLElement>("[data-list]")?.dataset.list).toMatch(/^(me|them)$/);
    expect(shown().length).toBeGreaterThan(1);
  });

  it("shows the lines as they come and says who talks", () => {
    render(page());
    // Both speak: the other side counts. Their line ends at 3 s, then it is only ours.
    give(...CALL.filter(({ at_ms }) => at_ms < 3_000));
    expect(shown().length).toBe(3);
    expect(live.talking).toBe("them");
    give(...CALL.filter(({ at_ms }) => at_ms === 3_000));
    expect(live.talking).toBe("me");
    const [mine] = known().lines;
    expect(text()).toContain(mine.shown.text);
  });

  it("gives the strip the open card, the fact it is about and where its line began", () => {
    render(page());
    const lines = CALL.filter(({ at_ms }) => at_ms <= 5_000);
    give(...lines);
    const line = known().lines.find(({ facts }) => facts.length > 0)!;
    const card = cardOf("card-1", "amber", line.id, line.facts[0].id);
    give({ ...first, seq: lines.length + 1, type: "check.card", data: { card } });
    expect(live.call.card).toEqual(card);
    expect([live.fact, live.spoken]).toEqual([line.facts[0], line.lang]);
    expect(live.lineStart(line.id)).toBe(line.start_ms);
    give({ ...first, seq: lines.length + 2, type: "check.gone", data: { card_id: "card-1", reason: "closed" } });
    expect([live.call.card, live.fact, live.spoken]).toEqual([undefined, undefined, undefined]);
  });

  it("goes on while the window is closed, and stands at now when it opens again", () => {
    const window = render(page());
    give(...CALL.slice(0, 100));
    const before = shown().length;
    window.unmount();
    give(...CALL.slice(100, 400));
    expect(shown()).toEqual([]);
    render(page());
    // The first drawing already has them: nothing plays back.
    expect(live.time.ms).toBeGreaterThan(CALL[99].at_ms);
    expect(known().last).toBe(CALL[399].seq);
    act(() => void vi.advanceTimersByTime(200));
    expect(shown().length).toBeGreaterThan(before);
    expect(hand.asked.map(({ from }) => from)).toEqual([undefined]);
  });

  it("asks again for what is missing, and has every line once", () => {
    render(page());
    const whole = CALL.filter(({ seq }) => seq !== 60);
    act(() => void vi.advanceTimersByTime(3_000));
    give(...whole.slice(0, 200));
    expect(hand.asked.map(({ from }) => from)).toEqual([undefined, 60]);
    give(...CALL.slice(59));
    const ids = known().lines.map(({ id }) => id);
    expect(new Set(ids).size).toBe(ids.length);
    expect(known().last).toBe(CALL[CALL.length - 1].seq);
  });

  it("leaves nothing of a call when the next one begins", () => {
    render(page());
    give(says(1), ...CALL.slice(1, 200));
    const old = known().lines.map(({ shown: { text: words } }) => words);
    expect(old.length).toBeGreaterThan(5);
    // Straight after the last word of the first: no end was said.
    give({ ...first, call: "c_next", seq: 1, at_ms: 0, data: { ...stateOf({ app: "Zoom" }), sides: { me: { lang: "en" }, them: { lang: "ar", name: "Sara" } } } });
    expect(live).toMatchObject({ moment: "live", them: "Sara", app: "Zoom", talking: null, time: { ms: 0, running: true } });
    expect(shown()).toEqual([]);
    for (const words of old) expect(document.body.innerHTML).not.toContain(words);
    expect(text()).not.toContain("James");
  });
});

describe("a call that is not complete yet", () => {
  const parts = () => {
    CALL.slice(0, 300).forEach((message) => hand.newest().give(message));
    const { lines, call: { state, agreed }, last } = known();
    return snapshotParts(lines as LineRecord[], { call: state!, agreed }, { seq: last, at_ms: CALL[299].at_ms }, 4_000);
  };

  it("shows its newest lines at once, and says so only when the rest is late", () => {
    const all = parts();
    expect(all.length).toBeGreaterThan(2);
    follower.stop();
    hand = handCore();
    follower = follow(coreCall(hand.core));
    render(page());
    give(all[0]);
    const newest = all[0].data.lines[0];
    expect(text()).toContain(newest.shown.text);
    expect(live.catchingUp).toBe(false);
    act(() => void vi.advanceTimersByTime(LATE_MS));
    expect(live.catchingUp).toBe(true);
    give(...all.slice(1));
    act(() => void vi.advanceTimersByTime(LATE_MS));
    expect(live.catchingUp).toBe(false);
    expect(known().lines.length).toBe(all.reduce((sum, { data }) => sum + data.lines.length, 0));
  });

  it("says that the captions come back while they are away, and only during the call", () => {
    render(page());
    give(says(1, { state: "live", captions: "reconnecting" }));
    expect(live).toMatchObject({ catchingUp: true, captionsOn: true });
    give(says(2, { state: "live" }));
    expect(live.catchingUp).toBe(false);
    give(says(3, { state: "after", captions: "reconnecting" }));
    expect(live.catchingUp).toBe(false);
  });
});

it("a tap on \"right\" under a line that was cut goes to the core as the pick of its one reading, and nothing is painted for it", () => {
  const command = vi.spyOn(api, "madadCommand").mockResolvedValue(undefined);
  render(page());
  const heard = "We can pay 15% first and";
  const fact = { id: "them-1/f1", kind: "percent", value: 15, state: "not_checked", ears: 2, tries: 0, in_heard: [11, 14], in_shown: [11, 14], sound: [0, 1], readings: [{ value: 15, text: "15%", ears: 2 }] };
  const line = { id: "them-1", side: "them", n: 1, rev: 3, start_ms: 0, end_ms: 900, lang: "en", ears: 2, state: "not_checked", cut: true, heard: { text: heard }, shown: { text: heard, from: "ear1" }, facts: [fact] };
  give(says(1), { ...first, seq: 2, type: "line.settled", data: { line, changed: false } });
  fireEvent.click(document.querySelector(".mdg-right")!);
  expect(command.mock.calls).toEqual([[expect.objectContaining({ command: "fact.pick", call: first.call, data: { line_id: "them-1", fact_id: "them-1/f1", reading: 0 } })]]);
  expect(document.querySelector("[data-look=not_checked]")).toHaveTextContent("15%");
  command.mockRestore();
});

describe("what never gets out", () => {
  it("a card with a rule of the person's own comes whole, unlike on a web page: whether it may be seen is the strip's question", () => {
    const card = { id: "card-1", check: 6, level: "amber", title_key: "check.your_rule", vars: { rule: "RULE 40,000" }, proof: [{ kind: "rule", text: "RULE 40,000" }], why: { line_id: "me-1" }, since_ms: 0 } as unknown as CheckCard;
    render(page());
    give(says(1), { ...first, seq: 2, type: "check.card", data: { card } });
    expect(live.call.card).toEqual(card);
  });

  it("a mistake in the lines takes only the lines away, and nobody but the window's root hears of it", () => {
    const said = vi.spyOn(console, "error").mockImplementation(() => undefined);
    const onCaughtError = vi.fn();
    broken.lines = true;
    render(page(), { onCaughtError });
    give(says(1), ...CALL.slice(1, 100));
    expect(text()).toBe(word("window.crashedOften", "en"));
    expect(live).toMatchObject({ moment: "live", them: "James" });
    // React writes a caught mistake to the console by itself; that the root (main.tsx) says no word of it is proved on the
    // real page, by scripts/madadLive.mjs.
    expect(onCaughtError).toHaveBeenCalled();
    expect(said).not.toHaveBeenCalled();
    // Closed and opened again it draws anew.
    broken.lines = false;
    cleanup();
    render(page());
    expect(shown().length).toBeGreaterThan(0);
    said.mockRestore();
  });

  it("lines that broke in one call are there in the next one, in the same open window", () => {
    broken.lines = true;
    render(page(), { onCaughtError: () => undefined });
    give(says(1), ...CALL.slice(1, 100));
    expect(shown()).toEqual([]);
    // More words change nothing around the call: it is not tried again for each of them.
    broken.lines = false;
    give(...CALL.slice(100, 110));
    expect(shown()).toEqual([]);
    give(...CALL.slice(0, 100).map((message) => ({ ...message, call: "c_next" })));
    expect(shown().length).toBeGreaterThan(0);
    expect(text()).not.toContain(word("window.crashedOften", "en"));
  });

  it("no word of a call in the storage", () => {
    render(page());
    give(says(1), ...CALL.slice(1, 300));
    expect(JSON.stringify({ ...localStorage, ...sessionStorage })).toBe("{}");
  });
});

describe("a call that is only read and keeps nothing", () => {
  it("has the sentence to ask the other side with, and nothing that would send a word", () => {
    const reads = { moment: "live" as const, time: { ms: 70_000, running: true }, back: false };
    render(
      <LiveCall of={follower} reads={reads}>
        {(now) => <CallLines lang="en" them={now.them} stacked={false} choices={NORMAL} onChange={() => {}} />}
      </LiveCall>,
    );
    const facts = [{ id: "f", kind: "word", value: "ship", state: "unsure", ears: 1, tries: 3, in_heard: [0, 4], in_shown: [0, 4], sound: [0, 1], readings: [] }];
    const line = { id: "them-1", side: "them", n: 1, rev: 1, start_ms: 60_000, end_ms: 61_000, lang: "en", ears: 2, state: "unsure", heard: { text: "ship it" }, shown: { text: "ship it", from: "ear1" }, translation: null, facts };
    give(says(1, { state: "live", checks: "on" }), { ...first, seq: 2, type: "line.settled", data: { line, changed: false } });
    expect(document.querySelectorAll(".mdg-ask")).toHaveLength(1);
    expect(document.querySelectorAll(".mdg-again:not(.mdg-ask), .mdg-name")).toHaveLength(0);
  });
});

describe("Add this name", () => {
  /** The call up to its first finished line, with this person. */
  const until = CALL.findIndex(({ type }) => type === "line.settled") + 1;
  const begins = (file_id?: string) => CALL.slice(0, until).map((one) => (one.type === "call.state" ? says(one.seq, { state: "live", file_id }) : one));
  const next = (change: Partial<CallState>) => says(CALL[until - 1].seq + 1, change);
  /** The offer of the newest line, reached with the keyboard: this page draws no letters that could be pressed. */
  const adds = async (name: string) => {
    fireEvent.click([...document.querySelectorAll<HTMLElement>(".mdg-name")].pop()!);
    fireEvent.change(document.querySelector(".mdg-label input")!, { target: { value: name } });
    await act(async () => void fireEvent.submit(document.querySelector(".mdg-card form")!));
  };

  it("goes to the list of the person the call is with now, and to nobody else's", async () => {
    const add = vi.spyOn(api, "madadNameAdd").mockImplementation((_call, _file, name) => Promise.resolve({ name, in_call: true }));
    render(page());
    give(...begins("p_james"));
    await adds("Zentrix");
    expect(add.mock.calls).toEqual([[first.call, "p_james", "Zentrix"]]);
    // Our user picks somebody else in the middle of the call: the next name is that person's.
    act(() => void fireEvent.keyDown(document.body, { key: "Escape" }));
    give(next({ state: "live", file_id: "p_sara" }));
    await adds("Orbitalis");
    expect(add.mock.calls[1]).toEqual([first.call, "p_sara", "Orbitalis"]);
    add.mockRestore();
  });

  it("asks nothing of the server while nobody is picked, and is gone when the call is over", () => {
    const add = vi.spyOn(api, "madadNameAdd");
    render(page());
    give(...begins());
    fireEvent.click(document.querySelector(".mdg-name")!);
    expect(document.querySelector(".mdg-card input")).toBeNull();
    expect(text()).toContain(word("names.person", "en"));
    give(next({ state: "after" }));
    expect(document.querySelector(".mdg-name")).toBeNull();
    expect(add).not.toHaveBeenCalled();
    add.mockRestore();
  });
});
