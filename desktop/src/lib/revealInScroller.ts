// Brings an element into view by moving only the box a person can scroll (overflow auto or scroll). The browser's
// scrollIntoView also moves every clipped box on the way up (overflow hidden), which no one can scroll back: in Urdu,
// opening a setting moved the main column 26 px and cut its title row off. With nothing to scroll (the page fits) it
// moves nothing; only with no layout at all (tests) does it fall back to scrollIntoView.

const overflows = (el: Element) => el.scrollHeight > el.clientHeight + 1;

/** The nearest box with more to show that a person can scroll: an overflow auto or scroll box, or the page itself. */
function scrollArea(from: HTMLElement): HTMLElement | null {
  for (let el = from.parentElement; el; el = el.parentElement) {
    const { overflowY } = getComputedStyle(el);
    if ((overflowY === "auto" || overflowY === "scroll") && overflows(el)) return el;
  }
  const page = document.scrollingElement as HTMLElement | null;
  return page && !/hidden|clip/.test(getComputedStyle(page).overflowY) && overflows(page) ? page : null;
}

/** How far `area` must scroll for `el` to sit at `block` (its scroll padding kept, as scrollIntoView keeps it). */
export function revealOffset(el: DOMRect, area: DOMRect, block: ScrollLogicalPosition, padTop = 0, padBottom = 0): number {
  const top = el.top - (area.top + padTop);
  const bottom = el.bottom - (area.bottom - padBottom);
  const room = area.height - padTop - padBottom;
  switch (block) {
    case "start": return top;
    case "end": return bottom;
    case "center": return top - (room - el.height) / 2;
    default: return top < 0 ? top : bottom > 0 ? Math.min(bottom, top) : 0;
  }
}

export function revealInScroller(el: HTMLElement, block: ScrollLogicalPosition = "nearest", behavior: ScrollBehavior = "auto"): void {
  const area = scrollArea(el);
  if (!area) {
    // Laid out, the element shows already (nothing scrolls); scrollIntoView would only shift boxes no one scrolls back.
    if (!el.getClientRects().length) el.scrollIntoView?.({ block, behavior });
    return;
  }
  const style = getComputedStyle(area);
  const pad = (v: string) => (Number.isFinite(parseFloat(v)) ? parseFloat(v) : 0);
  // The page itself scrolls in the window's height, not in its own (whole) height.
  const view = area === document.scrollingElement ? ({ top: 0, bottom: window.innerHeight, height: window.innerHeight } as DOMRect) : area.getBoundingClientRect();
  const by = revealOffset(el.getBoundingClientRect(), view, block, pad(style.scrollPaddingTop), pad(style.scrollPaddingBottom));
  if (Math.abs(by) < 0.5) return;
  if (typeof area.scrollTo === "function") area.scrollTo({ top: area.scrollTop + by, behavior });
  else area.scrollTop += by;
}
