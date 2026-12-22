// Card v2's window follows its card (overlay/follow.rs): the page says how tall the card needs to be and the core sets
// the window to it (only growing during a call, at most the height the person dragged it to). The card fills its window,
// so its chips and Help me now stay at the bottom of it and nothing under the card takes or drops a click; what it needs
// is measured from what it holds: its scroll areas' hidden part added, the room they have left over taken off.
import { useEffect, useLayoutEffect, useState } from "react";
import { listenTo } from "../../lib/ipc";
import { assist } from "./adapter";

/** The boxes whose height the window gives: they stretch with it or scroll what it can't show. */
const GIVES = ".el-assist__scroll, .el-assist__body, .el-assist > .el-sh";

const px = (value: string) => Number.parseFloat(value) || 0;

function inFlow(el: Element): el is HTMLElement {
  if (!(el instanceof HTMLElement)) return false;
  const { position, display } = getComputedStyle(el);
  return position !== "absolute" && position !== "fixed" && display !== "none";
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
  return held + padding - box.clientHeight;
}

/**
 * How tall the window must be to show all of its card, in CSS px (the window's root and its padding included), or null
 * with no card. ⋯ open counts too (it is placed in the window, over the card).
 */
export function neededHeight(root: HTMLElement): number | null {
  const card = root.querySelector<HTMLElement>(":scope > .el-assist");
  if (!card) return null;
  const top = root.getBoundingClientRect().top;
  const below = px(getComputedStyle(root).paddingBottom);
  let natural = card.offsetHeight + over(card);
  for (const box of Array.from(card.querySelectorAll<HTMLElement>(GIVES))) natural += over(box);
  let needed = card.getBoundingClientRect().top - top + natural + below;
  const menu = card.querySelector<HTMLElement>(".el-assist__menu--v2");
  if (menu) {
    const frame = menu.offsetHeight - menu.clientHeight;
    needed = Math.max(needed, menu.getBoundingClientRect().top - top + menu.scrollHeight + frame + below);
  }
  return Math.ceil(needed);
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
 * Tells the core how tall the card in `.el-assist-root` needs to be whenever that changes (what it shows, the window's
 * size, the language), with the call it is about (`session`: none before or after one). Not while `pulled`.
 */
export function useCardFollows(on: boolean, session: string | null, pulled: boolean): void {
  useLayoutEffect(() => {
    if (!on || pulled) return;
    let last = "";
    let frame = 0;
    const report = () => {
      frame = 0;
      const root = document.querySelector<HTMLElement>(".el-assist-root");
      const needed = root ? neededHeight(root) : null;
      const view = window.innerHeight;
      if (needed === null || !(view > 0)) return;
      const key = `${needed}|${view}|${session ?? ""}`;
      if (key === last) return;
      last = key;
      void assist.fitCard(needed, view, session).catch(() => undefined);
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
  }, [on, session, pulled]);
}
