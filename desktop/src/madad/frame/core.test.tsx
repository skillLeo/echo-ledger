import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import type { CallFacts } from "../../lib/ipc";
import { setZoom } from "../../lib/zoom";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondAll, respondWith } from "../../test/tauri";
import { CallFrame, SmallBar } from "./index";
import { PRIVACY, privacyOfCards } from "./privacy";
import { ANSWER_MS } from "./useCallCore";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
const zoomed = vi.hoisted(() => vi.fn(async () => undefined));
vi.mock("@tauri-apps/api/webview", () => ({ getCurrentWebview: () => ({ setZoom: zoomed }) }));

const facts = (now: Partial<CallFacts> = {}): CallFacts => ({ side: false, onTop: false, shown: false, line: "private", lineWords: "", ...now });
const asked = () => callsOf("call_window").map((a) => [a?.does, a?.zoom].filter((v) => v !== undefined));
const sizeTo = (width: number, height: number) => {
  Object.defineProperty(window, "innerWidth", { value: width, configurable: true });
  Object.defineProperty(window, "innerHeight", { value: height, configurable: true });
};
async function open(now: CallFacts | null = facts()) {
  if (now) respond("call_facts", now);
  const page = render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
  await flushAsync();
  return page;
}
const group = (name: string) => within(screen.getByRole("radiogroup", { name }));

beforeEach(() => {
  resetTauriMock();
  localStorage.clear();
  sizeTo(1440, 900);
  respondAll({ call_window: undefined, ui_flags: { ui_flags: {} }, set_window_theme: undefined });
  setZoom(100, false, async () => undefined);
  zoomed.mockClear();
});

