// Card v2's window follows its card (overlay/follow.rs): the page says how tall the card needs to be and the core sets
// the window to it (only growing during a call, at most the height the person dragged it to). The card fills its window,
// so its chips and Help me now stay at the bottom of it and nothing under the card takes or drops a click; what it needs
// is measured from what it holds: its scroll areas' hidden part added, the room they have left over taken off.
import { useEffect, useLayoutEffect, useState } from "react";
import { listenTo } from "../../lib/ipc";
import { assist } from "./adapter";

/** The boxes whose height the window gives: they stretch with it or scroll what it can't show (screen help's panel, and
 * its middle, the look and its answer, between its controls and its foot). */
const GIVES = ".el-assist__scroll, .el-assist__body, .el-assist > .el-sh, .el-assist > .el-sh > .el-sh__scroll";

/** A line of its moment just above the chips (the plan's line, V23-21): it takes the room of the boxes that give (they
 * scroll meanwhile), and the window grows for it only as far as they can't give it, so the chips never move as it
 * comes. Under the chips (screen help's panel open) it is not passing: the window grows for it, the panel keeps its room. */
const PASSING = ":scope > [data-passing]";

const px = (value: string) => Number.parseFloat(value) || 0;

function inFlow(el: Element): el is HTMLElement {
  if (!(el instanceof HTMLElement)) return false;
  const { position, display } = getComputedStyle(el);
  return position !== "absolute" && position !== "fixed" && display !== "none";
}

/** How tall `box`'s inside is as laid out, in CSS px: clientHeight is rounded to a whole px, and a half px it rounds
 * away is a field's border cut off in Urdu's half-px lines. Its frame (borders, a scrollbar) is whole px. */
function inside(box: HTMLElement): number {
  return box.getBoundingClientRect().height - (box.offsetHeight - box.clientHeight);
}

/** How much more `box` holds than it shows (negative: the room it has left over), in CSS px. */
function over(box: HTMLElement): number {
  const style = getComputedStyle(box);
  const padding = px(style.paddingTop) + px(style.paddingBottom);
  let top = Infinity;
  let bottom = -Infinity;
  for (const kid of Array.from(box.children).filter(inFlow)) {
    const r = kid.getBoundingClientRect();
    const margins = getComputedStyle(kid);
    top = Math.min(top, r.top - px(margins.marginTop));
    bottom = Math.max(bottom, r.bottom + px(margins.marginBottom));
  }
  const held = bottom >= top ? bottom - top : 0;
  return held + padding - inside(box);
}

/**
 * How tall the window must be to show all of its card, in CSS px (the window's root and its padding included), or null
 * with no card. ⋯ is not counted: it is a need of its own while it is open ([`menuHeight`]).
 */
export function neededHeight(root: HTMLElement): number | null {
  const card = root.querySelector<HTMLElement>(":scope > .el-assist");
  if (!card) return null;
  const top = root.getBoundingClientRect().top;
  const below = px(getComputedStyle(root).paddingBottom);
  let natural = card.getBoundingClientRect().height + over(card);
  let hidden = 0;
  for (const box of Array.from(card.querySelectorAll<HTMLElement>(GIVES))) hidden += over(box);
  const passing = card.querySelector<HTMLElement>(PASSING);
  const room = passing && inFlow(passing) ? passing.offsetHeight + px(getComputedStyle(card).rowGap) : 0;
  natural += hidden - Math.min(room, Math.max(0, hidden));
  return Math.ceil(card.getBoundingClientRect().top - top + natural + below);
}

/**
 * How tall the window must be for ⋯ whole under the card's header (it is placed in the window, over the card), in CSS
 * px, or null while it is closed. The window grows for it only while it is open (overlay/follow.rs).
 */
export function menuHeight(root: HTMLElement): number | null {
  const menu = root.querySelector<HTMLElement>(":scope > .el-assist .el-assist__menu--v2");
  if (!menu) return null;
  const top = root.getBoundingClientRect().top;
  const below = px(getComputedStyle(root).paddingBottom);
  // Where it opens under the header: lifted over it only while the window can't grow that far (liftMenu).
  const frame = menu.offsetHeight - menu.clientHeight;
  const lift = parseFloat(menu.style.getPropertyValue(MENU_LIFT)) || 0;
  return Math.ceil(menu.getBoundingClientRect().top + lift - top + menu.scrollHeight + frame + below);
}

/** The CSS property that lifts ⋯ over the card's header ([`liftMenu`]): its `top` goes up and its room grows by it. */
export const MENU_LIFT = "--el-assist-menu-lift";

/**
 * ⋯ (`menu`) whole in a window too short for all of it under the card's header: it rises over the header (as a menu at a
 * screen's edge moves to stay whole), never above the header's top; only past that does it scroll. Returns the lift, px.
 */
export function liftMenu(menu: HTMLElement): number {
  menu.style.removeProperty(MENU_LIFT);
  const bar = menu.closest(".el-assist")?.querySelector<HTMLElement>(".el-assist__bar");
  const room = bar ? menu.getBoundingClientRect().top - bar.getBoundingClientRect().top : 0;
  const lift = Math.max(0, Math.min(menu.scrollHeight - menu.clientHeight, room));
  if (lift > 0) menu.style.setProperty(MENU_LIFT, `${lift}px`);
  return lift;
}

/**
 * While an edge of the window is pulled (the core says so, `overlay:resize`), the card fills it so the resize shows,
 * and what it needs waits until it is let go.
 */
export function usePulled(): boolean {
  const [pulled, setPulled] = useState(false);
  useEffect(() => {
    const un = listenTo("overlay:resize", (edge) => setPulled(!!edge));
    return () => void un.then((f) => f()).catch(() => undefined);
  }, []);
  return pulled;
}

/**
 * Tells the core how tall the card in `.el-assist-root` needs to be whenever that changes (what it shows, ⋯ open or
 * closed, the window's size, the language), with the call it is about (`session`: none before or after one) and whether
 * screen help shows an answer (`screenAnswer`: the window may then grow taller). Not while `pulled`.
 */
export function useCardFollows(on: boolean, session: string | null, pulled: boolean, screenAnswer = false): void {
  useLayoutEffect(() => {
    if (!on || pulled) return;
    let last = "";
    let frame = 0;
    const report = () => {
      frame = 0;
      const root = document.querySelector<HTMLElement>(".el-assist-root");
      const needed = root ? neededHeight(root) : null;
      const menu = root ? menuHeight(root) : null;
      const view = window.innerHeight;
      if (needed === null || !(view > 0)) return;
      const key = `${needed}|${menu ?? ""}|${view}|${session ?? ""}|${screenAnswer}`;
      if (key === last) return;
      last = key;
      void assist.fitCard(needed, menu, view, session, screenAnswer).catch(() => undefined);
    };
    // On the next frame, never inside an observer's own delivery (the window resized meanwhile is a change it watches).
    const schedule = () => {
      if (!frame) frame = requestAnimationFrame(report);
    };
    report();
    const resized = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(schedule);
    resized?.observe(document.body);
    const changed = new MutationObserver(schedule);
    changed.observe(document.body, { subtree: true, childList: true, characterData: true, attributes: true });
    window.addEventListener("resize", schedule);
    return () => {
      resized?.disconnect();
      changed.disconnect();
      window.removeEventListener("resize", schedule);
      if (frame) cancelAnimationFrame(frame);
    };
  }, [on, session, pulled, screenAnswer]);
}
