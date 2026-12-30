import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterAll, afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { callsOf, Channel, flushAsync, resetTauriMock, respondAll } from "../../test/tauri";
import { KEPT_KEY } from "../adjust/choices";
import type { CallFacts } from "../../lib/ipc";
import type { CallEvent, CheckCard } from "../store/events";
import { theCall } from "../live/LiveCall";
import { cardOf, fastCall } from "../store/testCall";
import { word } from "../words";
import { CallFrame, SmallBar } from "./index";
import { PRIVACY } from "./privacy";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

/** The page follows the call once, whichever test here opens the window first, and `resetTauriMock` forgets how. */
let line: (typeof Channel.instances)[number] | undefined;
const theLine = () => (line ??= Channel.instances[0]);

beforeEach(() => {
  resetTauriMock();
  respondAll({ madad_follow: undefined, call_facts: null });
});

const button = (name: string | RegExp) => screen.getByRole("button", { name });
afterEach(() => { theLine(); vi.unstubAllGlobals(); delete document.documentElement.dataset.platform; });
// The window's call lives as long as its page, and here the page goes while a moment of the last call may still run.
afterAll(() => theCall().stop());

describe("the parts that the call window's pages load", () => {
  it("close and small bar only close the window, and the middle button enlarges it", () => {
    const [onClose, onEnlarge] = [vi.fn(), vi.fn()];
    render(<CallFrame onClose={onClose} onEnlarge={onEnlarge} />);
    fireEvent.click(button("Close this window"));
    fireEvent.click(button("Small bar"));
    expect([onClose.mock.calls.length, onEnlarge.mock.calls.length]).toEqual([2, 0]);
    fireEvent.click(button("Make bigger"));
    expect([onClose.mock.calls.length, onEnlarge.mock.calls.length]).toEqual([2, 1]);
  });

  it("says of every button that needs a call that one has to come first, and names both sides", () => {
    const { container } = render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    // For all of these a call has to come first, and that is what they say.
    for (const name of ["Languages", "Your voice", "Their voice", "Captions", "Mark"]) {
      const b = button(name);
      expect(b.getAttribute("aria-disabled"), name).toBe("true");
      expect(document.getElementById(b.getAttribute("aria-describedby")!)!.textContent, name).toBe(word("L.needCall", "en"));
      fireEvent.click(b);
    }
    expect(screen.queryByRole("dialog")).toBeNull();
    fireEvent.click(button("Adjust"));
    expect(screen.getByRole("dialog")).toBeTruthy();
    expect(container.querySelectorAll('button[aria-disabled="true"]').length).toBeGreaterThan(5);
  });

  it("wears the window's own theme on the small bar too", () => {
    localStorage.setItem(KEPT_KEY, JSON.stringify({ theme: "light" }));
    document.documentElement.dataset.theme = "dark";
    const { unmount } = render(<SmallBar news={{ paused: false, why: "closed" }} onOpen={() => {}} />);
    expect(document.documentElement.dataset.theme).toBe("light");
    unmount();
    localStorage.clear();
  });

  it("draws no window buttons on a Mac, where the system's own stand above the page", () => {
    document.documentElement.dataset.platform = "macos";
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    for (const name of [/^Close this window/, "Small bar", "Make bigger"]) expect(screen.queryByRole("button", { name })).toBeNull();
  });

  it("never says private before the core has proved it", () => {
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    expect(button("Not checked yet")).toBeTruthy();
    expect(screen.queryByText("Only you can see this")).toBeNull();
  });

  it("says Private in a word in a side view of 380 px, and gives the word up only while the sign of a yes stands beside it", async () => {
    vi.stubGlobal("innerWidth", 380);
    vi.stubGlobal("innerHeight", 860);
    const at = new Date(2026, 11, 28, 16, 20).getTime();
    const reads = { moment: "live", run: 1, says: null, asks: false, back: false, untranslated: false, refused: false, yesAt: at, elapsedMs: 0, offered: true };
    const nobody = { call_facts: { side: true, onTop: false, shown: false, line: "private", lineWords: "", staysPrivate: true }, call_yes: { step: null, given: null }, read_only: { ...reads, moment: "off", yesAt: null } };
    const told: [string, object, number][] = [
      ["no yes yet", {}, 0], ["a recording after a yes", { call_yes: { step: null, given: { kind: "recording", pressedAt: at } } }, 1],
      ["read only, not begun", { read_only: { ...reads, moment: "before", yesAt: null } }, 0], ["read only after a yes", { read_only: reads }, 1],
    ];
    for (const [name, answers, signs] of told) {
      respondAll({ ...nobody, ...answers });
      const page = render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
      await act(flushAsync);
      expect(document.querySelectorAll(".mdy-sign"), name).toHaveLength(signs);
      expect(document.querySelector(".mdf-sign[data-tone]")!.textContent, name).toBe(signs ? "" : word("side.private", "en"));
      page.unmount();
    }
  });

  it("says on the small bar what the recording does, also after the window failed while paused", () => {
    const says = (paused: boolean, why: "closed" | "failed" | "away") => {
      const { unmount } = render(<SmallBar news={{ paused, why }} onOpen={() => {}} />);
      const text = screen.getByRole("status").textContent;
      unmount();
      return text;
    };
    expect(says(false, "closed")).toBe("Window closed. Recording continues.");
    expect(says(true, "closed")).toBe("Window closed. Recording is paused.");
    expect(says(false, "failed")).toBe("Recording continues. Open the window again to see the captions.");
    expect(says(true, "failed")).toBe("Window closed. Recording is paused.");
    // The window is on its way: nothing has to be pressed for it.
    expect(says(false, "away")).toBe("Recording continues. Captions are back in a moment.");
    // Nobody closed it.
    expect(says(true, "away")).toBe("Recording is paused. Nothing is written.");
  });
});

