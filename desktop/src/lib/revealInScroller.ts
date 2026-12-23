// Brings an element into view by moving only the box a person can scroll (overflow auto or scroll). The browser's
// scrollIntoView also moves every clipped box on the way up (overflow hidden), which no one can scroll back: in Urdu,
// opening a setting moved the main column 26 px and cut its title row off. Where nothing scrolls (no layout, as in
// tests) it falls back to scrollIntoView.

function scrollArea(from: HTMLElement): HTMLElement | null {
  for (let el = from.parentElement; el; el = el.parentElement) {
    const { overflowY } = getComputedStyle(el);
    if ((overflowY === "auto" || overflowY === "scroll") && el.scrollHeight > el.clientHeight + 1) return el;
  }
  return null;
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
    el.scrollIntoView?.({ block, behavior });
    return;
  }
  const style = getComputedStyle(area);
  const pad = (v: string) => (Number.isFinite(parseFloat(v)) ? parseFloat(v) : 0);
  const by = revealOffset(el.getBoundingClientRect(), area.getBoundingClientRect(), block, pad(style.scrollPaddingTop), pad(style.scrollPaddingBottom));
  if (Math.abs(by) < 0.5) return;
  if (typeof area.scrollTo === "function") area.scrollTo({ top: area.scrollTop + by, behavior });
  else area.scrollTop += by;
}
