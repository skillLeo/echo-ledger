// The card window's size: whether it is short, and the heights its CSS keeps (measured, never guessed from tokens).
import { useEffect, useState } from "react";

/**
 * The window height at which the card is short: its root (the window less its padding on both sides) at most
 * --el-breakpoint-short tall, as the card's `@container assist-card (max-height: …)` reads it. From the tokens' values,
 * as they are written; a media query can't read a variable.
 */
export function shortCardQuery(breakpoint: string, padding: string): string {
  return `(max-height: ${Number.parseFloat(breakpoint) + 2 * Number.parseFloat(padding)}px)`;
}

function query(): MediaQueryList | null {
  try {
    if (typeof window.matchMedia !== "function") return null;
    const tokens = getComputedStyle(document.documentElement);
    const breakpoint = tokens.getPropertyValue("--el-breakpoint-short");
    const padding = tokens.getPropertyValue("--el-space-8");
    // Tokens not loaded (a test without the CSS): never short.
    if (!breakpoint || !padding) return null;
    return window.matchMedia(shortCardQuery(breakpoint, padding));
  } catch {
    return null;
  }
}

/** The card is short (its default 360 too): what can scroll scrolls, so a look's answer has the room. */
export function useShortCard(): boolean {
  const [short, setShort] = useState(() => !!query()?.matches);
  useEffect(() => {
    const list = query();
    if (!list) return;
    const changed = () => setShort(list.matches);
    changed();
    list.addEventListener?.("change", changed);
    return () => list.removeEventListener?.("change", changed);
  }, []);
  return short;
}

/**
 * A measured height for the card's CSS (a custom property in px), written on the next frame and only when it changed:
 * written from a ResizeObserver it would resize what is being observed in the same frame (a loop the browser reports).
 */
export function setHeightVar(el: HTMLElement, name: string, px: number | null): void {
  const value = px === null ? "" : `${Math.ceil(px)}px`;
  if (el.style.getPropertyValue(name) === value) return;
  const write = () => (value ? el.style.setProperty(name, value) : el.style.removeProperty(name));
  if (typeof requestAnimationFrame === "function") requestAnimationFrame(write);
  else write();
}
