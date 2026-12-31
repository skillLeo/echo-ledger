// UX-12: the small after-call card next to the pill (interface flag v21_aftercall_card). The core decides it shows and
// says so (`compact`); the window draws it at 320 x 72, holds its 8 s while the mouse is over it, only leaves the
// screen on Esc or its ×, and turns into "Deleted · Undo" on Delete. Without `compact` the window is exactly as before.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import ReviewApp from "../../views/review/ReviewApp";
import { AfterCallMini, heldAt } from "./AfterCallMini";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond, respondAll, setWindowLabel } from "../../test/tauri";
import { makeAfterCallState, makeCallDone, makeCallGroup, makeChipItem } from "../../test/fixtures";
import { resetLanguageForTests } from "../../i18n";
import { KEPT_LANGUAGE_KEY } from "../../i18n/language";
import type { AfterCallState } from "../../lib/ipc";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
vi.mock("@tauri-apps/api/webviewWindow", async () => (await import("../../test/tauri")).windowModule);

const UR = JSON.parse(readFileSync(join(__dirname, "../../i18n/ur.json"), "utf8")) as Record<string, string>;

class NoopResizeObserver {
  observe() {}
  unobserve() {}
  disconnect() {}
}

const NOW = Date.parse("2026-12-11T10:00:00Z");
const ali = (overrides = {}) => makeChipItem("p1", { callerName: "Ali", durationMs: 158_000, ...overrides }, NOW);
const small = (overrides: Partial<AfterCallState> = {}) => makeAfterCallState({ compact: true, ...overrides });
const mini = () => screen.queryByTestId("after-call-mini");

function setup() {
  resetTauriMock();
  setWindowLabel("review");
  vi.stubGlobal("ResizeObserver", NoopResizeObserver);
  respondAll({
    overlay_set_hit_regions: undefined, pending_open: undefined, call_card_answer: undefined, call_undo: undefined, call_card_hover: undefined, call_undo_hover: undefined,
    call_card_fit: undefined, call_card_hide: undefined, pill_drag: undefined, call_done_transcribe: undefined, call_always: undefined, call_group_close: undefined, call_rule_offer: undefined,
  });
}

function draw(state: AfterCallState, now = NOW) {
  return render(<AfterCallMini state={state} onGone={() => undefined} now={now} />);
}