describe("the call that this computer records", () => {
  const CALL = fastCall({ minutes: 1, facts: true });
  const shown = () => document.querySelectorAll(".mdw-line").length;
  const paint = () => new Promise((done) => setTimeout(done, 200));

  // The page has one call for as long as it lives, so this is one test from its first message to the next call.
  it("fills the frame: the state, the time, the names and the lines; closed it goes on, and the next call leaves nothing of it", async () => {
    // Wide enough for the name of the app: a narrower frame leaves it out.
    vi.stubGlobal("innerWidth", 1440);
    const page = render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    await flushAsync();
    expect(screen.getByText(word("L.none", "en"))).toBeTruthy();
    expect(callsOf("madad_command")).toEqual([]);
    const core = theLine()!;
    const [first] = CALL;
    if (first.type !== "call.state") throw new Error("a call says first how it stands");
    const state = { ...first.data, checks: "paused" as const, app: "Google Meet", sides: { ...first.data.sides, them: { lang: "ar", name: "James" } } };
    const hear = (messages: readonly unknown[]) => act(async () => { messages.forEach((message) => core.onmessage(message)); await paint(); });
    await hear([{ ...first, data: state }, ...CALL.slice(1, 20)]);
    expect(screen.getByText(word("L.rec", "en"))).toBeTruthy();
    expect(screen.getByText("Google Meet")).toBeTruthy();
    expect(screen.getAllByText("James").length).toBeGreaterThan(0);
    expect(document.querySelector(".mdf-time")?.textContent).toMatch(/^0:\d\d$/);
    // The relay is not there: nothing is checked, and the strip says so.
    const cards = () => document.querySelector(".mdf-strip-cards")?.textContent;
    expect(cards()).toContain(word("strip.noChecks", "en"));
    await hear(CALL.slice(20, 200));
    expect(cards()).toContain("This changed in the same call");
    const lines = shown();
    expect(lines).toBeGreaterThan(5);

    page.unmount();
    await hear(CALL.slice(200, 400));
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    await hear([]);
    expect(shown()).toBeGreaterThan(lines);

    await hear([{ ...first, call: "c_next", data: { ...state, sides: { ...state.sides, them: { lang: "ar", name: "Sara" } } } }]);
    expect(shown()).toBe(0);
    expect(document.body.textContent).not.toContain("James");
    expect(screen.getAllByText("Sara").length).toBeGreaterThan(0);

    // A card that cannot be drawn takes only the strip away, until the next one comes. Both guards tell React's root, and
    // what that writes down is main.tsx's.
    const said = vi.spyOn(console, "error").mockImplementation(() => undefined);
    const next = (seq: number, type: string, data: unknown) => ({ ...first, call: "c_next", seq, type, data });
    await hear([next(2, "check.card", { card: { ...cardOf("card-1", "amber", "me-1"), vars: {} } })]);
    expect(cards()).toBe("");
    expect(button("Close this window. Recording continues.")).toBeTruthy();
    expect(screen.getAllByText("Sara").length).toBeGreaterThan(0);
    await hear([next(3, "check.gone", { card_id: "card-1", reason: "closed" })]);
    expect(cards()).toContain(word("strip.noChecks", "en"));
    said.mockRestore();

    // The sign says how the window is now. What is only for the user needs a window that stays so.
    const riyals = (value: number) => ({ kind: "amount", value, unit: "SAR" });
    await hear([next(4, "check.card", { card: { ...cardOf("card-2", "amber", "me-1"), vars: { agreed: riyals(5000), now: riyals(4000) }, proof: [{ kind: "rule", rule_id: "r-1", text: "Never under 4,500" }] } })]);
    for (const staysPrivate of [false, true]) {
      cleanup();
      respondAll({ call_facts: { side: false, onTop: false, shown: false, line: "private", lineWords: "", staysPrivate } });
      render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
      await flushAsync();
      await hear([]);
      expect(screen.getAllByText("Only you can see this").length).toBeGreaterThan(0);
      expect(cards()).not.toBe("");
      expect(/5,?000|4,?500/.test(cards()!), `${staysPrivate}: ${cards()}`).toBe(staysPrivate);
    }
  });
});

