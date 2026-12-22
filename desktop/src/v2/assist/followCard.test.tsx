// Card v2's window follows its card (overlay/follow.rs): what the page measures and when it tells the core.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, render } from "@testing-library/react";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { MENU_LIFT, liftMenu, menuHeight, neededHeight, useCardFollows, usePulled } from "./followCard";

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
    <div class="el-assist__bar"></div><div class="el-assist__scroll"><div class="el-assist__body"><div class="said"></div></div></div><div class="chips"></div>
    ${menu ? '<div class="el-assist__menu--v2" style="position: fixed"></div>' : ""}</section></div>`;
  const $ = (s: string) => document.querySelector<HTMLElement>(s)!;
  const card = window - 16;
  const scroll = card - 40 - 40 - 16;
  box($(".el-assist-root"), 0, window);
  box($(".el-assist"), 8, card);
  box($(".el-assist__bar"), 9, 40);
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

  it("⋯ open is a need of its own: the card's stays as it is, and the menu's is all of it under the header", () => {
    expect(neededHeight(laidOut(240, 40, { top: 64, content: 320 })), "the card's, as with ⋯ closed").toBe(neededHeight(laidOut(240, 40)));
    expect(menuHeight(laidOut(240, 40, { top: 64, content: 320 }))).toBe(64 + 320 + 8);
    expect(menuHeight(laidOut(440, 328, { top: 64, content: 200 }))).toBe(64 + 200 + 8);
    expect(menuHeight(laidOut(440, 328)), "closed: no need").toBeNull();
  });

  it("⋯ in a window too short for it rises over the header, never above it, and still asks for all of its height", () => {
    // 240 tall: under the header at 64 it has 168 of its 320; the header's top is at 9, so it rises 55.
    const root = laidOut(240, 40, { top: 64, content: 320 });
    const menu = root.querySelector<HTMLElement>(".el-assist__menu--v2")!;
    expect(liftMenu(menu)).toBe(55);
    expect(menu.style.getPropertyValue(MENU_LIFT)).toBe("55px");
    // Where it opens is what it asks for (the window grows that far when it may, and then it comes down again).
    box(menu, 64 - 55, 168 + 55);
    expect(menuHeight(root)).toBe(64 + 320 + 8);
    // Room for it whole: no lift.
    const roomy = laidOut(440, 100, { top: 64, content: 300 }).querySelector<HTMLElement>(".el-assist__menu--v2")!;
    expect(liftMenu(roomy)).toBe(0);
    expect(roomy.style.getPropertyValue(MENU_LIFT)).toBe("");
    // A little short: only as much as it needs.
    const short = laidOut(360, 100, { top: 64, content: 300 }).querySelector<HTMLElement>(".el-assist__menu--v2")!;
    expect(liftMenu(short)).toBe(300 - (360 - 64 - 8));
  });

  it("screen help's middle (the look and its answer) scrolls what the window doesn't show: the window grows for it", () => {
    // A 440 px window: the card's answer (100 px, all shown), then the panel, whose middle shows 121 px of its 221.
    document.body.innerHTML = `<div class="el-assist-root" style="padding-bottom: 8px"><section class="el-assist">
      <div class="el-assist__bar"></div><div class="el-assist__scroll"><div class="said"></div></div>
      <section class="el-sh"><div class="controls"></div><div class="el-sh__scroll"><div class="look"></div></div></section></section></div>`;
    const $ = (s: string) => document.querySelector<HTMLElement>(s)!;
    box($(".el-assist-root"), 0, 440);
    box($(".el-assist"), 8, 424);
    box($(".el-assist__bar"), 9, 40);
    box($(".el-assist__scroll"), 57, 100);
    box($(".said"), 57, 100);
    box($(".el-sh"), 165, 268);
    box($(".controls"), 165, 139);
    box($(".el-sh__scroll"), 312, 121);
    box($(".look"), 312, 221);
    expect(neededHeight($(".el-assist-root"))).toBe(440 + 100);
  });

  it("the plan's line takes the answer's room: the window grows for it only as far as the answer can't give it", () => {
    // A 212 px window that follows its card: a 100 px answer, all of it showing. The plan's line (40 px and the card's
    // 8 px gap) comes just above the chips; the answer has `area` px left and scrolls the rest.
    const withLine = (area: number, passing = true) => {
      document.body.innerHTML = `<div class="el-assist-root" style="padding-bottom: 8px"><section class="el-assist" style="row-gap: 8px">
        <div class="el-assist__bar"></div><div class="el-assist__scroll"><div class="el-assist__body"><div class="said"></div></div></div>
        <p class="plan" ${passing ? "data-passing" : ""}></p><div class="chips"></div></section></div>`;
      const $ = (s: string) => document.querySelector<HTMLElement>(s)!;
      box($(".el-assist-root"), 0, 212);
      box($(".el-assist"), 8, 196);
      box($(".el-assist__bar"), 9, 40);
      box($(".el-assist__scroll"), 57, area);
      box($(".el-assist__body"), 57, area);
      box($(".said"), 57, 100);
      box($(".plan"), 57 + area + 8, 40);
      box($(".chips"), 57 + area + 56, 40);
      return $(".el-assist-root");
    };
    expect(neededHeight(laidOut(212, 100)), "before it").toBe(212);
    expect(neededHeight(withLine(52)), "the answer gives all 48: the window stays, the chips with it").toBe(212);
    expect(neededHeight(withLine(80)), "it can give 20: the window grows by the other 28 only").toBe(240);
    expect(neededHeight(withLine(52, false)), "anything else under the answer grows the window for all of it").toBe(260);
  });

  it("half a px a box rounds away still counts: the window grows for it, never cutting a field's border off", () => {
    // Urdu's lines land on half px: the panel is 74.5 px tall (a 1 px border, so 73.5 inside) and holds 74 (its 4 px
    // padding and its controls, 70 px). clientHeight says 74 inside, nothing over.
    document.body.innerHTML = `<div class="el-assist-root" style="padding-bottom: 8px"><section class="el-assist">
      <div class="el-assist__bar"></div><section class="el-sh" style="padding-top: 4px"><div class="controls"></div></section></section></div>`;
    const $ = (s: string) => document.querySelector<HTMLElement>(s)!;
    box($(".el-assist-root"), 0, 412);
    box($(".el-assist"), 8, 396);
    box($(".el-assist__bar"), 9, 40);
    box($(".el-sh"), 320.5, 74.5);
    Object.defineProperty($(".el-sh"), "offsetHeight", { configurable: true, value: 75 });
    Object.defineProperty($(".el-sh"), "clientHeight", { configurable: true, value: 74 });
    box($(".controls"), 325.5, 70);
    // The card holds 9 to 395 (386 px) and its panel half a px more: 8 above it, 386.5, and the root's 8 under it.
    expect(neededHeight($(".el-assist-root"))).toBe(403);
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

function Following({ session, on = true, screenAnswer = false }: { session: string | null; on?: boolean; screenAnswer?: boolean }) {
  const pulled = usePulled();
  useCardFollows(on, session, pulled, screenAnswer);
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
    expect(callsOf("assist_card_fit")).toEqual([{ needed: 212, menu: null, view: 440, session: "as-1", screenAnswer: false }]);
    // The same again: nothing new to say.
    root.querySelector(".said")!.setAttribute("data-x", "1");
    await frames();
    expect(callsOf("assist_card_fit")).toHaveLength(1);
    // A longer answer: said at once.
    box(root.querySelector<HTMLElement>(".said")!, 57, 300);
    root.querySelector(".said")!.setAttribute("data-x", "2");
    await frames();
    expect(callsOf("assist_card_fit").at(-1)).toEqual({ needed: 412, menu: null, view: 440, session: "as-1", screenAnswer: false });
    // The call ended: the same card, with no call (the core lets the window come down).
    view.rerender(<Following session={null} />);
    await act(flushAsync);
    expect(callsOf("assist_card_fit").at(-1)).toEqual({ needed: 412, menu: null, view: 440, session: null, screenAnswer: false });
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
    expect(callsOf("assist_card_fit").at(-1)).toEqual({ needed: 412, menu: null, view: 440, session: "as-1", screenAnswer: false });
  });

  it("⋯ opened on a short card is said as a need of its own, and closing it says the card's height alone again", async () => {
    laidOut(440, 100);
    render(<Following session="as-1" />, { container: document.body.appendChild(document.createElement("div")) });
    await act(flushAsync);
    const card = document.querySelector<HTMLElement>(".el-assist")!;
    const menu = card.appendChild(document.createElement("div"));
    menu.className = "el-assist__menu--v2";
    box(menu, 64, 340);
    Object.defineProperty(menu, "scrollHeight", { configurable: true, value: 340 });
    await frames();
    expect(callsOf("assist_card_fit").at(-1)).toEqual({ needed: 212, menu: 64 + 340 + 8, view: 440, session: "as-1", screenAnswer: false });
    menu.remove();
    await frames();
    expect(callsOf("assist_card_fit").at(-1), "the card's own height: the window comes back to it").toEqual({ needed: 212, menu: null, view: 440, session: "as-1", screenAnswer: false });
  });

  it("says when screen help shows an answer (the window may grow taller then)", async () => {
    laidOut(440, 100);
    const view = render(<Following session="as-1" />, { container: document.body.appendChild(document.createElement("div")) });
    await act(flushAsync);
    view.rerender(<Following session="as-1" screenAnswer />);
    await act(flushAsync);
    expect(callsOf("assist_card_fit").at(-1)).toEqual({ needed: 212, menu: null, view: 440, session: "as-1", screenAnswer: true });
  });

  it("the card before v2 never asks", async () => {
    laidOut(440, 100);
    render(<Following session="as-1" on={false} />, { container: document.body.appendChild(document.createElement("div")) });
    await act(flushAsync);
    expect(callsOf("assist_card_fit")).toEqual([]);
  });
});
