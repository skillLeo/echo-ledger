// The card after a call can be put away and moved in every state and in each of its three looks: a × named in the
// window's language, Esc, two fingers sideways (either way; a short slide goes back), and a mouse press that moves drags
// its window and never closes it. Closing hides the card and nothing else: no answer, no Undo, no stop, no delete.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import ReviewApp from "../views/review/ReviewApp";
import { AfterCallMini } from "../v2/controls/AfterCallMini";
import { AfterCallStack } from "../v2/controls/AfterCallStack";
import { shownCalls } from "./afterCallCard";
import type { AfterCallState } from "./ipc";
import { resetLanguageForTests } from "../i18n";
import { KEPT_LANGUAGE_KEY } from "../i18n/language";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondAll, respondWith, setWindowLabel } from "../test/tauri";
import { makeAfterCallState, makeCallDone, makeCallGroup, makeChipItem } from "../test/fixtures";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../test/tauri")).eventModule);
vi.mock("@tauri-apps/api/webviewWindow", async () => (await import("../test/tauri")).windowModule);

const UR = JSON.parse(readFileSync(join(__dirname, "../i18n/ur.json"), "utf8")) as Record<string, string>;

class NoopResizeObserver {
  observe() {}
  unobserve() {}
  disconnect() {}
}

/** Everything a card may ask of the core about its recording: closing asks for none of it. */
const TOUCHES = ["call_card_answer", "call_undo", "call_group_close", "call_done_transcribe", "call_always", "call_rule_offer", "call_choice",
  "pending_open", "pending_keep", "pending_keep_audio", "pending_delete", "pending_discard", "stop_recording", "cancel_recording"];

const STATES: [string, Partial<AfterCallState>, string[]][] = [
  ["asking", { ask: makeChipItem("p1", { callerName: "Ali" }) }, ["p1"]],
  ["asking, more calls under it", { ask: makeChipItem("p1", { callerName: "Ali" }), held: [makeCallDone({ id: "h1", kind: "delete" })] }, ["p1", "h1"]],
  ["Transcribing…", { done: makeCallDone({ id: "p1", kind: "transcribe" }) }, ["p1"]],
  ["Saved as audio", { done: makeCallDone({ id: "p1", kind: "audio", offerAlways: "always_audio" }) }, ["p1"]],
  ["Deleted", { done: makeCallDone({ id: "p1", kind: "delete" }) }, ["p1"]],
  ["several calls", { group: makeCallGroup([makeCallDone({ id: "g1", kind: "audio" }), makeCallDone({ id: "g2", kind: "delete" })]) }, ["g1", "g2"]],
];

type Look = "small" | "new" | "classic";
const LOOKS: Look[] = ["small", "new", "classic"];
const CASES = LOOKS.flatMap((look) => STATES.map(([name, state, ids]) => [look, name, state, ids] as const));

/** Draws one look as its window does; a part the page drops is gone from it. */
async function draw(look: Look, over: Partial<AfterCallState>) {
  const state = makeAfterCallState({ ...over, compact: look === "small" });
  const onGone = vi.fn();
  if (look === "classic") {
    respond("after_call_state", state);
    render(<ReviewApp />);
    await waitFor(() => expect(document.querySelector(".call-card")).not.toBeNull());
  } else {
    render(look === "small" ? <AfterCallMini state={state} onGone={onGone} /> : <AfterCallStack state={state} onGone={onGone} />);
  }
  await flushAsync();
  return { onGone, card: document.querySelector<HTMLElement>("section[data-hit]")! };
}

const closeButtons = () => screen.getAllByRole("button", { name: "Close" });
const hidden = () => callsOf("call_card_hide");
const nothingTouched = () => {
  for (const command of TOUCHES) expect(callsOf(command), command).toEqual([]);
};
const slide = (card: HTMLElement, ...steps: number[]) => {
  for (const deltaX of steps) fireEvent.wheel(card, { deltaX, deltaY: 2 });
};
/** Longer than a slide's end and the way back or off. */
const settled = () => act(() => new Promise<void>((done) => setTimeout(done, 450)));

