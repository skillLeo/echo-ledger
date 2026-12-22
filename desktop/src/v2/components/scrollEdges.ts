import { useEffect, useState, type RefObject } from "react";

export type ScrollEdges = { above: boolean; below: boolean };

/** Whether a scroller has more above or below what shows (pure), with a pixel's grace for fractional sizes. */
export function scrollEdges(el: Pick<HTMLElement, "scrollTop" | "scrollHeight" | "clientHeight">): ScrollEdges {
  return { above: el.scrollTop > 1, below: el.scrollTop + el.clientHeight < el.scrollHeight - 1 };
}

/**
 * Whether a scroller has more to scroll to above and below it (a pixel's grace), followed as it scrolls, as the window
 * or its content changes size, and as its content changes. The side bar's middle, a dialog's body and the practice
 * card's scroll area shade or draw a hairline at such an edge (data-more-above, data-more-below), so a line cut there
 * says there is more.
 */
export function useScrollEdges(scroller: RefObject<HTMLElement | null>, on = true): ScrollEdges {
  const [edges, setEdges] = useState<ScrollEdges>({ above: false, below: false });
  useEffect(() => {
    const el = scroller.current;
    if (!el || !on) return;
    const measure = () => {
      const { above, below } = scrollEdges(el);
      setEdges((now) => (now.above === above && now.below === below ? now : { above, below }));
    };
    measure();
    el.addEventListener("scroll", measure, { passive: true });
    window.addEventListener("resize", measure);
    const watch = typeof ResizeObserver === "function" ? new ResizeObserver(measure) : null;
    watch?.observe(el);
    for (const child of el.children) watch?.observe(child);
    const changes = typeof MutationObserver === "function" ? new MutationObserver(measure) : null;
    changes?.observe(el, { childList: true, subtree: true });
    return () => {
      el.removeEventListener("scroll", measure);
      window.removeEventListener("resize", measure);
      watch?.disconnect();
      changes?.disconnect();
    };
  }, [scroller, on]);
  return edges;
}

/** The attributes that say so on the scroller. */
export function edgeAttributes(edges: ScrollEdges): { "data-more-above"?: ""; "data-more-below"?: "" } {
  return { "data-more-above": edges.above ? "" : undefined, "data-more-below": edges.below ? "" : undefined };
}
