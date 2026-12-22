// Where a scrolling area is cut (a dialog's body, the practice card's): whether more is above or below what shows, so
// the area can draw a hairline at that edge and a part cut there reads as scrolled, not as broken.
import { useCallback, useEffect, useState } from "react";

/**
 * Whether a scrolling body has more above or below what shows (pure): a part cut at its top or bottom edge is then read
 * as scrolled, not as broken. A pixel's slack for fractional sizes.
 */
export function scrollEdges(el: Pick<HTMLElement, "scrollTop" | "scrollHeight" | "clientHeight">): { above: boolean; below: boolean } {
  return { above: el.scrollTop > 1, below: el.scrollTop + el.clientHeight < el.scrollHeight - 1 };
}

/** A scrolling element's edges (give it the returned ref), read on scroll, on resize and when its content changes. */
export function useScrollEdges(): [(el: HTMLDivElement | null) => void, { above: boolean; below: boolean }] {
  const [edges, setEdges] = useState({ above: false, below: false });
  const [el, setEl] = useState<HTMLDivElement | null>(null);
  const read = useCallback(() => {
    if (!el) return;
    const next = scrollEdges(el);
    setEdges((now) => (now.above === next.above && now.below === next.below ? now : next));
  }, [el]);
  useEffect(() => {
    if (!el) return;
    read();
    el.addEventListener("scroll", read, { passive: true });
    const sized = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(read);
    sized?.observe(el);
    const changed = typeof MutationObserver === "undefined" ? null : new MutationObserver(read);
    changed?.observe(el, { childList: true, subtree: true, characterData: true });
    return () => {
      el.removeEventListener("scroll", read);
      sized?.disconnect();
      changed?.disconnect();
    };
  }, [el, read]);
  return [setEl, edges];
}
