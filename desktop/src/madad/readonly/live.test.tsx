// "Read only, keep nothing" in the whole call window, against a pretend core: from the choice to the end, and what never stands in the window.
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { CallYes, ReadOnlyDoes, ReadOnlyFacts } from "../../lib/ipc";
import { callsOf, Channel, emitEvent, fail, flushAsync, resetTauriMock, respondAll, respondWith } from "../../test/tauri";
import { CallFrame } from "../frame";
import { NO_CALL_MS } from "../pages/live";
import { fastCall } from "../store/testCall";
import { word, type WordKey } from "../words";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const OFF: ReadOnlyFacts = { moment: "off", run: 0, says: null, asks: false, back: false, untranslated: false, refused: false, yesAt: null, elapsedMs: 0, offered: true };
const NO_YES: CallYes = { step: null, given: null };
const RECORD_ASKS: CallYes = { step: { kind: "recording", answers: [{ question: "record_and_translate", yes: false }], refused: false, stopped: false, why: null }, given: null };
const w = (key: WordKey) => word(key, "en");
/** What the assistant reads: nothing of a call that is read only. */
const READS = word("L.reads", "en", { assistant: w("brand.assistant") });

let core: ReadOnlyFacts;
const DOES: Partial<Record<ReadOnlyDoes, (now: ReadOnlyFacts) => ReadOnlyFacts>> = {
  choose: (now) => ({ ...OFF, moment: "before", run: now.run + 1 }),
  yes: (now) => ({ ...now, says: "opening", yesAt: new Date(2026, 11, 28, 16, 20).getTime() }),
  no: (now) => ({ ...now, refused: true }),
  ask_again: (now) => ({ ...now, refused: false }),
  pause: (now) => ({ ...now, moment: "paused" }),
  go_on: (now) => ({ ...now, moment: "live" }),
  end: (now) => ({ ...OFF, run: now.run, says: now.moment === "before" ? null : "over" }),
  keep_reading: (now) => ({ ...now, asks: false }),
  stop_and_record: (now) => ({ ...OFF, run: now.run, says: "over" }),
};
const asked = () => callsOf("read_only").map((a) => a?.does).filter((does) => does !== "look");
const news = (now: Partial<ReadOnlyFacts>) => emitEvent("read-only:changed", (core = { ...core, ...now }));

/** The page follows its calls once for as long as it lives. */
let line: (typeof Channel.instances)[number] | undefined;
const hear = (messages: readonly unknown[]) => act(async () => { messages.forEach((message) => line!.onmessage(message)); await new Promise((done) => setTimeout(done, 200)); });
const CALL = fastCall({ minutes: 1, facts: true });
/** The first lines of a call, as the core tells them. */
const callOf = (call: string, name: string, checks: "on" | "off") => CALL.slice(0, 40).map((one) => ({ ...one, call,
  ...(one.type === "call.state" && { data: { ...one.data, checks, sides: { ...one.data.sides, them: { lang: "ar", name } } } }) }));
/** Its last two messages (desk.rs): over, and the whole call without a line. */
const endOf = (call: string) => {
  const [first] = callOf(call, "", "off");
  if (first.type !== "call.state") throw new Error("a call says first how it stands");
  const state = { ...first.data, state: "ended" };
  return [{ ...first, seq: 41, type: "call.state", data: state }, { ...first, seq: 42, type: "call.snapshot", data: { part: 1, last: true, older: 0, call: state, agreed: { state: "none", items: [] }, lines: [] } }];
};

const button = (name: string | RegExp) => screen.getByRole("button", { name });
const press = (name: string | RegExp) => act(async () => { fireEvent.click(button(name)); await flushAsync(); });
const keep = (name: WordKey) => screen.getByRole("radio", { name: w(name) });
const why = (name: string) => document.getElementById(button(name).getAttribute("aria-describedby")!)!.textContent;
const text = () => document.body.textContent ?? "";
const lines = () => document.querySelectorAll(".mdw-line").length;

const onClose = vi.fn();
async function open(now: Partial<ReadOnlyFacts> = {}) {
  core = { ...OFF, ...now };
  render(<CallFrame onClose={onClose} onEnlarge={() => {}} />);
  await act(flushAsync);
  // The page before a call waits a moment for one that runs already, and a choice nobody waits for comes with it.
  await act(() => new Promise((done) => setTimeout(done, NO_CALL_MS + 20)));
  line ??= Channel.instances[0];
}
async function choose() {
  await act(async () => { fireEvent.click(keep("readOnly.name")); await flushAsync(); });
}

beforeEach(() => {
  resetTauriMock();
  onClose.mockClear();
  vi.stubGlobal("innerWidth", 1440);
  respondAll({
    madad_follow: undefined, call_facts: null, call_yes: NO_YES, call_goal: "", madad_picked: null, madad_people: [], madad_command: undefined,
    madad_voice: { me: false, them: false }, start_recording: {}, pause_recording: {}, resume_recording: {}, stop_recording: {},
  });
  respondWith("read_only", (a) => (core = DOES[a?.does as ReadOnlyDoes]?.(core) ?? core));
});
afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

