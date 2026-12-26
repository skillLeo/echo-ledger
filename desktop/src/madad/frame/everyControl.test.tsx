// Every control of the connected call window, before, in and after a call, at three widths, and in all that opens from it. A grey one says in
// readable words why it cannot be pressed now, and "does not work yet" is no such reason. One that is not grey does something.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { act, cleanup, fireEvent, render } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { Channel, flushAsync, invoke, resetTauriMock, respondAll } from "../../test/tauri";
import type { CallFacts, ReadOnlyFacts } from "../../lib/ipc";
import type { CallEvent, CallState } from "../store/events";
import { word } from "../words";
import { CallFrame } from "./index";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "../../../..");
const story = readFileSync(join(ROOT, "tools/madad-pretend-call/calls/story-en.jsonl"), "utf8").split("\n").filter(Boolean).slice(1).map((line) => JSON.parse(line) as CallEvent);
const lastState = story.filter((message) => message.type === "call.state").pop()!.data as CallState;

let line: (typeof Channel.instances)[number] | undefined;
const hear = (messages: readonly unknown[]) => act(async () => { messages.forEach((message) => line!.onmessage(message)); await new Promise((done) => setTimeout(done, 200)); });

const facts = (side: boolean): CallFacts => ({ side, onTop: false, shown: false, line: "private", lineWords: "", staysPrivate: true });
const BOTH_ON = { me: false, them: false };
const read = (now: Partial<ReadOnlyFacts> = {}): ReadOnlyFacts => ({ moment: "off", run: 1, says: null, asks: false, back: false, untranslated: false, refused: false, yesAt: 1_798_000_000_000, elapsedMs: 0, offered: true, ...now });
/** The two tools of the bottom bar: as a core gives them that can do both, and as one that can do neither. */
const TOOLS = {
  madad_languages: { me: "ar", them: "en", choices: ["ar", "ur", "en"] }, madad_languages_set: undefined, ui_flags: { ui_flags: { ca_screen_help: true }, ui_classic: false },
  screen_help_state: { session_id: "as-1", on: true, supported: true, window: { kind: "window", title: "Quotation-v2.pdf", app: "Preview" }, system_picker: false, permission: true },
};
const NO_TOOLS = { madad_languages: null, ui_flags: { ui_flags: { ca_screen_help: false }, ui_classic: false } };
const file = { id: "f1", name: "James · Harbor Foods", kind: "client" };
beforeEach(() => {
  resetTauriMock();
  respondAll({
    madad_follow: undefined, madad_command: undefined, call_goal: "", call_goal_set: undefined, call_window: undefined, call_yes: null, madad_filing: null, madad_before: null,
    madad_people: [file], madad_picked: null, madad_pick: undefined, madad_who: null, madad_card: null, madad_hear_ready: { cannot: null, levels: [] }, madad_hear: null,
    madad_after: { kept: true, state: "ready", file: null, steps: [], open: [], learned: [] }, madad_open_recording: undefined, madad_open_file: undefined,
    madad_voice: BOTH_ON, madad_captions: undefined, start_recording: {}, pause_recording: {}, resume_recording: {}, stop_recording: {}, mark_moment: { atMs: 1, tag: null, note: null, count: 1 },
  });
});
afterEach(() => { vi.unstubAllGlobals(); });

const CONTROLS = "button, a[href], input, select, textarea, [role=button], [role=radio], [role=switch], [role=tab], [role=menuitem], [role=slider], [role=separator][tabindex]";
const controls = () => [...document.querySelectorAll<HTMLElement>(CONTROLS)].filter((el) => !el.closest("[hidden]"));
const plain = (text: string | null | undefined) => (text ?? "").replace(/[\u2066-\u2069]/g, "").replace(/\s+/g, " ").trim();
const named = (by: string | null) => plain((by ?? "").split(" ").map((id) => document.getElementById(id)?.textContent ?? "").join(" "));
const nameOf = (el: HTMLElement) => plain(el.getAttribute("aria-label")) || named(el.getAttribute("aria-labelledby")) || plain((el as HTMLInputElement).labels?.[0]?.textContent) || plain(el.textContent) || plain(el.getAttribute("placeholder"));
const isGrey = (el: HTMLElement) => el.getAttribute("aria-disabled") === "true" || (el as HTMLButtonElement).disabled === true;
const DEAD = word("after.notYet", "en");

/** The grey ones that do not say why. */
const silent = () => controls().filter(isGrey).filter((el) => {
  // One of a few to choose from: the words stand at the choice, and are read on the way into it.
  const why = named((el.closest("[role=radiogroup][aria-describedby]") ?? el).getAttribute("aria-describedby"));
  return !why || why.includes(DEAD);
}).map((el) => nameOf(el) || el.outerHTML.slice(0, 120));