describe("the small after-call card", () => {
  beforeEach(setup);
  afterEach(() => {
    localStorage.clear();
    resetLanguageForTests();
    vi.unstubAllGlobals();
  });

  it("reads (logo) Ali · 2:38 saved over Transcribe, the one filled button, and a quiet Delete", () => {
    draw(small({ ask: ali() }));
    const card = mini()!;
    expect(card).toHaveTextContent("Ali · 2:38 saved");
    expect(card.querySelector(".el-mini__logo .el-source"), "the app's own logo").not.toBeNull();
    expect(screen.getByRole("button", { name: "Transcribe" })).toHaveClass("el-button--primary", "el-button--sm");
    expect(screen.getByRole("button", { name: "Delete" })).toHaveClass("el-button--quiet");
    expect(card.querySelectorAll(".el-button--primary")).toHaveLength(1);
    expect(card.textContent).not.toMatch(/Close to keep audio only|just now/);
    expect(card).toHaveAttribute("data-hit");
    // [Transcribe] at the start of its row, the quiet Delete at its end.
    const buttons = [...card.querySelectorAll(".el-mini__actions button")].map((b) => b.textContent);
    expect(buttons).toEqual(["Transcribe", "Delete"]);
    expect(card.querySelector(".el-mini__actions")).toHaveClass("el-mini__actions--choice");
    // A region named by its whole line, "saved" included; it is no status of its own (the window's one region says it).
    expect(screen.getByRole("region", { name: "Ali · 2:38 saved" })).toBe(card);
    expect(screen.queryAllByRole("status")).toEqual([]);
  });

  it("times as the window writes them: 0:02, 1:40, 1:02:33", () => {
    for (const [ms, text] of [[2_000, "0:02"], [100_000, "1:40"], [3_753_000, "1:02:33"]] as const) {
      const { unmount } = draw(small({ ask: ali({ durationMs: ms }) }));
      expect(mini()).toHaveTextContent(`Ali · ${text} saved`);
      unmount();
    }
  });

  it("Record now's recording in the room (REC-02) is a Recording, never a Call, asking and once deleted", () => {
    const room = { callerName: null, title: null, mode: "mic_note" as const, sourceApp: "other" };
    const { unmount } = draw(small({ ask: ali(room) }));
    expect(mini()).toHaveTextContent("Recording · 2:38 saved");
    expect(screen.getByRole("region", { name: "Recording · 2:38 saved" })).toBeInTheDocument();
    unmount();
    draw(small({ done: makeCallDone({ ...room, kind: "delete", durationMs: 158_000 }, NOW) }));
    expect(screen.getByTestId("after-call-mini-done")).toHaveTextContent("Recording · 2:38");
  });

  it("Transcribe and Delete send the card's answer, Esc only hides the card, the name opens the recording", async () => {
    draw(small({ ask: ali() }));
    fireEvent.click(screen.getByRole("button", { name: "Transcribe" }));
    await flushAsync();
    fireEvent.click(screen.getByRole("button", { name: "Delete" }));
    await flushAsync();
    fireEvent.keyDown(window, { key: "Escape" });
    await flushAsync();
    expect(callsOf("call_card_answer")).toEqual([{ id: "p1", choice: "transcribe" }, { id: "p1", choice: "delete" }]);
    expect(callsOf("call_card_hide")).toEqual([{ ids: ["p1"] }]);
    fireEvent.click(screen.getByRole("button", { name: "Ali" }));
    await flushAsync();
    expect(callsOf("pending_open")).toEqual([{ id: "p1", rename: true }]);
  });

  it("the mouse over it holds its 8 s and leaving lets it count on", async () => {
    const { unmount } = draw(small({ ask: ali() }));
    const card = mini()!;
    expect(card).not.toHaveClass("el-mini--held");
    expect(card.querySelector<HTMLElement>(".el-mini__line > span")!.style.animationDuration).toBe("8s");
    fireEvent.pointerEnter(card);
    await flushAsync();
    expect(card).toHaveClass("el-mini--held");
    expect(callsOf("call_card_hover")).toEqual([{ id: "p1", over: true }]);
    fireEvent.pointerEnter(card);
    expect(callsOf("call_card_hover")).toHaveLength(1);
    fireEvent.pointerLeave(card);
    await flushAsync();
    expect(card).not.toHaveClass("el-mini--held");
    expect(callsOf("call_card_hover")).toEqual([{ id: "p1", over: true }, { id: "p1", over: false }]);
    // Gone while the mouse is over it: the core is told it left.
    fireEvent.pointerEnter(card);
    unmount();
    await flushAsync();
    expect(callsOf("call_card_hover").at(-1)).toEqual({ id: "p1", over: false });
  });

  it("held by the core (its deadline past the 8 s), the line stays where it stopped, then runs on from there", () => {
    expect(heldAt(new Date(NOW + 60_000).toISOString(), NOW)).toBe(true);
    expect(heldAt(new Date(NOW + 8_000).toISOString(), NOW)).toBe(false);
    expect(heldAt(null, NOW)).toBe(false);
    const { rerender } = draw(small({ ask: ali({ deadlineAt: new Date(NOW + 5_000).toISOString() }) }));
    const before = mini()!.querySelector<HTMLElement>(".el-mini__line > span")!;
    expect(before.style.animationDuration).toBe("5s");
    rerender(<AfterCallMini state={small({ ask: ali({ deadlineAt: new Date(NOW + 60_000).toISOString() }) })} onGone={() => undefined} now={NOW} />);
    expect(mini()).toHaveClass("el-mini--held");
    expect(mini()!.querySelector(".el-mini__line > span"), "the same line, paused").toBe(before);
    rerender(<AfterCallMini state={small({ ask: ali({ deadlineAt: new Date(NOW + 5_000).toISOString() }) })} onGone={() => undefined} now={NOW} />);
    expect(mini()).not.toHaveClass("el-mini--held");
  });

  it("Delete turns the same card into Deleted · Undo; Undo brings the card back", async () => {
    draw(small({ done: makeCallDone({ id: "p1", kind: "delete", callerName: "Ali", durationMs: 158_000, until: new Date(NOW + 8_000).toISOString() }) }));
    const card = screen.getByTestId("after-call-mini-done");
    expect(card).toHaveTextContent("Ali · 2:38");
    expect(card).toHaveTextContent("Deleted");
    expect(screen.getByRole("region", { name: "Deleted · Ali" })).toBe(card);
    fireEvent.click(screen.getByRole("button", { name: "Undo" }));
    await flushAsync();
    expect(callsOf("call_undo")).toEqual([{ id: "p1" }]);
    expect(card.querySelectorAll(".el-button--primary")).toHaveLength(0);
  });

  it("the mouse over Deleted · Undo or the grouped card holds its time, and leaving lets it count on", async () => {
    const { unmount } = draw(small({ done: makeCallDone({ id: "p1", kind: "delete", callerName: "Ali" }) }));
    const card = screen.getByTestId("after-call-mini-done");
    fireEvent.pointerEnter(card);
    fireEvent.pointerEnter(card);
    await flushAsync();
    expect(callsOf("call_undo_hover")).toEqual([{ over: true }]);
    fireEvent.pointerLeave(card);
    await flushAsync();
    expect(callsOf("call_undo_hover")).toEqual([{ over: true }, { over: false }]);
    // Gone while the mouse is over it: the core is told it left.
    fireEvent.pointerEnter(card);
    unmount();
    await flushAsync();
    expect(callsOf("call_undo_hover").at(-1)).toEqual({ over: false });
    expect(callsOf("call_card_hover")).toEqual([]);
    draw(small({ group: makeCallGroup([makeCallDone({ id: "a", kind: "audio" }), makeCallDone({ id: "b", kind: "delete" })]) }));
    fireEvent.pointerEnter(screen.getByTestId("call-group"));
    await flushAsync();
    expect(callsOf("call_undo_hover").at(-1)).toEqual({ over: true });
  });

  it("focus inside Deleted · Undo holds its time too, and leaving it lets it count on", async () => {
    draw(small({ done: makeCallDone({ id: "p1", kind: "delete", callerName: "Ali" }) }));
    const undo = screen.getByRole("button", { name: "Undo" });
    fireEvent.focus(undo);
    await flushAsync();
    expect(callsOf("call_undo_hover")).toEqual([{ over: true }]);
    fireEvent.blur(undo, { relatedTarget: document.body });
    await flushAsync();
    expect(callsOf("call_undo_hover")).toEqual([{ over: true }, { over: false }]);
  });

  it("Transcribing… and Saved as audio keep their Undo; an offer gets its own line", async () => {
    const { unmount } = draw(small({ done: makeCallDone({ id: "p1", kind: "transcribe", callerName: "Ali" }) }));
    expect(screen.getByTestId("after-call-mini-done")).toHaveTextContent("Transcribing…");
    unmount();
    draw(small({ done: makeCallDone({ id: "p2", kind: "audio", callerName: "Ali", offerAlways: "always_audio" }) }));
    expect(screen.getByTestId("after-call-mini-done")).toHaveTextContent("Saved as audio");
    fireEvent.click(screen.getByRole("button", { name: "Transcribe" }));
    await flushAsync();
    expect(callsOf("call_done_transcribe")).toEqual([{ id: "p2" }]);
    expect(screen.getByTestId("call-always")).toBeInTheDocument();
  });

  it("back-to-back calls show the grouped card; nothing to show draws nothing", () => {
    const calls = [makeCallDone({ id: "a", kind: "audio" }), makeCallDone({ id: "b", kind: "delete" })];
    const { unmount } = draw(small({ group: makeCallGroup(calls) }));
    expect(screen.getByTestId("call-group")).toBeInTheDocument();
    unmount();
    const { container } = draw(small());
    expect(container.querySelector("[data-hit]")).toBeNull();
  });

  it("each call in the grouped card is a row the stylesheet can lay out (its status, then its name and buttons)", () => {
    draw(small({ group: makeCallGroup([makeCallDone({ id: "a", kind: "audio" }), makeCallDone({ id: "b", kind: "delete" })]) }));
    const rows = screen.getAllByTestId("call-group-row");
    expect(rows).toHaveLength(2);
    for (const row of rows) expect(row).toHaveClass("el-aftercall__done", "el-aftercall__done--row");
  });

  it("in Urdu (the main window's language): its words from the catalogue, the app's Undo, the name and the time Latin", async () => {
    resetLanguageForTests(UR);
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    const { unmount } = draw(small({ ask: ali() }));
    const card = await screen.findByTestId("after-call-mini");
    expect(document.documentElement).toHaveAttribute("dir", "rtl");
    expect(card).toHaveTextContent("Ali · 2:38 محفوظ");
    expect(card.querySelector("bdi"), "the name and the time isolated in the right-to-left line").not.toBeNull();
    expect(screen.getByRole("button", { name: "ٹرانسکرائب کریں" })).toHaveClass("el-button--primary");
    expect(screen.getByRole("button", { name: "حذف کریں" })).toHaveClass("el-button--quiet");
    expect(card.querySelector(".el-mini__text"), "the line follows the window's right-to-left").not.toHaveAttribute("dir");
    unmount();
    const deleted = draw(small({ done: makeCallDone({ id: "p1", kind: "delete", callerName: "Ali", durationMs: 158_000 }) }));
    const done = await screen.findByTestId("after-call-mini-done");
    expect(done).toHaveTextContent("حذف ہو گئی");
    // "Ali · 2:38" in the window's direction (dir="auto" took it left to right from the Latin name), the name isolated.
    expect(done.querySelector(".el-mini__text")).not.toHaveAttribute("dir");
    expect(done.querySelector(".el-mini__text > bdi")).toHaveTextContent("Ali");
    // Undo is the app's own word everywhere (واپس لیں is Revoke in the approved terms).
    expect(screen.getByRole("button", { name: "واپس کریں" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "واپس لیں" })).toBeNull();
    expect(UR["call_choice_context.undo"], "no word of its own for the call cards").toBeUndefined();
    deleted.unmount();
    draw(small({ group: makeCallGroup([makeCallDone({ id: "p1", kind: "delete", callerName: "Ali" })]) }));
    const group = await screen.findByTestId("call-group");
    expect(group, "the grouped card says it is Urdu, so it gets Nastaliq's sizes").toHaveAttribute("lang", "ur");
    expect(within(group).getByRole("button", { name: "واپس کریں: Ali" })).toBeInTheDocument();
    expect(within(group).getByRole("button", { name: "بند کریں" }), "its close button speaks Urdu too").toBeInTheDocument();
  });
});

