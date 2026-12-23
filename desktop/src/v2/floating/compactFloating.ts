// The in-call windows, small by default (flag ui_compact_floating): the captions window and the Call Assistant card
// each come in three sizes, S, M and L, and grow only when the person asks (a click on S, M or L, a double-click, a
// shortcut, or a corner dragged). Hover only shows their buttons; it never changes a size.
//
// This file holds the numbers and the rules as plain functions, so the pages that draw the windows and the core that
// sizes and places them agree: the body of each window (what people see), the toolbar tab above it, where the two
// windows start, how they snap to the screen's edges, and when they dim. Every box is in CSS pixels; a rect's x and y
// are its body's top-left corner on the screen.
import { useEffect, useState } from "react";

export type FloatKind = "captions" | "assist";
export type FloatSize = "S" | "M" | "L";
export const FLOAT_SIZES: readonly FloatSize[] = ["S", "M", "L"];

export interface Box {
  width: number;
  height: number;
}

export interface Rect extends Box {
  x: number;
  y: number;
}

/**
 * The body of each window at each size. Captions: S two lines of 16 px, M three lines of 18 px with the speakers'
 * names, L the history with times. The card: S one answer, M the question, the next sentence, three chips and Help me
 * now, L also the earlier answer and the "Next to show" list.
 */
export const FLOAT_BOX: Readonly<Record<FloatKind, Readonly<Record<FloatSize, Box>>>> = {
  captions: { S: { width: 420, height: 76 }, M: { width: 520, height: 120 }, L: { width: 640, height: 260 } },
  assist: { S: { width: 320, height: 120 }, M: { width: 380, height: 260 }, L: { width: 440, height: 440 } },
};

/**
 * Urdu captions are Nastaliq at 18 px with a line height of 1.9 (34.2 px a line), which never fits two lines in 76 px:
 * S grows to hold two whole lines and M three, so no letter's tail is cut off. The width stays; L scrolls its history.
 */
export const URDU_CAPTIONS_HEIGHT: Readonly<Record<Exclude<FloatSize, "L">, number>> = { S: 92, M: 128 };

/** The toolbar tab above each window (its name, S M L and the privacy lock), and the room between it and the body. */
export const TAB_HEIGHT = 26;
export const TAB_GAP = 6;
/** How far the windows keep from the screen's edges, how close a drop snaps to that line, and the room between them. */
export const EDGE_MARGIN = 24;
export const SNAP_DISTANCE = 16;
export const STACK_GAP = 18;
/** After this long without the pointer over it a window dims to IDLE_OPACITY; the pointer brings it back at once. */
export const IDLE_DIM_AFTER_MS = 4000;
export const IDLE_OPACITY = 0.7;
/** The recording pill: its size at rest, and its width with Pause, Stop and More shown (the height never changes). */
export const PILL_REST: Box = { width: 168, height: 36 };
export const PILL_OPEN_WIDTH = 240;

/** The body at a size, in the window's language. */
export function floatBox(kind: FloatKind, size: FloatSize, { urdu = false }: { urdu?: boolean } = {}): Box {
  const box = FLOAT_BOX[kind][size];
  if (kind === "captions" && urdu && size !== "L") return { width: box.width, height: URDU_CAPTIONS_HEIGHT[size] };
  return { ...box };
}

/** The size a body has, or null when a dragged corner gave it a size of its own. */
export function sizeOf(kind: FloatKind, box: Box, { urdu = false }: { urdu?: boolean } = {}): FloatSize | null {
  return FLOAT_SIZES.find((s) => {
    const b = floatBox(kind, s, { urdu });
    return b.width === Math.round(box.width) && b.height === Math.round(box.height);
  }) ?? null;
}

/** A double-click switches between S and M; from L or a dragged size it goes back to S. */
export function toggledSize(size: FloatSize | null): FloatSize {
  return size === "S" ? "M" : "S";
}

/**
 * The size the call-only shortcuts pick for the window in front: Cmd+Option+Shift (Ctrl+Alt+Shift on Windows) with
 * 1, 2 or 3 (the digit pressed), or null for other keys.
 */
export function sizeForKey(key: string): FloatSize | null {
  return ({ "1": "S", "2": "M", "3": "L" } as Record<string, FloatSize>)[key] ?? null;
}