const onClose = vi.fn();
const onEnlarge = vi.fn();
async function open(width: number, voices = BOTH_ON, reads: ReadOnlyFacts | null = null, tools: Record<string, unknown> = TOOLS) {
  vi.stubGlobal("innerWidth", width);
  respondAll({ ...tools, call_facts: facts(width < 500), madad_voice: voices, read_only: reads });
  cleanup();
  localStorage.clear();
  render(<CallFrame onClose={onClose} onEnlarge={onEnlarge} />);
  await act(flushAsync);
  line ??= Channel.instances[0];
}
/** All that a press can change, but for the moving clock. */
const world = () => JSON.stringify([invoke.mock.calls.length, onClose.mock.calls.length, onEnlarge.mock.calls.length, { ...localStorage }, document.activeElement?.outerHTML.slice(0, 200)]) + document.body.innerHTML.replace(/\d+:\d\d/g, "");

const inCall = (call: string) => story.filter(({ at_ms }) => at_ms <= 297_000).map((message) => ({ ...message, call }));
const now = (call: string, change: Partial<CallState>) => [{ ...story[0], call, seq: 1, data: { ...lastState, ...change } }];
const MOMENTS: [string, (call: string) => readonly unknown[], voices?: typeof BOTH_ON, reads?: ReadOnlyFacts, tools?: Record<string, unknown>][] = [
  ["before a call", () => []],
  ["in a call, with a card and a sentence", inCall],
  ["in a call where neither the language can be changed nor the screen looked at", inCall, BOTH_ON, undefined, NO_TOOLS],
  ["in a call, with both voices off", inCall, { me: true, them: true }],
  ["in a call, with the captions off", (call) => now(call, { state: "live", captions: "off" })],
  ["while it is paused", (call) => now(call, { state: "paused" })],
  ["after it", (call) => now(call, { state: "after" })],
  ["before a call that can be read only", () => [], BOTH_ON, read()],
  ["with read only chosen", () => [], BOTH_ON, read({ moment: "before" })],
  ["after a no to read only", () => [], BOTH_ON, read({ moment: "before", refused: true })],
  ["while read only starts", () => [], BOTH_ON, read({ moment: "before", says: "opening" })],
  ["in a call that is read only", (call) => now(call, { state: "live", checks: "off" }), BOTH_ON, read({ moment: "live", elapsedMs: 9_000 })],
  ["in a call that is read only, asked to record it", (call) => now(call, { state: "live", checks: "off" }), BOTH_ON, read({ moment: "live", asks: true })],
  ["while a call that is read only is paused", (call) => now(call, { state: "paused", checks: "off" }), BOTH_ON, read({ moment: "paused" })],
];

describe.each([1440, 760, 418])("the connected window at %i px", (width) => {
  it.each(MOMENTS)("%s: every control works, or says why not", async (moment, messages, voices, reads, tools) => {
    await open(width, voices, reads, tools);
    if (messages("").length) {
      await hear(messages(`c_${width}_${moment.replace(/\W/g, "")}`));
      // Opened again, as before each press: what changes in an open window waits a moment before it says so.
      await open(width, voices, reads, tools);
    }
    expect(controls().length, "something is drawn").toBeGreaterThan(3);
    expect(silent(), "grey, and nobody says why").toEqual([]);

    const pressed = controls().filter((el) => el.matches("button, [role=button], [role=radio], [role=switch]") && !isGrey(el));
    const names = pressed.map(nameOf);
    expect(names.filter((name) => !name), "every button has a name").toEqual([]);
    const nothing: string[] = [];
    for (let i = 0; i < pressed.length; i++) {
      await open(width, voices, reads, tools);
      const el = controls().filter((one) => one.matches("button, [role=button], [role=radio], [role=switch]") && !isGrey(one))[i];
      expect(nameOf(el), "the window opens as it was").toBe(names[i]);
      // Chosen already: a second press changes nothing.
      const isChosen = el.getAttribute("aria-checked") === "true" && el.getAttribute("role") === "radio" || (el.getAttribute("aria-pressed") === "true" && el.closest("[role=group]") !== null);
      const was = world();
      await act(async () => { fireEvent.click(el); await flushAsync(); });
      if (!isChosen && world() === was) nothing.push(names[i]);
      expect(silent(), `after a press on ${names[i]}`).toEqual([]);
    }
    expect(nothing, "not grey, and a press does nothing").toEqual([]);
  }, 120_000);
});