describe("the choice before a call", () => {
  it("stands there only where it is offered, and never while the core has not answered", async () => {
    await open({ offered: false });
    expect(screen.queryByText(w("readOnly.ask"))).toBeNull();
    // Switched on for this person while the window is open.
    await news({ offered: true });
    expect(keep("readOnly.record").getAttribute("aria-checked")).toBe("true");
    cleanup();
    fail("read_only", "Only the call window can do that.");
    await open();
    expect(screen.queryByText(w("readOnly.ask"))).toBeNull();
    expect(button("Start").getAttribute("aria-disabled")).not.toBe("true");
  });

  it("leaves nothing of the picked person in the tab File while it is chosen", async () => {
    respondAll({ madad_picked: "p-1", madad_people: [{ id: "p-1", name: "James · Harbor Foods", kind: "client" }], madad_who: { files: [], more: false }, madad_before: {
      file: { id: "p-1", name: "James · Harbor Foods", kind: "client" }, where: null, where_guess: null, where_ask: false, read: { done: 1, of: 1 }, counts: { calls: 6, voice_notes: 0, documents: 3 }, open: [],
      last_agreed: { id: "f-1", topic: { id: "website", kind: "price", names: { en: "Website", ar: "الموقع", ur: "ویب سائٹ" } }, by: "them", value: { kind: "amount", value: 5000, unit: "SAR" }, proof: [] },
    } });
    await open();
    const file = () => document.querySelector(".mdx")?.textContent ?? "";
    expect(file()).toContain(READS);
    expect(file()).toContain("5,000 SAR");
    await choose();
    expect(file()).not.toContain(READS);
    expect(file()).not.toContain("5,000 SAR");
  });

  it("asks everybody for the translation alone, and Start records nothing meanwhile", async () => {
    await open();
    await choose();
    expect(asked()).toEqual(["choose"]);
    expect(screen.getByRole("heading", { name: w("yes.none.read_only") })).not.toBeNull();
    expect(text()).toContain(w("yes.question.translate"));
    expect(text()).not.toContain(w("yes.none.recording"));
    expect(why("Start")).toBe(w("yes.startWhy"));
    await press("Start");
    // Its places say what is off, in place of the checks that will not come, and nobody is asked for a goal.
    expect(text()).toContain(w("readOnly.off"));
    expect(text()).not.toContain(w("L.goalQ"));

    await press(w("yes.no"));
    expect(screen.getByRole("heading", { name: w("yes.refused.read_only") })).not.toBeNull();
    await press(w("yes.again"));
    await press(w("yes.all"));
    expect(asked()).toEqual(["choose", "no", "ask_again", "yes"]);
    expect(callsOf("read_only").find((a) => a?.does === "yes")?.run).toBe(1);
    // It opens: the answer is given, and one press takes the start back.
    expect(screen.queryByRole("button", { name: w("yes.all") })).toBeNull();
    expect(why("Start")).toBe(w("readOnly.opening"));
    await press("Stop");
    expect(asked().pop()).toBe("end");
    expect(keep("readOnly.record").getAttribute("aria-checked")).toBe("true");
    expect(callsOf("start_recording")).toEqual([]);
  });

  it("says over the bar why the core refused, and that a call was not started and why", async () => {
    await open({ says: "no_connection" });
    expect(text()).toContain(w("readOnly.why.no_connection"));
    fail("read_only", "EchoLedger is locked.");
    await choose();
    expect(text()).toContain("EchoLedger is locked.");
    expect(keep("readOnly.record").getAttribute("aria-checked")).toBe("true");
  });

  it("goes back to the question of the recording that waits, and Not yet lets the window step aside", async () => {
    respondAll({ call_yes: RECORD_ASKS });
    await open();
    expect(screen.getByRole("heading", { name: w("yes.none.recording") })).not.toBeNull();
    await choose();
    expect(screen.queryByRole("heading", { name: w("yes.none.recording") })).toBeNull();
    await press(w("yes.notYet"));
    expect(onClose).toHaveBeenCalledOnce();
    // Read all the same: the question of the recording holds nothing back, and stands there again afterwards.
    await news({ moment: "live" });
    await hear(callOf("c_read_beside_a_question", "James", "off"));
    expect(lines()).toBeGreaterThan(0);
    await news({ moment: "off", says: "over" });
    expect(screen.getByRole("heading", { name: w("yes.none.recording") })).not.toBeNull();
    await choose();
    await act(async () => { fireEvent.click(keep("readOnly.record")); await flushAsync(); });
    expect(asked()).toEqual(["choose", "choose", "end"]);
    expect(screen.getByRole("heading", { name: w("yes.none.recording") })).not.toBeNull();
    expect(callsOf("call_yes").filter((a) => a?.press !== null)).toEqual([]);
  });
});