describe("the strip in the call", () => {
  const ROOT = join(dirname(fileURLToPath(import.meta.url)), "../../../..");
  const story = readFileSync(join(ROOT, "tools/madad-pretend-call/calls/story-en.jsonl"), "utf8").split("\n").filter(Boolean).slice(1).map((line) => JSON.parse(line) as CallEvent);
  const paint = () => new Promise((done) => setTimeout(done, 200));
  const hear = (messages: readonly unknown[]) => act(async () => { messages.forEach((message) => theLine()!.onmessage(message)); await paint(); });
  const cards = () => document.querySelector(".mdf-strip-cards")!;
  const press = (name: string | RegExp) => fireEvent.click(button(name));

  it("gives every press to the core as a command of this call, and paints nothing for it by itself", async () => {
    respondAll({ madad_command: undefined, madad_hear_ready: { cannot: null, levels: [] }, madad_hear: null });
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    let seq = 0;
    const until = (at_ms: number) => { const next = story.filter((message) => message.seq > seq && message.at_ms <= at_ms); seq = next[next.length - 1].seq; return hear(next); };
    const told = () => callsOf("madad_command").map(({ command }) => command as { command: string; command_id: string; call: string; data: unknown });

    await until(200_000);
    const level = (name: string) => screen.getByRole("radio", { name });
    fireEvent.click(level("Every line"));
    expect([level("Every line"), level("When needed")].map((one) => one.getAttribute("aria-checked"))).toEqual(["false", "true"]);
    const field = screen.getByRole<HTMLInputElement>("textbox", { name: /^Write in Arabic/ });
    fireEvent.change(field, { target: { value: "ماذا عن الضريبة؟" } });
    fireEvent.submit(field.form!);

    await until(297_000);
    press("50%");
    press("Not important");
    press("Say it another way");
    // Its sound is not a command of the call.
    press("Hear it again");
    await act(flushAsync);
    expect(callsOf("madad_hear").map(({ proof }) => proof)).toEqual([expect.objectContaining({ kind: "this_call", said_by: "them" })]);
    const asked = cards().textContent;
    await hear([]);
    expect(cards().textContent).toBe(asked);

    await until(326_500);
    fireEvent.click(cards().querySelector("button.mdc-day")!);
    expect(told().map(({ command, data }) => [command, data])).toEqual([
      ["level.set", { level: "every_line" }],
      ["say.ask", { text: "ماذا عن الضريبة؟" }],
      ["fact.pick", { line_id: "them-6", fact_id: "them-6/f3", reading: expect.any(Number) }],
      ["card.not_important", { card_id: "card-2" }],
      ["say.another", { id: "say-2" }],
      ["card.day", { card_id: "card-3", date: "2027-01-11" }],
    ]);
    expect(new Set(told().map(({ call }) => call))).toEqual(new Set(["c_story_en"]));
    expect(new Set(told().map(({ command_id }) => command_id)).size).toBe(6);

    // Without the relay nobody writes another sentence, and what the core does itself goes on.
    const state = story.filter((message) => message.type === "call.state" && message.seq <= seq).pop()!.data;
    await hear([{ ...story[0], seq: seq + 1, data: { ...state, checks: "paused" } }]);
    for (const [name, off] of [["Say it another way", "true"], ["Not important", null]] as const) expect(button(name).getAttribute("aria-disabled"), name).toBe(off);
    expect(cards().querySelector("button.mdc-day")).toBeNull();

    // The next call: a press names that one. Its level is the core's again.
    await hear([{ ...story[0], call: "c_next_strip", seq: 1, data: { ...state, state: "live", level: "every_line" } }]);
    expect(level("Every line").getAttribute("aria-checked")).toBe("true");
    fireEvent.click(level("Captions only"));
    expect(told().pop()).toMatchObject({ command: "level.set", call: "c_next_strip", data: { level: "captions" } });
  });

  it("asks for a line again with the button under it: this call, this line, and only while the call goes on and its sound is there", async () => {
    respondAll({ madad_command: undefined });
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    const call = "c_again";
    const line = (n: number, start_ms: number) => ({ id: `them-${n}`, side: "them", n, rev: 1, start_ms, end_ms: start_ms + 900, lang: "en", ears: 2, state: "clear", heard: { text: "I can pay 15% first." }, shown: { text: "I can pay 15% first.", from: "ear1" }, facts: [] });
    let seq = 0;
    const message = (type: string, at_ms: number, data: unknown) => ({ ...story[0], call, seq: ++seq, type, at_ms, data });
    const state = (change: object) => ({ ...story[0].data, state: "live", checks: "on", ...change });
    const wishes = () => callsOf("madad_command").map(({ command }) => command as { command: string; call: string; data: unknown }).filter(({ command }) => command === "line.listen_again");
    const askers = () => [...document.querySelectorAll<HTMLElement>(".mdg-again")];

    // The first line began 90 seconds ago: the relay may not have its sound any more.
    await hear([message("call.state", 0, state({})), message("line.settled", 2_000, { line: line(1, 1_000), changed: false }), message("line.settled", 91_000, { line: line(2, 90_000), changed: false })]);
    expect(askers().map((one) => one.closest(".mdw-line")!.textContent?.includes("15%"))).toEqual([true]);
    fireEvent.click(askers()[0]);
    fireEvent.click(askers()[0]);
    expect(wishes()).toEqual([expect.objectContaining({ command: "line.listen_again", call, data: { line_id: "them-2" } })]);

    // Nobody listens without the checks, and after the call.
    for (const off of [{ checks: "paused" }, { state: "after" }]) {
      await hear([message("call.state", 92_000, state({}))]);
      expect(askers()).toHaveLength(1);
      await hear([message("call.state", 92_000, state(off))]);
      expect(askers(), JSON.stringify(off)).toHaveLength(0);
    }
  });

  it("says that the suggested answers are used up and asks for none any more, until the next call", async () => {
    respondAll({ madad_command: undefined });
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    const [first] = story;
    if (first.type !== "call.state") throw new Error("a call says first how it stands");
    let seq = 0;
    const state = (call: string, more: object = {}) => hear([{ ...first, call, seq: ++seq, data: { ...first.data, state: "live", checks: "on", ...more } }]);
    const field = () => screen.queryByRole<HTMLInputElement>("textbox", { name: /^Write in Arabic/ });
    await state("c_used");
    await hear([{ ...story.find(({ type }) => type === "line.settled")!, call: "c_used", seq: ++seq }]);
    fireEvent.change(field()!, { target: { value: "When can they start?" } });
    fireEvent.submit(field()!.form!);
    await state("c_used", { sentences: "off", sentences_why: "used_up" });
    expect(cards().textContent).toContain("Suggested answers are used up for this call. Captions and checks go on.");
    expect([field(), screen.queryByRole("button", { name: "Help me answer" })]).toEqual([null, null]);
    expect(callsOf("madad_command")).toHaveLength(1);
    seq = 0;
    await state("c_after_used");
    expect(cards().textContent).not.toContain("used up");
    expect(field()).not.toBeNull();
  });

  it("says that the checks are used up, takes it back when there are more, and knows nothing of it in the next call", async () => {
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    const [first] = story;
    if (first.type !== "call.state") throw new Error("a call says first how it stands");
    let seq = 0;
    const state = (call: string, more: object = {}) => hear([{ ...first, call, seq: ++seq, data: { ...first.data, state: "live", checks: "on", ...more } }]);
    await state("c_checks", { checks: "paused", checks_why: "used_up" });
    expect(cards().textContent).toContain("Checks are used up for this call. The captions go on.");
    await state("c_checks");
    expect(cards().textContent).not.toContain("used up");
    await state("c_checks", { checks: "paused", checks_why: "used_up" });
    seq = 0;
    await state("c_after_checks");
    expect(cards().textContent).not.toContain("used up");
  });

  it("keeps nothing half written for another call or another customer, and all of it while only the file is found", async () => {
    respondAll({ madad_command: undefined });
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    const [first] = story;
    if (first.type !== "call.state") throw new Error("a call says first how it stands");
    let seq = 0;
    const state = (call: string, file_id?: string) => hear([{ ...first, call, seq: ++seq, data: { ...first.data, state: "live", checks: "on", level: "every_line", file_id } }]);
    const field = () => screen.getByRole<HTMLInputElement>("textbox", { name: /^Write in Arabic/ });
    const write = (value: string) => fireEvent.change(field(), { target: { value } });
    const asked = () => callsOf("madad_command").map(({ command }) => command as { command: string; call: string; data: unknown }).filter(({ command }) => command === "say.ask").pop();

    await state("c_half_a");
    write("Half a question about James");
    await state("c_half_a", "p_james");
    expect(field().value).toBe("Half a question about James");
    await state("c_half_a");
    await state("c_half_a", "p_sara");
    expect(field().value).toBe("");

    // The first call ends with a deal that still stands there, so the strip is never away between the two.
    write("Half a question about Sara");
    await hear([{ ...first, call: "c_half_a", seq: ++seq, type: "agreed.changed", data: story.filter(({ type }) => type === "agreed.changed").pop()!.data }]);
    seq = 0;
    await state("c_half_b", "p_sara");
    expect(field().value).toBe("");
    // Help is asked for once somebody said something in the new call.
    await hear([{ ...story.find(({ type }) => type === "line.settled")!, call: "c_half_b", seq: ++seq }]);
    fireEvent.submit(field().form!);
    expect(asked()).toBeUndefined();
    write("What about the pages?");
    fireEvent.submit(field().form!);
    expect(asked()).toMatchObject({ call: "c_half_b", data: { text: "What about the pages?" } });
  });

  // D-25 of the security demands: every kind of window, every choice of the person, with and without a refused flag.
  it.each([[1440, 900], [1024, 620], [420, 860]])("shows a rule of the user only where the system left the window out of screen shares, and it stays so (%i x %i)", async (width, height) => {
    const [first] = story;
    if (first.type !== "call.state") throw new Error("a call says first how it stands");
    const rule = { kind: "rule", rule_id: "r-1", text: "Never under 4,500" } as const;
    const sar = (value: number) => ({ kind: "amount", value, unit: "SAR" }) as const;
    const card = { ...cardOf("card-1", "amber", "them-1"), vars: { agreed: sar(5000), now: sar(4000) }, proof: [rule] } as CheckCard;
    const say = { id: "say-1", purpose: "reply", lang: "en", text: "We can not go under 4,500.", why: { line_id: "them-1" }, sources: [rule] };
    const message = (seq: number, type: string, data: unknown) => ({ ...first, call: `c_rules_${width}`, seq, type, data });
    await hear([message(1, "call.state", { ...first.data, state: "live", checks: "on" }), message(2, "check.card", { card }), message(3, "say.text", say)]);
    const lines = Object.keys(PRIVACY).filter((kind) => kind !== "web") as CallFacts["line"][];
    vi.stubGlobal("innerWidth", width);
    vi.stubGlobal("innerHeight", height);
    let shownIn = 0;
    for (const line of [null, ...lines]) {
      for (const staysPrivate of [true, false, undefined]) {
        for (const choices of [{ check: true, say: true }, { check: true, say: false }, { check: false, say: true }, { check: false, say: false }]) {
          localStorage.setItem(KEPT_KEY, JSON.stringify(choices));
          respondAll({ call_facts: line && ({ side: width === 420, onTop: false, shown: false, line, lineWords: "", staysPrivate } satisfies { [K in keyof CallFacts]: CallFacts[K] | undefined }) });
          const page = render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
          await flushAsync();
          // The low strip is one line: what it holds stands in what it opens.
          for (const row of page.container.querySelectorAll<HTMLElement>(".mds-row > button")) fireEvent.click(row);
          const shows = /4,?500|5,?000|4,?000/.test(document.body.textContent ?? "");
          const mine = line === "private" && staysPrivate === true;
          expect(shows, JSON.stringify({ line, staysPrivate, choices })).toBe(mine && (choices.check || choices.say));
          shownIn += Number(shows);
          page.unmount();
        }
      }
    }
    expect(shownIn).toBe(3);
    const { container } = render(<SmallBar news={{ paused: false, why: "closed" }} onOpen={() => {}} />);
    expect(container.textContent).not.toMatch(/\d/);
    localStorage.clear();
  }, 90_000);
});