describe("beside the pill, in the pill's look (the stylesheet says so)", () => {
  const css = readFileSync(join(__dirname, "../styles/v2.css"), "utf8");
  const rule = (selector: string) => {
    const at = css.indexOf(`\n${selector} {`);
    return at < 0 ? "" : css.slice(at, css.indexOf("}", at));
  };

  it("the small and the grouped card are the pill's dark surface, words and edge, in both themes", () => {
    const card = rule(".el-mini-stack :is(.el-mini, .el-aftercall)");
    for (const role of ["surface", "text", "border"]) expect(card).toContain(`var(--el-role-hud-${role})`);
    expect(card).toContain("var(--el-component-pill-shadow)");
    expect(card, "a solid surface: the card's window has no material under it").not.toContain("hud-veil");
  });

  it("its quiet words, errors, line and buttons take the HUD's roles, never the page's", () => {
    expect(rule(".el-mini-stack :is(.el-mini__status, .el-secondary)")).toContain("var(--el-role-hud-text-secondary)");
    expect(rule(".el-mini-stack :is(.el-mini__error, .el-field__error)")).toContain("var(--el-role-hud-danger)");
    expect(rule(".el-mini-stack .el-mini__line")).toContain("var(--el-role-hud-separator)");
    expect(rule(".el-mini-stack .el-mini__line > span")).toContain("var(--el-role-hud-accent)");
    expect(rule(".el-mini-stack .el-mini--held .el-mini__line > span")).toContain("var(--el-role-hud-text-secondary)");
    expect(rule(".el-mini-stack .el-button--quiet")).toContain("var(--el-role-hud-text)");
    expect(rule(".el-mini-stack .el-button--quiet:hover:not(:disabled)")).toContain("var(--el-role-hud-hover)");
    const transcribe = rule(".el-mini-stack .el-button--primary");
    expect(transcribe, "the accent with the surface's colour in it (5.6:1)").toContain("background: var(--el-role-hud-accent); color: var(--el-role-hud-surface)");
    expect(rule(".el-mini-stack :focus-visible")).toContain("var(--el-role-hud-accent)");
  });

  it("in Urdu a call's row gives what was done the whole first line, the name and the buttons the second", () => {
    const row = ".el-mini-stack .el-aftercall:lang(ur) .el-aftercall__done--row";
    expect(rule(row)).toContain("flex-wrap: wrap");
    expect(rule(`${row} > .el-aftercall__done-text`)).toContain("display: contents");
    expect(rule(`${row} > .el-aftercall__done-text > .el-body-strong`)).toContain("flex: 0 0 calc(100% + var(--el-space-8) * 2)");
    expect(rule(`${row} > .el-aftercall__done-text > .el-aftercall__done-name`), "room of its own: never on the first line").toContain("flex: 1 1 var(--el-space-64)");
  });
});