describe("a call that is read only", () => {
  // One test: the page follows its calls once, and each has to leave nothing to the next.
  it("shows its own lines alone, says that nothing is saved, sends its presses to its own core, and leaves nothing behind", async () => {
    await open();
    // A recorded call before it, with its lines still there.
    await hear([...callOf("c_before", "Sara", "on"), { ...callOf("c_before", "Sara", "on")[0], seq: 41, data: { ...(CALL[0].data as object), state: "after", sides: { me: { lang: "en" }, them: { lang: "ar", name: "Sara" } } } }]);
    expect(lines()).toBeGreaterThan(0);
    await news({ moment: "before", run: 1 });
    expect([lines(), text().includes("Sara")]).toEqual([0, false]);

    // Both sides are heard. The window says so at once, also before the first line is there.
    await news({ moment: "live", yesAt: new Date(2026, 11, 28, 16, 20).getTime(), elapsedMs: 61_000 });
    expect(document.querySelector(".mdf")!.getAttribute("data-keeps")).toBe("nothing");
    expect([lines(), text().includes("Sara")]).toEqual([0, false]);
    expect(document.querySelector(".mdf-time")?.textContent).toMatch(/^1:0\d$/);
    await hear(callOf("c_read", "James", "off"));
    expect(lines()).toBeGreaterThan(0);
    expect(document.querySelector(".mdf-state-word")!.textContent).toBe(w("readOnly.name"));
    expect(text()).not.toContain(w("L.rec"));
    expect(text()).toContain(w("readOnly.live.more"));
    expect(button(w("readOnly.close"))).not.toBeNull();
    // No help, no checks, no other person and no line heard again: nobody is there to answer.
    expect(screen.queryByRole("textbox", { name: /^Write in/ })).toBeNull();
    expect(document.querySelectorAll(".mdg-again")).toHaveLength(0);
    expect(text()).not.toContain(READS);
    expect([why("Captions"), why("Mark"), why("Languages"), why("Look at screen")]).toEqual([w("readOnly.captions"), w("readOnly.offHere"), w("readOnly.offHere"), w("readOnly.offHere")]);
    expect(callsOf("madad_languages").filter((a) => a?.call === "c_read")).toEqual([]);
    await press("Captions");

    await press("Pause");
    expect(text()).toContain(w("readOnly.paused"));
    await press("Resume");
    await press("Your voice");
    expect(callsOf("madad_voice").pop()).toEqual({ voice: "me", off: true });

    // Somebody pressed Record: it is asked once, and going on changes nothing.
    await news({ asks: true });
    expect(text()).toContain(w("readOnly.switch"));
    await press(w("readOnly.switch.keep"));
    expect(text()).not.toContain(w("readOnly.switch"));
    // The engine cannot write one of the two languages: the window says so, and only as long as it is so.
    expect(text()).not.toContain(w("readOnly.untranslated"));
    await news({ untranslated: true });
    expect(text()).toContain(w("readOnly.untranslated"));
    await news({ untranslated: false });
    expect(text()).not.toContain(w("readOnly.untranslated"));
    // The captions are away for a moment.
    await news({ back: true });
    expect(text()).toContain(w("readOnly.back"));
    await news({ back: false });

    await press(w("yes.sign"));
    expect(text()).toMatch(/ 4:20\sPM/);
    await press(w("readOnly.stop"));
    expect(asked()).toEqual(["pause", "go_on", "keep_reading", "end"]);
    // Over: the page before a call at once, also while the last messages of the call are still on their way.
    expect([lines(), text().includes("James")]).toEqual([0, false]);
    expect(text()).toContain(w("readOnly.over"));
    await hear(endOf("c_read"));
    expect([lines(), text().includes("James")]).toEqual([0, false]);
    expect(callsOf("madad_after").filter((a) => a?.call === "c_read")).toEqual([]);
    for (const command of ["start_recording", "pause_recording", "resume_recording", "stop_recording", "madad_command"]) expect(callsOf(command), command).toEqual([]);

    // The next one is recorded: nothing of "Read only" stays in the window.
    await news({ says: null });
    await hear(callOf("c_next", "Omar", "on"));
    expect(document.querySelector(".mdf-state-word")!.textContent).toBe(w("L.rec"));
    expect(text()).toContain("Omar");
    await press("Pause");
    expect(callsOf("pause_recording")).toHaveLength(1);
    expect(asked().filter((does) => does === "pause")).toHaveLength(1);
  });

  it("stops before everybody is asked for the recording", async () => {
    await open({ moment: "live", run: 3, asks: true });
    respondWith("start_recording", () => { if (core.moment !== "off") throw new Error("it is still read"); return {}; });
    await press(w("readOnly.switch.do"));
    expect(asked()).toEqual(["stop_and_record"]);
    expect(callsOf("start_recording")).toHaveLength(1);
    expect(text()).not.toContain("it is still read");
    await emitEvent("call:yes", RECORD_ASKS);
    expect(screen.getByRole("heading", { name: w("yes.none.recording") })).not.toBeNull();
  });
});