const shownLines = () => document.querySelectorAll(".mdw-line").length;

describe("the side panel and the page before a call", () => {
  const ROOT = join(dirname(fileURLToPath(import.meta.url)), "../../../..");
  const story = readFileSync(join(ROOT, "tools/madad-pretend-call/calls/story-en.jsonl"), "utf8").split("\n").filter(Boolean).slice(1).map((line) => ({ ...(JSON.parse(line) as CallEvent), call: "c_side" }) as CallEvent);
  const paint = () => new Promise((done) => setTimeout(done, 200));
  const hear = (messages: readonly unknown[]) => act(async () => { messages.forEach((message) => theLine()!.onmessage(message)); await paint(); });
  const panel = () => document.querySelector(".mdf-panel")!;
  const facts = (staysPrivate: boolean) => ({ side: false, onTop: false, shown: false, line: "private", lineWords: "", staysPrivate });

  it("goes with the call: before it what is known, then the file, the question with its answer, and the proof of a card", async () => {
    vi.stubGlobal("innerWidth", 1440);
    respondAll({ call_facts: facts(true), call_goal: "A signed offer", call_goal_set: undefined, madad_command: undefined });
    const page = render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    await flushAsync();
    let seq = 0;
    const until = (at_ms: number) => { const next = story.filter((message) => message.seq > seq && message.at_ms <= at_ms); seq = next[next.length - 1].seq; return hear(next); };

    await until(2_500);
    expect(document.querySelector(".mdp")!.textContent).toMatch(/Before you talk to James.*Website: 5,000 SAR.*First payment/);
    expect(screen.getByRole<HTMLInputElement>("textbox", { name: /What do you want from this call/ }).value).toBe("A signed offer");
    expect(document.querySelector(".mdf-strip-cards")!.textContent).not.toMatch(/Nothing to fix|Help me answer/);
    // Who this call is with, and still no way to change it.
    expect(document.querySelector(".mdf-top")!.textContent).toContain("James");

    await until(200_000);
    expect(document.querySelector(".mdp")).toBeNull();
    expect(shownLines()).toBeGreaterThan(0);
    fireEvent.click(button("File"));
    expect(panel().textContent).toMatch(/Website.*5,000/);

    const field = screen.getByRole<HTMLInputElement>("textbox", { name: /^Write in Arabic/ });
    fireEvent.change(field, { target: { value: "Is VAT in the price?" } });
    fireEvent.submit(field.form!);
    fireEvent.click(button("Ask"));
    expect(panel().textContent).toContain("Is VAT in the price?");

    await until(259_000);
    fireEvent.click(document.querySelector<HTMLButtonElement>(".mdf-strip-cards button[aria-label^='Hear it']")!);
    expect(panel().textContent).toContain("Five thousand for the website is fine.");
    // Its page waits under the proof, unseen.
    expect(panel().querySelector(".mdx-ask")!.closest("[hidden]")).toBeTruthy();
    fireEvent.click(button("Close the proof"));

    const { command_id } = callsOf("madad_command").map(({ command }) => command as { command: string; command_id: string }).find(({ command }) => command === "say.ask")!;
    const answer = (JSON.parse(readFileSync(join(ROOT, "docs/madad-samples/say.text-answer-to-our-user.json"), "utf8")) as CallEvent).data;
    await hear([{ ...story[0], seq: (seq += 1), type: "say.text", data: { ...answer, id: "say-mine", command_id } }]);
    expect(panel().querySelectorAll(".mdx-question")).toHaveLength(1);
    expect(panel().querySelector(".mdx-question")!.textContent).toMatch(/Is VAT in the price\?.*15%/);

    // The next call is with James again: nothing that was asked in this one stands there.
    await hear([{ ...story[0], call: "c_side_next", seq: 1 }]);
    expect(document.body.textContent).not.toMatch(/Is VAT in the price|Five thousand for/);
    page.unmount();
  }, 30_000);

  it("gives a narrow window's room to the page before a call, in the side view and at large text: two empty places would take half of it", async () => {
    for (const [width, side, room] of [[430, true, 0], [430, false, 0], [1440, false, 1]] as const) {
      vi.stubGlobal("innerWidth", width);
      respondAll({ call_facts: { ...facts(true), side }, call_goal: "" });
      const page = render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
      await flushAsync();
      await hear([{ ...story[0], call: `c_before_${width}_${side}`, seq: 1 }]);
      expect(document.querySelector(".mdp")).toBeTruthy();
      expect(document.querySelectorAll(".mdf-strip")).toHaveLength(room);
      page.unmount();
    }
  });
});