const right = (r: Rect) => r.x + r.width;
const bottom = (r: Rect) => r.y + r.height;
const clamp = (v: number, lo: number, hi: number) => Math.min(Math.max(v, lo), Math.max(lo, hi));

/** Where the two windows start on a display: top right, captions first, the card under them. */
export function defaultPlaces(work: Rect, captions: Box, assist: Box): { captions: Rect; assist: Rect } {
  const top = work.y + EDGE_MARGIN + TAB_HEIGHT + TAB_GAP;
  const c: Rect = { x: right(work) - EDGE_MARGIN - captions.width, y: top, ...captions };
  const below = bottom(c) + STACK_GAP + TAB_HEIGHT + TAB_GAP;
  if (below + assist.height <= bottom(work) - EDGE_MARGIN) {
    return { captions: c, assist: { x: right(work) - EDGE_MARGIN - assist.width, y: below, ...assist } };
  }
  // No room under the captions (a short screen, or both at L): the card goes to their left, at the same height.
  const beside = c.x - STACK_GAP - assist.width;
  return { captions: c, assist: { x: Math.max(work.x + EDGE_MARGIN, beside), y: top, ...assist } };
}

/**
 * A dropped window: kept on the display, and each edge that ends up within SNAP_DISTANCE of the margin line (or
 * closer to the screen's edge than the margin) goes to the margin line. Near a corner both edges snap. The tab counts
 * at the top, so it never goes under the menu bar.
 */
export function snapped(body: Rect, work: Rect): Rect {
  const reach = EDGE_MARGIN + SNAP_DISTANCE;
  const tab = TAB_HEIGHT + TAB_GAP;
  let x = clamp(body.x, work.x, right(work) - body.width);
  let y = clamp(body.y, work.y + tab, bottom(work) - body.height);
  if (x - work.x <= reach) x = work.x + EDGE_MARGIN;
  else if (right(work) - (x + body.width) <= reach) x = right(work) - EDGE_MARGIN - body.width;
  if (y - tab - work.y <= reach) y = work.y + EDGE_MARGIN + tab;
  else if (bottom(work) - (y + body.height) <= reach) y = bottom(work) - EDGE_MARGIN - body.height;
  return { x, y, width: body.width, height: body.height };
}

/**
 * The window at a new size, grown from the corner it sits nearest to (a window at the top right grows left and
 * down), then kept on the display.
 */
export function resized(body: Rect, next: Box, work: Rect): Rect {
  const keepRight = body.x + body.width / 2 > work.x + work.width / 2;
  const keepBottom = body.y + body.height / 2 > work.y + work.height / 2;
  const x = keepRight ? right(body) - next.width : body.x;
  const y = keepBottom ? bottom(body) - next.height : body.y;
  const tab = TAB_HEIGHT + TAB_GAP;
  return {
    x: clamp(x, work.x, right(work) - next.width),
    y: clamp(y, work.y + tab, bottom(work) - next.height),
    width: next.width,
    height: next.height,
  };
}

/** A corner dragged: any size from S (in the window's language) up to the display less its margins. */
export function draggedBox(kind: FloatKind, want: Box, work: Rect, { urdu = false }: { urdu?: boolean } = {}): Box {
  const least = floatBox(kind, "S", { urdu });
  const most = { width: work.width - 2 * EDGE_MARGIN, height: work.height - 2 * EDGE_MARGIN - TAB_HEIGHT - TAB_GAP };
  return {
    width: Math.round(clamp(want.width, least.width, most.width)),
    height: Math.round(clamp(want.height, least.height, most.height)),
  };
}

/**
 * Whether a window is dimmed: it dims IDLE_DIM_AFTER_MS after the pointer left it (or after it opened), and is at
 * full strength while the pointer is over it or the keyboard is in it. A change of `wake` (a new answer on the card)
 * brings it back to full strength and starts the wait again.
 */
export function useIdleDim(active: boolean, wake?: unknown): boolean {
  const [dim, setDim] = useState(false);
  useEffect(() => {
    setDim(false);
    if (active) return;
    const timer = setTimeout(() => setDim(true), IDLE_DIM_AFTER_MS);
    return () => clearTimeout(timer);
  }, [active, wake]);
  return dim;
}