describe("the whole small card in its window", () => {
  beforeEach(setup);
  afterEach(() => {
    localStorage.clear();
    resetLanguageForTests();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  /** The window's view `view` px tall (its root fills it); the card's stack drawn down to `drawn()`. */
  function layout(view: number, drawn: () => number) {
    const watchers: (() => void)[] = [];
    vi.stubGlobal("ResizeObserver", class {
      constructor(measure: () => void) { watchers.push(measure); }
      observe() {}
      unobserve() {}
      disconnect() {}
    });
    vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
      const bottom = this.classList.contains("el-mini-stack") ? drawn() : view;
      return { x: 0, y: 0, top: 0, left: 0, right: 344, width: 344, bottom, height: bottom, toJSON: () => ({}) } as DOMRect;
    });
    vi.spyOn(HTMLElement.prototype, "clientHeight", "get").mockReturnValue(view);
    return () => watchers.forEach((measure) => measure());
  }

  it("in Urdu and at the largest text size, the card asks for the height it draws past the window's foot", async () => {
    resetLanguageForTests(UR);
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    // Nastaliq's lines and buttons: the Urdu card drawn 104 px tall (with its shadow's room) in the 96 px window.
    let drawn = 104;
    const resized = layout(96, () => drawn);
    draw(small({ ask: ali() }));
    await screen.findByTestId("after-call-mini");
    await waitFor(() => expect(callsOf("call_card_fit")).toEqual([{ needed: 104, view: 96 }]));
    // The largest text size: the web view draws it twice as big, still in its 96 px view; asked once more.
    drawn = 208;
    resized();
    await waitFor(() => expect(callsOf("call_card_fit").at(-1)).toEqual({ needed: 208, view: 96 }));
    // Measured again at the same size: asked once only.
    resized();
    await new Promise((done) => requestAnimationFrame(done));
    expect(callsOf("call_card_fit")).toHaveLength(2);
  });

  it("in English at 100 % the card fits the window it has: nothing is asked", async () => {
    layout(96, () => 84);
    draw(small({ ask: ali() }));
    await screen.findByTestId("after-call-mini");
    await flushAsync();
    expect(callsOf("call_card_fit")).toEqual([]);
  });
});

