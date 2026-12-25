import { act, fireEvent, render, screen } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { callsOf, resetTauriMock, respondAll } from "../../test/tauri";
import { PRIVACY, type PrivacyKind } from "../frame/privacy";
import type { Agreed, AgreedItem, CallEvent, CallState, Proof } from "../store/events";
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

function start(lang: WindowLang = "en", privacy: PrivacyKind = "private") {
  let paint = () => {};
  let seq = 0;
  const store = createLineStore({ clock: { now: () => 0, later: () => {}, frame: (run) => { paint = run; } } });
  const view = render(<LineStoreProvider value={store}><LiveBefore lang={lang} assistant="Madad" privacy={privacy} /></LineStoreProvider>);
  const tell = (type: CallEvent["type"], data: unknown) => act(() => { seq += 1; store.push({ v: 1, seq, type, call: "c_1", at_ms: 0, data } as CallEvent); paint(); });
  return { ...view, tell, say: (data: CallState) => tell("call.state", data) };
}

describe("what the page before a call knows from the core", () => {
  it("is the two languages and the name, and never a check that nobody made", () => {
    expect(beforeLive({}, "en")).toEqual({ me: { initial: "Y" }, checks: [], unheard: true, them: null, file: { state: "none" }, lastAgreed: null, open: [], sentences: null });
    const { checks, them, file } = beforeLive({ state: state() }, "en");
    expect(checks).toEqual([{ kind: "my_language", value: "Arabic", state: "ok" }, { kind: "their_language", value: "English", state: "ok" }]);
    expect([them, file]).toEqual([{ id: "p_james", name: "James", initial: "J" }, { state: "none" }]);
    // A name that is not known is not made up.
    expect(beforeLive({ state: state({ sides: callState.sides }) }, "en").them).toBeNull();
  });

  it("is how much of the file is read, only with both numbers; what is in it nobody has said, also when all of it is read", () => {
    const of = (pack: CallState["pack"]) => beforeLive({ state: state({ pack }) }, "en").file;
    expect(of({ state: "reading", read: 4, of: 7 })).toEqual({ state: "reading", read: 4, of: 7 });
    expect([of({ state: "reading" }), of({ state: "none" }), of({ state: "ready", read: 7, of: 7 })]).toEqual(Array(3).fill({ state: "none" }));
  });
});

describe("what was agreed before this call", () => {
  const story = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../../../../tools/madad-pretend-call/calls/story-en.jsonl"), "utf8").split("\n").filter(Boolean).slice(1).map((line) => JSON.parse(line) as CallEvent);
  const agreed = story.find((message) => message.type === "agreed.changed")!.data as Agreed;
  const shown = (more: Partial<Agreed> = {}, lang: WindowLang = "en") => beforeLive({ state: state(), agreed: { ...agreed, ...more } }, lang);

  it("is the deal with where it was said, and every point without one is still open", () => {
    const { lastAgreed, open } = shown();
    expect(lastAgreed!.text).toBe("Website: 5,000 SAR");
    expect(lastAgreed!.from).toMatch(/^Call · .*1 Dec.* · minute 14:32$/);
    expect(open.map(({ text: what }) => what)).toEqual(["First payment", "Go live", "Mobile app: you offered “Separate price”. No answer yet"]);
    for (const lang of ["ar", "ur"] as const) expect(JSON.stringify(shown({}, lang))).not.toMatch(/\{\w+\}|undefined|NaN/);
  });

  it("is the newest deal of several, and what the other side said yes to is a question", () => {
    const [website, payment] = agreed.items;
    const [proof] = website.deal!.proof;
    const value = { kind: "percent", value: 50 } as const;
    const items: AgreedItem[] = [website, { ...payment, deal: { value, proof: [{ ...proof, at: "2026-12-08T10:00:00+03:00" } as Proof] } }];
    expect(shown({ items }).lastAgreed!.text).toMatch(/^First payment: 50/);
    expect(shown({ items: [{ ...payment, offer: { value, by: "me", state: "yes_them", proof: [proof] } }] }).open[0].text).toMatch(/^First payment: 50.*James said yes\. Right\?$/);
  });

  it("never stands on the page of somebody else", () => {
    expect(shown({ file_id: "p_sara" })).toMatchObject({ lastAgreed: null, open: [] });
  });

  it("stands on the page only as far as somebody said it: no other place is called empty", () => {
    const { say, tell } = start();
    say(state());
    tell("agreed.changed", { ...agreed, items: agreed.items.slice(0, 1) });
    expect([...document.querySelectorAll(".mdp-brief")].map((brief) => brief.getAttribute("aria-label"))).toEqual(["Last agreed"]);
    expect(text()).not.toMatch(/Nothing|preparing/);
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
    expect(callsOf("call_goal")).toEqual([{ call: "c_1" }]);
    expect(callsOf("call_goal_set")).toEqual([{ call: "c_1", text: "Agree on the price" }]);
  });

  it("keeps the goal covered where others may see the window, except while it is written", async () => {
    for (const privacy of (Object.keys(PRIVACY) as PrivacyKind[]).filter((kind) => kind !== "private")) {
      const { say, unmount } = start("en", privacy);
      say(state());
      await pass(0);
      const field = screen.getByRole<HTMLInputElement>("textbox");
      expect(field.outerHTML + text(), privacy).not.toContain("A signed offer");
      act(() => field.focus());
      expect(field.value, privacy).toBe("A signed offer");
      act(() => field.blur());
      expect(field.value, privacy).toBe("");
      unmount();
    }
    expect(callsOf("call_goal_set"), "a covered goal is not an empty one").toEqual([]);
  });

  it("says that a goal is for the next call while there is none, and for that call once it has begun", async () => {
    const { say } = start();
    await pass(NO_CALL_MS);
    const type = async (value: string) => { fireEvent.change(screen.getByRole("textbox"), { target: { value } }); await pass(GOAL_PAUSE_MS); };
    await type("Agree on the price");
    say(state());
    await pass(0);
    expect(screen.getByRole<HTMLInputElement>("textbox").value).toBe("Agree on the price");
    await type("Agree on the price and a date");
    expect(callsOf("call_goal")).toEqual([{ call: null }]);
    expect(callsOf("call_goal_set")).toEqual([{ call: null, text: "Agree on the price" }, { call: "c_1", text: "Agree on the price and a date" }]);
  });
});