describe("the deal in the call", () => {
  const ROOT = join(dirname(fileURLToPath(import.meta.url)), "../../../..");
  const story = readFileSync(join(ROOT, "tools/madad-pretend-call/calls/story-en.jsonl"), "utf8").split("\n").filter(Boolean).slice(1).map((line) => ({ ...(JSON.parse(line) as CallEvent), call: "c_deal" }) as CallEvent);
  const paint = () => new Promise((done) => setTimeout(done, 200));
  const hear = (messages: readonly unknown[]) => act(async () => { messages.forEach((message) => theLine()!.onmessage(message)); await paint(); });
  const page = () => document.querySelector<HTMLElement>(".mdf-proof");

  it("is read back from the bottom bar, step by step, and the keyboard goes back to the button that started it", async () => {
    vi.stubGlobal("innerWidth", 1440);
    respondAll({ madad_command: undefined, madad_card: null });
    const view = render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    let seq = 0;
    const until = (at_ms: number) => { const next = story.filter((message) => message.seq > seq && message.at_ms <= at_ms); seq = next[next.length - 1].seq; return hear(next); };
    const told = () => callsOf("madad_command").map(({ command }) => command as { command: string; call: string; data: unknown }).map(({ command, call, data }) => [command, call, data]);

    await until(547_800);
    const start = button("Read back");
    start.focus();
    fireEvent.click(start);
    expect(told()).toEqual([["agreed.read_back", "c_deal", {}]]);
    expect(page()!.textContent).toContain(word("L.agTitle", "en"));

    await until(551_000);
    // The keyboard is on the page, and stays there when its button goes.
    expect(document.activeElement).toBe(page());
    const said = button("I said it");
    said.focus();
    fireEvent.click(said);
    expect(told().slice(1)).toEqual([["agreed.i_said_it", "c_deal", {}]]);
    await until(561_000);
    expect(page()!.textContent).toMatch(/Waiting for .*James.*yes/);
    expect(page()!.contains(document.activeElement)).toBe(true);
    // Two ears listen: only they can hear the yes.
    expect(screen.queryByRole("button", { name: "I heard the yes" })).toBeNull();

    await until(575_000);
    expect(page()!.textContent).toContain("Both sides said yes at 11:09 AM.");
    expect(button("Send on WhatsApp").getAttribute("aria-disabled")).toBe("true");
    fireEvent.keyDown(page()!, { key: "Escape" });
    expect(page()).toBeNull();
    expect(document.activeElement).toBe(start);
    // It stands in its tab from now on.
    fireEvent.click(button("Agreed"));
    expect(document.querySelector(".mdf-panel-body")!.textContent).toContain("Both sides said yes at 11:09 AM.");
    view.unmount();
  }, 30_000);
});