describe("the after-call window picks the small card only when the core says so", () => {
  beforeEach(setup);
  afterEach(() => vi.unstubAllGlobals());

  async function open(state: AfterCallState) {
    respond("after_call_state", state);
    const view = render(<ReviewApp />);
    await waitFor(() => expect(callsOf("after_call_state").length).toBeGreaterThan(0));
    await flushAsync();
    return view;
  }

  it("compact: the small card, in a window that fits it", async () => {
    const { container } = await open(small({ ask: ali({ deadlineAt: new Date(Date.now() + 8_000).toISOString() }) }));
    await waitFor(() => expect(mini()).toBeInTheDocument());
    expect(container.querySelector(".review-root")).toHaveClass("el-mini-root");
    expect(screen.queryByTestId("keep-chip")).toBeNull();
  });

  it("one status region at the window's root, there before any card, says each card as it comes", async () => {
    await open(small());
    const region = screen.getByRole("status");
    expect(region).toHaveClass("sr-only");
    expect(region).toHaveAttribute("aria-live", "polite");
    expect(region).toBeEmptyDOMElement();
    expect(region.parentElement).toHaveClass("review-root");
    expect(region).not.toHaveAttribute("data-hit");
    await emitEvent("aftercall:state", small({ ask: ali({ deadlineAt: new Date(Date.now() + 8_000).toISOString() }) }));
    await waitFor(() => expect(mini()).toBeInTheDocument());
    expect(screen.getByRole("status")).toBe(region);
    expect(region).toHaveTextContent(/^Ali · 2:38 saved$/);
    await emitEvent("aftercall:state", small({ done: makeCallDone({ id: "p1", kind: "delete", callerName: "Ali", durationMs: 158_000 }) }));
    await waitFor(() => expect(region).toHaveTextContent(/^Deleted · Ali$/));
    expect(screen.getAllByRole("status")).toEqual([region]);
    await emitEvent("aftercall:state", small({ group: makeCallGroup([makeCallDone({ id: "a", kind: "audio" }), makeCallDone({ id: "b", kind: "delete" })]) }));
    await waitFor(() => expect(region).toHaveTextContent(/^2 calls$/));
    expect(screen.getAllByRole("status"), "the grouped card is no second status").toEqual([region]);
    await emitEvent("aftercall:state", small());
    await waitFor(() => expect(region).toBeEmptyDOMElement());
    expect(screen.getByRole("status")).toBe(region);
  });

  it("flag off (no compact): the card as before", async () => {
    const { container } = await open(makeAfterCallState({ ask: makeChipItem("p1", { callerName: "Ali" }) }));
    await waitFor(() => expect(screen.getByTestId("keep-chip")).toBeInTheDocument());
    expect(screen.getByTestId("keep-chip")).toHaveTextContent("Close to keep audio only");
    expect(container.querySelector(".review-root")!.className).toBe("review-root");
    expect(mini()).toBeNull();
    expect(callsOf("call_card_hover")).toEqual([]);
  });
});