beforeEach(() => {
  resetTauriMock();
  setWindowLabel("review");
  vi.stubGlobal("ResizeObserver", NoopResizeObserver);
  respondAll({ overlay_set_hit_regions: undefined, call_card_hover: undefined, call_undo_hover: undefined, call_card_fit: undefined, call_card_hide: undefined, pill_drag: undefined, overlay_reset_place: undefined, call_card_menu: undefined });
  respondAll(Object.fromEntries(TOUCHES.map((command) => [command, undefined])));
});
afterEach(() => {
  localStorage.clear();
  resetLanguageForTests();
  vi.unstubAllGlobals();
});

describe("closing the card after a call", () => {
  it.each(CASES)("%s look, %s: one × that hides these calls' card and touches nothing", async (look, _name, state, ids) => {
    await draw(look, state);
    expect(closeButtons()).toHaveLength(1);
    fireEvent.click(closeButtons()[0]);
    await flushAsync();
    expect(hidden()).toEqual([{ ids }]);
    nothingTouched();
  });

  it.each(CASES)("%s look, %s: Esc does the same", async (look, _name, state, ids) => {
    await draw(look, state);
    fireEvent.keyDown(window, { key: "Escape" });
    await flushAsync();
    expect(hidden()).toEqual([{ ids }]);
    nothingTouched();
  });

  it("works while an answer is still on its way", async () => {
    await draw("small", { done: makeCallDone({ id: "p1", kind: "transcribe" }) });
    fireEvent.click(screen.getByRole("button", { name: "Undo" }));
    fireEvent.click(closeButtons()[0]);
    await flushAsync();
    expect(hidden()).toEqual([{ ids: ["p1"] }]);
  });

  it("is there on a card that says why an answer failed", async () => {
    fail("call_undo", "Too late to undo: it was already done.");
    await draw("small", { done: makeCallDone({ id: "p1", kind: "delete" }) });
    fireEvent.click(screen.getByRole("button", { name: "Undo" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Too late to undo");
    fireEvent.click(closeButtons()[0]);
    await flushAsync();
    expect(hidden()).toEqual([{ ids: ["p1"] }]);
  });

  it("is called بند کریں in Urdu, at the end of the first line", async () => {
    resetLanguageForTests(UR);
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    render(<AfterCallMini state={makeAfterCallState({ compact: true, done: makeCallDone({ id: "p1", kind: "transcribe" }) })} onGone={() => undefined} />);
    const close = await screen.findByRole("button", { name: "بند کریں" });
    expect(document.documentElement).toHaveAttribute("dir", "rtl");
    expect(close.parentElement).toHaveClass("el-mini__row");
    expect(close.parentElement!.lastElementChild).toBe(close);
  });

  it("takes the card's place by the language's direction, never by left or right", () => {
    const v2 = readFileSync(join(__dirname, "../v2/styles/v2.css"), "utf8");
    const rule = v2.slice(v2.indexOf("\n.el-mini__close {"));
    expect(rule.slice(0, rule.indexOf("}"))).toMatch(/margin-inline-end:/);
    expect(rule.slice(0, rule.indexOf("}"))).not.toMatch(/left|right|absolute/);
  });

  it("keeps a call that came to the card meanwhile on screen", async () => {
    respond("after_call_state", makeAfterCallState({ group: makeCallGroup([makeCallDone({ id: "g1" }), makeCallDone({ id: "g2" })]) }));
    render(<ReviewApp />);
    await screen.findByTestId("call-group");
    fireEvent.click(closeButtons()[0]);
    await emitEvent("aftercall:state", makeAfterCallState({ group: makeCallGroup(["g1", "g2", "g3"].map((id) => makeCallDone({ id }))) }));
    await flushAsync();
    expect(hidden()).toEqual([{ ids: ["g1", "g2"] }]);
    expect(screen.getAllByTestId("call-group-row")).toHaveLength(3);
  });

  it("names every call on the card, each once", () => {
    const done = makeCallDone({ id: "a" });
    expect(shownCalls(makeAfterCallState({ ask: makeChipItem("p1"), held: [done], group: makeCallGroup([done, makeCallDone({ id: "b" })]) }))).toEqual(["p1", "a", "b"]);
    expect(shownCalls(makeAfterCallState())).toEqual([]);
  });
});

describe("two fingers sideways", () => {
  it.each(LOOKS.flatMap((look) => [[look, "left", 60], [look, "right", -60]] as const))("%s look: the card follows to the %s and closes", async (look, _side, step) => {
    const { card } = await draw(look, { done: makeCallDone({ id: "p1", kind: "transcribe" }) });
    slide(card, step, step, step);
    // Scrolling right moves the card left, as a finger would.
    expect(card.style.transform).toBe(`translateX(${-3 * step}px)`);
    expect(card.dataset.slide).toBe("follow");
    expect(hidden(), "not before the fingers are done").toEqual([]);
    await waitFor(() => expect(hidden()).toEqual([{ ids: ["p1"] }]));
    nothingTouched();
  });

  it.each(LOOKS)("%s look: a short slide goes back to its place and closes nothing", async (look) => {
    const { card } = await draw(look, { ask: makeChipItem("p1") });
    slide(card, 20, 20);
    expect(card.style.transform).toBe("translateX(-40px)");
    await settled();
    expect(card.style.transform).toBe("");
    expect(card.style.opacity).toBe("");
    expect(hidden()).toEqual([]);
    nothingTouched();
  });

  it("up and down stays the window's scroll", async () => {
    const { card } = await draw("small", { done: makeCallDone({ id: "p1" }) });
    for (let i = 0; i < 5; i++) fireEvent.wheel(card, { deltaX: 10, deltaY: 80 });
    await settled();
    expect(card.style.transform).toBe("");
    expect(hidden()).toEqual([]);
  });

  it("the row it slides in hears the fingers until the card is back", async () => {
    const { card } = await draw("small", { done: makeCallDone({ id: "p1" }) });
    slide(card, 20, 20);
    expect(card.parentElement).toHaveAttribute("data-hit");
    await settled();
    expect(card.parentElement).not.toHaveAttribute("data-hit");
  });

  it.each(["small", "classic"] as const)("%s look: a card the core took away before it answered leaves no hit region behind", async (look) => {
    const compact = look === "small";
    let answer: () => void = () => undefined;
    respondWith("call_card_hide", () => new Promise<void>((done) => { answer = done; }));
    respond("after_call_state", makeAfterCallState({ compact, done: makeCallDone({ id: "p1", kind: "transcribe" }) }));
    render(<ReviewApp />);
    await waitFor(() => expect(document.querySelector("section[data-hit]")).not.toBeNull());
    const card = document.querySelector<HTMLElement>("section[data-hit]")!;
    const row = card.parentElement!;
    slide(card, 60, 60, 60);
    expect(row).toHaveAttribute("data-hit");
    await waitFor(() => expect(hidden()).toEqual([{ ids: ["p1"] }]));
    // The core's empty state first, its answer after it.
    await emitEvent("aftercall:state", makeAfterCallState({ compact }));
    await flushAsync();
    expect(card.isConnected).toBe(false);
    expect(row.isConnected, "the row outlives the card").toBe(true);
    expect(document.querySelectorAll("[data-hit]"), "nothing seen, nothing that takes a click").toHaveLength(0);
    answer();
    await settled();
    expect(document.querySelectorAll("[data-hit]")).toHaveLength(0);
  });

  it.each(LOOKS)("%s look: a call that joins the card while it slides off still shows", async (look) => {
    const calls = (...ids: string[]) => makeAfterCallState({ compact: look === "small", group: makeCallGroup(ids.map((id) => makeCallDone({ id }))) });
    const drawn = (state: AfterCallState) => (look === "small" ? <AfterCallMini state={state} onGone={() => undefined} /> : <AfterCallStack state={state} onGone={() => undefined} />);
    let join: () => Promise<void>;
    if (look === "classic") {
      respond("after_call_state", calls("g1", "g2"));
      render(<ReviewApp />);
      join = async () => emitEvent("aftercall:state", calls("g1", "g2", "g3"));
    } else {
      const view = render(drawn(calls("g1", "g2")));
      join = async () => view.rerender(drawn(calls("g1", "g2", "g3")));
    }
    const card = await screen.findByTestId("call-group");
    slide(card, 60, 60, 60);
    await waitFor(() => expect(card.dataset.slide).toBe("leave"), { interval: 5 });
    await join();
    await waitFor(() => expect(hidden().length).toBeGreaterThan(0));
    expect(hidden(), "only the calls that were on it when the slide began").toEqual([{ ids: ["g1", "g2"] }]);
    await waitFor(() => expect(card.style.transform).toBe(""));
    expect(card.isConnected && card.style.opacity).toBe("");
    expect(screen.getAllByTestId("call-group-row")).toHaveLength(3);
    nothingTouched();
  });

  it("a card the core could not hide comes back and says why", async () => {
    fail("call_card_hide", "Something went wrong.");
    const { card, onGone } = await draw("small", { done: makeCallDone({ id: "p1" }) });
    slide(card, 60, 60, 60);
    expect(await screen.findByRole("alert")).toHaveTextContent("Something went wrong.");
    await waitFor(() => expect(card.style.transform).toBe(""));
    expect(onGone).not.toHaveBeenCalled();
  });

  it("with reduced motion it closes with no way off drawn", async () => {
    vi.stubGlobal("matchMedia", (query: string) => ({ matches: query.includes("reduce"), media: query, addEventListener() {}, removeEventListener() {} }));
    const { card } = await draw("small", { done: makeCallDone({ id: "p1" }) });
    slide(card, 60, 60, 60);
    await waitFor(() => expect(hidden()).toEqual([{ ids: ["p1"] }]));
    expect(card.dataset.slide).not.toBe("leave");
  });
});

describe("a mouse press that moves", () => {
  const drag = (from: Element, by: number) => {
    fireEvent.mouseDown(from, { button: 0, screenX: 500, screenY: 300 });
    fireEvent.mouseMove(window, { buttons: 1, screenX: 500 + by, screenY: 300 });
    fireEvent.mouseMove(window, { buttons: 1, screenX: 500 + by * 2, screenY: 300 });
    fireEvent.mouseUp(window);
  };

  it.each(CASES)("%s look, %s: drags the window once and closes nothing", async (look, _name, state) => {
    const { card } = await draw(look, state);
    drag(card, 200);
    await settled();
    expect(callsOf("pill_drag")).toHaveLength(1);
    expect(card.style.transform).toBe("");
    expect(hidden()).toEqual([]);
    nothingTouched();
  });

  it("under 4 px is still a click", async () => {
    const { card } = await draw("small", { done: makeCallDone({ id: "p1" }) });
    drag(card, 1);
    expect(callsOf("pill_drag")).toEqual([]);
  });

  it("on a button is the button's: Undo and × never drag", async () => {
    await draw("small", { done: makeCallDone({ id: "p1", kind: "delete" }) });
    drag(screen.getByRole("button", { name: "Undo" }), 50);
    drag(closeButtons()[0], 50);
    expect(callsOf("pill_drag")).toEqual([]);
    fireEvent.click(screen.getByRole("button", { name: "Undo" }));
    await flushAsync();
    expect(callsOf("call_undo")).toEqual([{ id: "p1" }]);
  });

  it("on the name drags too, and the click it ends in opens nothing; the next click does", async () => {
    await draw("small", { ask: makeChipItem("p1", { callerName: "Ali" }) });
    const name = screen.getByRole("button", { name: "Ali" });
    drag(name, 50);
    // A mouse's click counts its presses; a key's counts none (the next test).
    fireEvent.click(name, { detail: 1 });
    await flushAsync();
    expect(callsOf("pill_drag")).toHaveLength(1);
    expect(callsOf("pending_open")).toEqual([]);
    fireEvent.pointerDown(name, { button: 0, pointerId: 2 });
    fireEvent.click(name);
    await flushAsync();
    expect(callsOf("pending_open")).toEqual([{ id: "p1", rename: true }]);
  });

  it.each([["a key's or a screen reader's", 0], ["a mouse's", 1]] as const)("the first click after a drag counts on Undo and ×: %s", async (_who, detail) => {
    const { card } = await draw("small", { done: makeCallDone({ id: "p1", kind: "delete" }) });
    // The system's drag ate the release's own click, so nothing came between the drag and these.
    drag(card, 50);
    fireEvent.click(screen.getByRole("button", { name: "Undo" }), { detail });
    await flushAsync();
    expect(callsOf("call_undo")).toEqual([{ id: "p1" }]);
    drag(card, 50);
    fireEvent.click(closeButtons()[0], { detail });
    await flushAsync();
    expect(hidden()).toEqual([{ ids: ["p1"] }]);
  });

  it("the name opens on a key's first press after a drag", async () => {
    const { card } = await draw("small", { ask: makeChipItem("p1", { callerName: "Ali" }) });
    drag(card, 50);
    fireEvent.click(screen.getByRole("button", { name: "Ali" }), { detail: 0 });
    await flushAsync();
    expect(callsOf("pending_open")).toEqual([{ id: "p1", rename: true }]);
  });
});

describe("Reset position", () => {
  const show = async (compact: boolean, over: Partial<AfterCallState>) => {
    respond("after_call_state", makeAfterCallState({ compact, ...over }));
    render(<ReviewApp />);
    await waitFor(() => expect(document.querySelector("section[data-hit]")).not.toBeNull());
    return document.querySelector<HTMLElement>("section[data-hit]")!;
  };
  const resets = () => callsOf("overlay_reset_place");

  it.each([true, false].flatMap((compact) => STATES.map(([name, state]) => [compact ? "small" : "classic", name, compact, state] as const)))("%s look, %s: a right-click offers it, and it touches nothing else", async (_look, _name, compact, state) => {
    const card = await show(compact, state);
    expect(screen.queryByRole("menu")).toBeNull();
    fireEvent.contextMenu(card, { clientX: 40, clientY: 30 });
    const menu = screen.getByRole("menu", { name: "After-call card" });
    expect(menu, "the window takes the click").toHaveAttribute("data-hit");
    const item = screen.getByRole("menuitem", { name: "Reset position" });
    expect(item).toHaveFocus();
    fireEvent.click(item);
    await flushAsync();
    expect(resets()).toHaveLength(1);
    expect(screen.queryByRole("menu")).toBeNull();
    expect(card.isConnected).toBe(true);
    expect(hidden()).toEqual([]);
    nothingTouched();
  });

  it("Esc closes the menu, the next Esc the card; a press on the card closes the menu too", async () => {
    const card = await show(true, { done: makeCallDone({ id: "p1" }) });
    fireEvent.contextMenu(card);
    fireEvent.keyDown(screen.getByRole("menuitem"), { key: "Escape" });
    await flushAsync();
    expect(screen.queryByRole("menu")).toBeNull();
    expect(hidden()).toEqual([]);
    fireEvent.contextMenu(card);
    fireEvent.pointerDown(card, { button: 0 });
    expect(screen.queryByRole("menu")).toBeNull();
    fireEvent.keyDown(window, { key: "Escape" });
    await flushAsync();
    expect(hidden()).toEqual([{ ids: ["p1"] }]);
    expect(resets()).toEqual([]);
  });

  const menuCalls = () => callsOf("call_card_menu");

  it.each([true, false].flatMap((compact) => STATES.map(([name, state]) => [compact ? "small" : "classic", name, compact, state] as const)))("%s look, %s: the card's time waits while the menu is open, also with the mouse on it", async (_look, _name, compact, state) => {
    const card = await show(compact, state);
    fireEvent.pointerEnter(card);
    expect(menuCalls()).toEqual([]);
    fireEvent.contextMenu(card);
    expect(menuCalls()).toEqual([{ open: true }]);
    // Onto the menu: for the page the mouse has left the card. The core is not told the menu closed.
    fireEvent.pointerLeave(card, { relatedTarget: screen.getByRole("menu") });
    fireEvent.pointerEnter(screen.getByRole("menu"));
    await flushAsync();
    expect(menuCalls()).toEqual([{ open: true }]);
    fireEvent.keyDown(screen.getByRole("menuitem"), { key: "Escape" });
    await flushAsync();
    expect(menuCalls()).toEqual([{ open: true }, { open: false }]);
    nothingTouched();
  });

  it.each([
    ["a pick", () => fireEvent.click(screen.getByRole("menuitem"))],
    ["a press beside it", () => fireEvent.pointerDown(document.body)],
    ["its card going", () => emitEvent("aftercall:state", makeAfterCallState({ compact: true }))],
    ["another card in its place", () => emitEvent("aftercall:state", makeAfterCallState({ compact: true, done: makeCallDone({ id: "p2" }) }))],
  ] as [string, () => unknown][])("the time goes on once the menu is closed by %s", async (_how, close) => {
    fireEvent.contextMenu(await show(true, { done: makeCallDone({ id: "p1" }) }));
    await close();
    await flushAsync();
    expect(screen.queryByRole("menu")).toBeNull();
    expect(menuCalls()).toEqual([{ open: true }, { open: false }]);
  });

  it("the core's longer time for the held card leaves the menu open", async () => {
    const ask = makeChipItem("p1", { callerName: "Ali" });
    fireEvent.contextMenu(await show(true, { ask }));
    await emitEvent("aftercall:state", makeAfterCallState({ compact: true, ask: { ...ask, deadlineAt: new Date(Date.now() + 60_000).toISOString() } }));
    expect(screen.getByRole("menu")).toBeInTheDocument();
    expect(menuCalls()).toEqual([{ open: true }]);
  });

  it("in Urdu it has the face, size and line of the small card's buttons", () => {
    const css = readFileSync(join(__dirname, "../views/controls.css"), "utf8");
    const rule = css.slice(css.indexOf("\n.card-menu:lang(ur) {"));
    const urdu = rule.slice(0, rule.indexOf("}"));
    expect(urdu).toContain('font-family: "EL Urdu Line", var(--el-text-urdu-body-font);');
    expect(urdu).toContain("font-size: var(--el-text-urdu-caption-size);");
    expect(urdu).toContain("line-height: var(--el-text-urdu-caption-line);");
  });

  it("the menu goes with its card, and the next card comes without it", async () => {
    const card = await show(true, { done: makeCallDone({ id: "p1" }) });
    fireEvent.contextMenu(card);
    await emitEvent("aftercall:state", makeAfterCallState({ compact: true }));
    expect(screen.queryByRole("menu")).toBeNull();
    expect(document.querySelectorAll("[data-hit]")).toHaveLength(0);
    await emitEvent("aftercall:state", makeAfterCallState({ compact: true, done: makeCallDone({ id: "p2" }) }));
    expect(screen.queryByRole("menu")).toBeNull();
  });

  it("is named in Urdu", async () => {
    resetLanguageForTests(UR);
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    fireEvent.contextMenu(await show(true, { done: makeCallDone({ id: "p1" }) }));
    expect(screen.getByRole("menu", { name: UR["After-call card"] })).toBeInTheDocument();
    expect(screen.getByRole("menuitem", { name: UR["Reset position"] })).toBeInTheDocument();
  });
});
