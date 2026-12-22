// Card v2's window follows its card (overlay/follow.rs): what the page measures and when it tells the core.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, render } from "@testing-library/react";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { neededHeight, useCardFollows, usePulled } from "./followCard";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

/** Lays an element out as the webview would: its box from `top` to `top + height`, `inner` tall inside its border. */
function box(el: HTMLElement, top: number, height: number, inner = height) {
  el.getBoundingClientRect = () => ({ top, bottom: top + height, height, left: 0, right: 560, width: 560, x: 0, y: top, toJSON: () => ({}) }) as DOMRect;
  Object.defineProperty(el, "offsetHeight", { configurable: true, value: height });
  Object.defineProperty(el, "clientHeight", { configurable: true, value: inner });
  return el;
}

/**
 * The window's root (8 px padding) holding the card: its bar, its scroll area with the answer's body, and the chips. The
 * body is `body` tall and what it holds is `held` tall: less, it has room left over; more, it scrolls.
 */
function laidOut(window: number, held: number, menu?: { top: number; content: number }) {
  document.body.innerHTML = `<div class="el-assist-root" style="padding-bottom: 8px"><section class="el-assist">
    <div class="bar"></div><div class="el-assist__scroll"><div class="el-assist__body"><div class="said"></div></div></div><div class="chips"></div>
    ${menu ? '<div class="el-assist__menu--v2" style="position: fixed"></div>' : ""}</section></div>`;
  const $ = (s: string) => document.querySelector<HTMLElement>(s)!;
  const card = window - 16;
  const scroll = card - 40 - 40 - 16;
  box($(".el-assist-root"), 0, window);
  box($(".el-assist"), 8, card);
  box($(".bar"), 9, 40);
  box($(".el-assist__scroll"), 57, scroll);
  box($(".el-assist__body"), 57, scroll);
  box($(".said"), 57, held);
  box($(".chips"), 57 + scroll + 8, 40);
  if (menu) {
    box($(".el-assist__menu--v2"), menu.top, Math.min(menu.content, window - menu.top - 8));
    Object.defineProperty($(".el-assist__menu--v2"), "scrollHeight", { configurable: true, value: menu.content });
  }
  return $(".el-assist-root");
}

describe("what the card needs", () => {
  afterEach(() => {
    document.body.innerHTML = "";
  });

  it("a short answer: the room left over is taken off, so the window comes down to the card", () => {
    // A 440 px window whose answer holds 100 px of its 328: the card needs 228 px less.
    expect(neededHeight(laidOut(440, 100))).toBe(440 - 228);
  });

  it("a long answer: the part that scrolls is added, so the window grows to show it", () => {
    // A 300 px window shows 188 px of a 500 px answer.
    expect(neededHeight(laidOut(300, 500))).toBe(300 + 500 - 188);
    expect(neededHeight(laidOut(440, 328)), "all of it shows: as it is").toBe(440);
  });

  it("⋯ open counts: the window holds the whole menu", () => {
    expect(neededHeight(laidOut(240, 40, { top: 64, content: 320 }))).toBe(64 + 320 + 8);
    expect(neededHeight(laidOut(440, 328, { top: 64, content: 200 })), "a menu that fits changes nothing").toBe(440);
  });

  it("no card: nothing to say", () => {
    document.body.innerHTML = `<div class="el-assist-root"></div>`;
    expect(neededHeight(document.querySelector<HTMLElement>(".el-assist-root")!)).toBeNull();
  });
});

/** The observers' turn, then two frames: the report is made on the next frame after a change. */
const frames = () => act(async () => {
  await new Promise((r) => setTimeout(r, 0));
  for (let i = 0; i < 2; i++) await new Promise((r) => requestAnimationFrame(() => r(undefined)));
});

function Following({ session, on = true }: { session: string | null; on?: boolean }) {
  const pulled = usePulled();
  useCardFollows(on, session, pulled);
  return <span data-pulled={pulled || undefined} />;
}

describe("telling the core", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("assist_card_fit", null);
    Object.defineProperty(window, "innerHeight", { configurable: true, value: 440 });
  });
  afterEach(() => {
    cleanup();
    document.body.innerHTML = "";
  });

  it("says what the card needs with its call, again only when that changes; none with no call", async () => {
    const root = laidOut(440, 100);
    const view = render(<Following session="as-1" />, { container: document.body.appendChild(document.createElement("div")) });
    await act(flushAsync);
    expect(callsOf("assist_card_fit")).toEqual([{ needed: 212, view: 440, session: "as-1" }]);
    // The same again: nothing new to say.
    root.querySelector(".said")!.setAttribute("data-x", "1");
    await frames();
    expect(callsOf("assist_card_fit")).toHaveLength(1);
    // A longer answer: said at once.
    box(root.querySelector<HTMLElement>(".said")!, 57, 300);
    root.querySelector(".said")!.setAttribute("data-x", "2");
    await frames();
    expect(callsOf("assist_card_fit").at(-1)).toEqual({ needed: 412, view: 440, session: "as-1" });
    // The call ended: the same card, with no call (the core lets the window come down).
    view.rerender(<Following session={null} />);
    await act(flushAsync);
    expect(callsOf("assist_card_fit").at(-1)).toEqual({ needed: 412, view: 440, session: null });
  });

  it("while an edge is pulled it waits, and says it again once let go", async () => {
    laidOut(440, 100);
    render(<Following session="as-1" />, { container: document.body.appendChild(document.createElement("div")) });
    await act(flushAsync);
    expect(callsOf("assist_card_fit")).toHaveLength(1);
    await act(() => emitEvent("overlay:resize", "s"));
    expect(document.querySelector("[data-pulled]")).not.toBeNull();
    box(document.querySelector<HTMLElement>(".said")!, 57, 300);
    document.querySelector(".said")!.setAttribute("data-x", "1");
    await frames();
    expect(callsOf("assist_card_fit"), "nothing while pulled").toHaveLength(1);
    await act(() => emitEvent("overlay:resize", null));
    await act(flushAsync);
    expect(document.querySelector("[data-pulled]")).toBeNull();
    expect(callsOf("assist_card_fit").at(-1)).toEqual({ needed: 412, view: 440, session: "as-1" });
  });

  it("the card before v2 never asks", async () => {
    laidOut(440, 100);
    render(<Following session="as-1" on={false} />, { container: document.body.appendChild(document.createElement("div")) });
    await act(flushAsync);
    expect(callsOf("assist_card_fit")).toEqual([]);
  });
});