describe("the two buttons after a call", () => {
  it("open its recording in the main window, and close this one; a call of which nothing is kept has no recording to open", async () => {
    const answer = { kept: true, state: "ready", file: null, steps: [], open: [], learned: [] };
    respondAll({ madad_after: answer, madad_filing: null, madad_people: [], call_goal: "", madad_open_recording: undefined });
    const onClose = vi.fn();
    const [first] = fastCall({ minutes: 1, facts: true });
    render(<CallFrame onClose={onClose} onEnlarge={() => {}} />);
    const over = (call: string, seq: number) => act(async () => {
      theLine()!.onmessage({ ...first, call, seq, data: { ...first.data, state: "after" } });
      await new Promise((done) => setTimeout(done, 200));
    });
    await over("c_over", 1);
    fireEvent.click(button("Open recording"));
    expect(callsOf("madad_open_recording")).toEqual([{ call: "c_over" }]);
    expect(onClose).not.toHaveBeenCalled();
    fireEvent.click(button("Done"));
    expect(onClose).toHaveBeenCalledTimes(1);

    respondAll({ madad_after: { ...answer, kept: false } });
    await over("c_read", 1);
    expect(screen.queryByRole("button", { name: "Open recording" })).toBeNull();
    expect(button("Done")).toBeTruthy();
  });

  it.each(["in the same call", "in a later call"])("give way to Send while the version on the screen is not sent, whatever came back for the one before: made %s", async (where) => {
    vi.stubGlobal("innerWidth", 1440);
    const at = "2026-12-25T08:30:00+00:00";
    const page = { state: "open", sent: { version: 1, at: "2026-12-25T08:20:00+00:00" }, first_yes: { version: 1, at }, answers: [{ version: 1, answer: "yes", words: null, at }] };
    const saved = (version: number) => ({ agreement: "01J00000000000000000000000", version, langs: ["en"], agreed_at: `2026-12-25T08:1${version}:00.000000Z`, taken_back: false, page });
    respondAll({ madad_command: undefined, madad_after: { kept: true, state: "ready", file: null, steps: [], open: [], learned: [] }, madad_filing: null, madad_people: [], call_goal: "", madad_card: saved(1) });
    const [first] = fastCall({ minutes: 1, facts: true });
    const view = render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    let seq = 0;
    const hear = (call: string, ...messages: object[]) => act(async () => {
      messages.forEach((message) => theLine()!.onmessage({ ...first, call, seq: ++seq, ...message }));
      await new Promise((done) => setTimeout(done, 200));
    });
    const now = (state: "live" | "after") => ({ data: { ...first.data, state, file_id: "p_james" } });
    const names = { en: "Website", ar: "Website", ur: "Website" };
    const deal = (version: number) => ({ type: "agreed.changed", data: { state: "agreed", agreed_at: `2026-12-25T11:1${version}:00+03:00`, file_id: "p_james", items: [{ id: "ag-1", version, topic: { id: "t", names }, deal: { value: { kind: "amount", value: 4000 + 500 * version, unit: "SAR" }, proof: [] } }] } });
    const strong = (name: string) => /--main\b/.test(button(name).className);
    const shown = () => ({
      ready: screen.queryByText(word("L.cardS", "en")) !== null, done: document.querySelectorAll(".mdp-three > li[data-done]").length, next: document.querySelector(".mdp-three > [aria-current]")?.textContent,
      send: strong("Send on WhatsApp"), end: strong("Done"),
    });
    await hear(`c_first_${where}`, now("live"), deal(1), now("after"));
    expect(shown()).toEqual({ ready: false, done: 3, next: undefined, send: false, end: true });

    respondAll({ madad_card: saved(2) });
    if (where === "in a later call") { seq = 0; await hear(`c_later_${where}`, now("live"), deal(2), now("after")); } else await hear(`c_first_${where}`, deal(2));
    expect(shown()).toEqual({ ready: true, done: 0, next: expect.stringContaining(word("after.step1", "en")), send: true, end: false });
    view.unmount();
  });
});
