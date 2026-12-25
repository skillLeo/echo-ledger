import { act, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { callsOf, resetTauriMock, respondAll } from "../../test/tauri";
import type { CallEvent, CallState } from "../store/events";
import { LineStoreProvider } from "../store/hooks";
import { createLineStore } from "../store/lineStore";
import { callState } from "../store/testCall";
import type { WindowLang } from "../words";
import { beforeLive, LiveBefore, NO_CALL_MS } from "./live";
import { GOAL_PAUSE_MS } from "./useGoal";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);

beforeEach(() => { vi.useFakeTimers(); resetTauriMock(); respondAll({ call_goal: "A signed offer", call_goal_set: undefined }); });
afterEach(() => vi.useRealTimers());

const state = (more: Partial<CallState> = {}): CallState => ({ ...callState, state: "before", sides: { me: { lang: "ar" }, them: { lang: "en", name: "James · Harbor Foods" } }, file_id: "p_james", ...more });
const text = () => document.body.textContent ?? "";
const pass = (ms: number) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });

function start(lang: WindowLang = "en") {
  let paint = () => {};
  let seq = 0;
  const store = createLineStore({ clock: { now: () => 0, later: () => {}, frame: (run) => { paint = run; } } });
  const view = render(<LineStoreProvider value={store}><LiveBefore lang={lang} assistant="Madad" /></LineStoreProvider>);
  return { ...view, say: (data: CallState) => act(() => { seq += 1; store.push({ v: 1, seq, type: "call.state", call: "c_1", at_ms: 0, data } as CallEvent); paint(); }) };
}

describe("what the page before a call knows from the core", () => {
  it("is the two languages and the name, and never a check that nobody made", () => {
    expect(beforeLive(undefined, "en")).toEqual({ me: { initial: "Y" }, checks: [], unheard: true, them: null, file: { state: "none" }, lastAgreed: null, open: [], sentences: [] });
    const { checks, them, file } = beforeLive(state(), "en");
    expect(checks).toEqual([{ kind: "my_language", value: "Arabic", state: "ok" }, { kind: "their_language", value: "English", state: "ok" }]);
    expect([them, file]).toEqual([{ name: "James", initial: "J" }, { state: "none" }]);
    // A name that is not known is not made up.
    expect(beforeLive(state({ sides: callState.sides }), "en").them).toBeNull();
  });

  it("is how much of the file is read, only with both numbers; what is in it nobody has said, also when all of it is read", () => {
    const of = (pack: CallState["pack"]) => beforeLive(state({ pack }), "en").file;
    expect(of({ state: "reading", read: 4, of: 7 })).toEqual({ state: "reading", read: 4, of: 7 });
    expect([of({ state: "reading" }), of({ state: "none" }), of({ state: "ready", read: 7, of: 7 })]).toEqual(Array(3).fill({ state: "none" }));
  });
});

describe("the page before a call in the real window", () => {
  it("comes only when there is no call: a window that opens during one never flashes it", async () => {
    const { say } = start();
    await pass(NO_CALL_MS - 1);
    expect(text()).toBe("");
    await pass(1);
    expect(text()).toContain("Who is this call with?");
    say(state());
    expect(text()).toContain("Before you talk to James");
  });

  it("claims nothing: not ready, nothing agreed, nothing open, no sentences on their way", async () => {
    for (const lang of ["en", "ar", "ur"] as const) {
      const { say, unmount } = start(lang);
      say(state());
      await pass(0);
      expect(document.querySelector("[data-ready], [data-wrong]")).toBeNull();
      expect(screen.getByRole("status").textContent).toBe("");
      expect(document.querySelectorAll(".mdp-brief, .mdp-sentences, .mdp-title")).toHaveLength(0);
      expect(text()).not.toMatch(/\{\w+\}|undefined|NaN|null/);
      unmount();
    }
  });

  it("has nothing to press that does nothing: the checks are only read, and the choice of a person says why it waits", async () => {
    start();
    await pass(NO_CALL_MS);
    expect(document.querySelectorAll("button.mdp-check")).toHaveLength(0);
    const pick = screen.getByRole("button", { name: "Pick a person or project" });
    expect(pick.getAttribute("aria-disabled")).toBe("true");
    expect(document.getElementById(pick.getAttribute("aria-describedby")!)!.textContent).toBe("This does not work yet");
  });

  it("shows the goal the core kept, and writes a new one before the call has begun", async () => {
    const { say, unmount } = start();
    say(state());
    await pass(0);
    const field = screen.getByRole<HTMLInputElement>("textbox");
    expect(field.value).toBe("A signed offer");
    fireEvent.change(field, { target: { value: "Agree on the price" } });
    await pass(GOAL_PAUSE_MS - 1);
    expect(callsOf("call_goal_set")).toEqual([]);
    unmount();
    expect(callsOf("call_goal_set")).toEqual([{ text: "Agree on the price" }]);
  });
});