describe("the frame and the core", () => {
  it("says private only when the core says so, and takes it back at once", async () => {
    await open();
    expect(screen.getByRole("button", { name: "Only you can see this" })).toBeTruthy();
    respond("call_facts", facts({ line: "may_show" }));
    await emitEvent("call:changed", null);
    await flushAsync();
    expect(screen.queryByText("Only you can see this")).toBeNull();
    expect(screen.getByRole("button", { name: "Others may see this" })).toBeTruthy();
  });

  it("lets a card that is only for the user stand only while nothing outside the window can show it to others", () => {
    expect(privacyOfCards(facts({ staysPrivate: true }))).toBe("private");
    // Private now, but the next call may show it; a core that does not say so; no answer.
    for (const now of [facts({ staysPrivate: false }), facts(), null]) expect(privacyOfCards(now)).toBe("not_checked");
    // Any other sign stays as it is, whatever else is said.
    for (const line of Object.keys(PRIVACY).filter((kind) => kind !== "private" && kind !== "web") as CallFacts["line"][]) expect(privacyOfCards(facts({ line, staysPrivate: true }))).toBe(line);
  });

  it("stays with 'Not checked yet' when the core does not answer", async () => {
    await open(null);
    expect(screen.getByRole("button", { name: "Not checked yet" })).toBeTruthy();
  });

  it("takes 'Only you can see this' back when the core fails to answer after a change, and keeps the window as it is", async () => {
    await open(facts({ side: true }));
    expect(screen.getByRole("button", { name: "Private. Only you can see this" })).toBeTruthy();
    fail("call_facts", "gone");
    await emitEvent("call:changed", null);
    await flushAsync();
    expect(screen.queryByText(/Only you can see this|^Private/)).toBeNull();
    expect(screen.getByRole("button", { name: /Not checked yet/ })).toBeTruthy();
    expect(document.querySelector(".mdf")!.hasAttribute("data-side")).toBe(true);
    respond("call_facts", facts({ side: true }));
    await emitEvent("call:changed", null);
    await flushAsync();
    expect(screen.getByRole("button", { name: "Private. Only you can see this" })).toBeTruthy();
  });

  it("takes it back also when no answer comes at all, and a late answer still counts", async () => {
    await open();
    let answer = (_now: CallFacts) => {};
    respondWith("call_facts", () => new Promise<CallFacts>((done) => { answer = done; }));
    vi.useFakeTimers();
    try {
      await act(async () => { await emitEvent("call:changed", null); await vi.advanceTimersByTimeAsync(ANSWER_MS - 1); });
      expect(screen.getByRole("button", { name: "Only you can see this" })).toBeTruthy();
      await act(async () => { await vi.advanceTimersByTimeAsync(1); });
      expect(screen.getByRole("button", { name: "Not checked yet" })).toBeTruthy();
      await act(async () => { answer(facts()); await vi.advanceTimersByTimeAsync(0); });
      expect(screen.getByRole("button", { name: "Only you can see this" })).toBeTruthy();
    } finally {
      vi.useRealTimers();
    }
  });

  it("shows in Adjust what the core reads back, never what was pressed", async () => {
    await open();
    fireEvent.click(screen.getByRole("button", { name: "Adjust" }));
    fireEvent.click(group("Keep on top").getByRole("radio", { name: "On" }));
    expect(asked()).toEqual([["on_top"]]);
    expect(group("Keep on top").getByRole("radio", { name: "Off" }).getAttribute("aria-checked")).toBe("true");
    respond("call_facts", facts({ onTop: true }));
    await emitEvent("call:changed", null);
    await flushAsync();
    expect(group("Keep on top").getByRole("radio", { name: "On" }).getAttribute("aria-checked")).toBe("true");
  });

  it("a choice about screen sharing shows the facts that come back with it", async () => {
    await open();
    fireEvent.click(screen.getByRole("button", { name: "Adjust" }));
    respond("call_share", facts({ shown: true, line: "visible" }));
    fireEvent.click(group("In screen sharing").getByRole("radio", { name: "Shown" }));
    expect(await screen.findByRole("button", { name: "Others can see this" })).toBeTruthy();
    expect(callsOf("call_share")).toEqual([{ shown: true }]);
    expect(group("In screen sharing").getByRole("radio", { name: "Shown" }).getAttribute("aria-checked")).toBe("true");
  });

  it("is private no longer from the press on 'Shown', before the core is asked, and no answer from before brings it back", async () => {
    await open();
    fireEvent.click(screen.getByRole("button", { name: "Adjust" }));
    let answer = (_now: CallFacts) => {};
    respondWith("call_share", () => new Promise<CallFacts>((done) => { answer = done; }));
    const isPrivate = () => screen.queryByRole("button", { name: "Only you can see this" }) !== null;
    vi.useFakeTimers();
    try {
      expect(isPrivate()).toBe(true);
      fireEvent.click(group("In screen sharing").getByRole("radio", { name: "Shown" }));
      // The page has already changed, and the window is still hidden from others.
      expect(isPrivate()).toBe(false);
      expect(screen.getByRole("button", { name: "Not checked yet" })).toBeTruthy();
      expect(callsOf("call_share")).toEqual([]);
      await act(async () => { await vi.advanceTimersByTimeAsync(200); });
      expect(callsOf("call_share")).toEqual([{ shown: true }]);
      // Something else changes, and its answer still says private.
      await act(async () => { await emitEvent("call:changed", null); await vi.advanceTimersByTimeAsync(10); });
      expect(isPrivate()).toBe(false);
      respond("call_facts", facts({ shown: true, line: "visible" }));
      await act(async () => { answer(facts({ shown: true, line: "visible" })); await vi.advanceTimersByTimeAsync(10); });
      expect(screen.getByRole("button", { name: "Others can see this" })).toBeTruthy();
    } finally {
      vi.useRealTimers();
    }
  });

  it.each([["before", 0], ["after", 200]] as const)("ends hidden when 'Hidden' is pressed right after 'Shown', %s the core was asked to show it", async (_when, wait) => {
    await open(facts({ shown: true, line: "may_show" }));
    fireEvent.click(screen.getByRole("button", { name: "Adjust" }));
    const answers: (() => void)[] = [];
    respondWith("call_share", (args) => new Promise<CallFacts>((done) => { const shown = (args as { shown: boolean }).shown; answers.push(() => done(facts(shown ? { shown, line: "visible" } : {}))); }));
    const press = (name: string) => act(() => { fireEvent.click(group("In screen sharing").getByRole("radio", { name })); });
    vi.useFakeTimers();
    try {
      respond("call_facts", facts());
      await act(async () => { await emitEvent("call:changed", null); await vi.advanceTimersByTimeAsync(0); });
      press("Shown");
      await act(async () => { await vi.advanceTimersByTimeAsync(wait); });
      respond("call_facts", facts({ shown: true, line: "visible" }));
      await act(async () => { await emitEvent("call:changed", null); await vi.advanceTimersByTimeAsync(0); });
      press("Hidden");
      respond("call_facts", facts());
      await act(async () => { await vi.advanceTimersByTimeAsync(200); });
      // The core answers in any order.
      for (let n = 0; n < answers.length; n += 1) await act(async () => { answers[n](); await vi.advanceTimersByTimeAsync(10); });
      expect(callsOf("call_share")).toEqual(wait === 0 ? [{ shown: false }] : [{ shown: true }, { shown: false }, { shown: false }]);
      expect(screen.getByRole("button", { name: "Only you can see this" })).toBeTruthy();
    } finally {
      vi.useRealTimers();
    }
  });

  it("asks at once when the window is to be hidden, and is private only when the core says so", async () => {
    await open(facts({ shown: true, line: "visible" }));
    fireEvent.click(screen.getByRole("button", { name: "Adjust" }));
    let answer = (_now: CallFacts) => {};
    respondWith("call_share", () => new Promise<CallFacts>((done) => { answer = done; }));
    fireEvent.click(group("In screen sharing").getByRole("radio", { name: "Hidden" }));
    expect(callsOf("call_share")).toEqual([{ shown: false }]);
    await flushAsync();
    expect(screen.getByRole("button", { name: "Others can see this" })).toBeTruthy();
    await act(async () => { answer(facts()); });
    await flushAsync();
    expect(screen.getByRole("button", { name: "Only you can see this" })).toBeTruthy();
  });

  it("is the side view when the core says so at any width, asks for a wider column at larger text, and goes back", async () => {
    sizeTo(624, 1280);
    await open(facts({ side: true }));
    act(() => { setZoom(200, false, async () => undefined); });
    fireEvent.click(screen.getByRole("button", { name: "Back to the big window" }));
    expect(asked()).toEqual([["side", 200], ["full"]]);
  });

  it("has the app's text size while zoom is on, with its keys, and the small bar never", async () => {
    localStorage.setItem("echoledger-zoom", "150");
    respond("ui_flags", { ui_flags: { v21_zoom: true } });
    await open();
    expect(zoomed).toHaveBeenLastCalledWith(1.5);
    fireEvent.keyDown(window, { key: "0", ctrlKey: true });
    expect(zoomed).toHaveBeenLastCalledWith(1);
    localStorage.setItem("echoledger-zoom", "125");
    act(() => { window.dispatchEvent(new StorageEvent("storage", { key: "echoledger-zoom" })); });
    expect(zoomed).toHaveBeenLastCalledWith(1.25);
    zoomed.mockClear();
    render(<SmallBar news={{ paused: false, why: "closed" }} onOpen={() => {}} />);
    await flushAsync();
    expect(zoomed).not.toHaveBeenCalled();
  });
});
