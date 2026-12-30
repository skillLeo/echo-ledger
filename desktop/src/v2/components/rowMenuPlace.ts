// Where a row's menu opens (ROW_MENU.md 4, decision RM1): pure, in the window's CSS pixels, so it is the same at any
// zoom, on a Retina screen, at Windows' 125 % and 150 %, on a second monitor and in a moved window (the page never sees
// the screen). From the row's chevron: just under it, the menu's end edge with the chevron's, 4 px between. From a
// right-click (or Shift+F10 and the Menu key on a row, at the row's end): at the pointer. Always inside the window,
// 8 px from every edge: no room below, it opens upwards; no room on its end side, towards the start; whole neither under
// nor over it, it is moved in until every line shows (from the chevron: beside it). Only a list taller than the window
// scrolls. Sub-menus flip the same way (placeSubMenu).

/** The gap a row's menu keeps from the window's edges. */
export const ROW_MENU_EDGE = 8;
/** The gap between the chevron and its menu. */
export const ROW_MENU_GAP = 4;

type Box = { left: number; top: number; right: number; bottom: number };
type Size = { width: number; height: number };

export type RowMenuFrom = { anchor: Box } | { point: { x: number; y: number } };
/** Its top-left corner, whether it opened upwards and towards the start (`flipped`), and its height when it scrolls. */
export type RowMenuPlace = { left: number; top: number; up: boolean; flipped: boolean; room?: number };

const finite = (n: number, or = 0) => (Number.isFinite(n) ? n : or);

/** Kept inside [EDGE, view − EDGE − size]; a menu bigger than the window starts at the edge. */
const inside = (at: number, size: number, view: number) => Math.max(ROW_MENU_EDGE, Math.min(at, view - ROW_MENU_EDGE - size));

export function placeRowMenu({ from, size, view, rtl }: { from: RowMenuFrom; size: Size; view: Size; rtl: boolean }): RowMenuPlace {
  const w = Math.max(0, finite(size.width));
  const h = Math.max(0, finite(size.height));
  const minX = ROW_MENU_EDGE;
  const maxX = view.width - ROW_MENU_EDGE;
  const minY = ROW_MENU_EDGE;
  const maxY = view.height - ROW_MENU_EDGE;
  // The two lefts it may take: on the pointer's (or chevron's) end side first, then towards the start.
  let toEnd: number;
  let toStart: number;
  let below: number;
  let above: number;
  if ("anchor" in from) {
    const a = { left: finite(from.anchor.left), right: finite(from.anchor.right), top: finite(from.anchor.top), bottom: finite(from.anchor.bottom) };
    // Under the chevron its end edge lines up with the chevron's (right in English, left in right to left); the other
    // way, its start edge with the chevron's start.
    toEnd = rtl ? a.left : a.right - w;
    toStart = rtl ? a.right - w : a.left;
    below = a.bottom + ROW_MENU_GAP;
    above = a.top - ROW_MENU_GAP;
  } else {
    const x = finite(from.point.x, minX);
    const y = finite(from.point.y, minY);
    toEnd = rtl ? x - w : x;
    toStart = rtl ? x : x - w;
    below = y;
    above = y;
  }
  const fitsX = (left: number) => left >= minX && left + w <= maxX;
  const flipped = !fitsX(toEnd) && fitsX(toStart);
  const left = inside(flipped ? toStart : toEnd, w, view.width);
  const roomBelow = maxY - below;
  const roomAbove = above - minY;
  if (h > roomBelow && h > roomAbove && h <= maxY - minY) {
    let side = left;
    let level = below;
    if ("anchor" in from) {
      // Beside the chevron, never over it: the second press of a double click would pick what lies there.
      const before = rtl ? toStart + w + ROW_MENU_GAP : toStart - ROW_MENU_GAP - w;
      const after = rtl ? toEnd - ROW_MENU_GAP - w : toEnd + w + ROW_MENU_GAP;
      side = fitsX(before) ? before : fitsX(after) ? after : left;
      level = finite(from.anchor.top);
    }
    return { left: Math.round(side), top: Math.round(Math.max(minY, Math.min(level, maxY - h))), up: false, flipped };
  }
  const up = h > roomBelow && roomAbove > roomBelow;
  const room = Math.floor(up ? roomAbove : roomBelow);
  const shown = Math.min(h, Math.max(0, room));
  const top = up ? above - shown : below;
  return {
    left: Math.round(left),
    top: Math.round(Math.max(minY, Math.min(top, maxY - shown))),
    up,
    flipped,
    ...(h > room ? { room: Math.max(0, room) } : {}),
  };
}

/**
 * Where a sub-menu opens beside its item (pure; the window's CSS pixels): on the menu's end side, or the start side when
 * the menu itself opened towards the start (`flipped`) or there is no room on the end side; moved up just enough to
 * stay EDGE from the bottom (never above the top edge), and scrolling when taller than the window.
 */
export function placeSubMenu({ item, size, view, rtl, flipped = false }: { item: Box; size: Size; view: Size; rtl: boolean; flipped?: boolean }): { side: "end" | "start"; shift: number; room?: number } {
  const w = Math.max(0, finite(size.width));
  const h = Math.max(0, finite(size.height));
  const endLeft = rtl ? item.left - w : item.right;
  const startLeft = rtl ? item.right : item.left - w;
  const fits = (left: number) => left >= ROW_MENU_EDGE && left + w <= view.width - ROW_MENU_EDGE;
  const side: "end" | "start" = flipped ? (fits(startLeft) || !fits(endLeft) ? "start" : "end") : fits(endLeft) || !fits(startLeft) ? "end" : "start";
  const bottom = view.height - ROW_MENU_EDGE;
  const roomAll = view.height - 2 * ROW_MENU_EDGE;
  const over = item.top + Math.min(h, roomAll) - bottom;
  const shift = over > 0 ? Math.min(over, Math.max(0, item.top - ROW_MENU_EDGE)) : 0;
  return { side, shift: Math.round(shift), ...(h > roomAll ? { room: Math.floor(roomAll) } : {}) };
}
