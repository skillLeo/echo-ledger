// The edges and corners a floating window (the captions, the Live Assist card) is resized from. A press on one asks
// the core to follow the pointer while the button is held (overlay/place.rs): a Mac's borderless panel has no edges the
// system resizes from, and outside its card the window lets clicks through. Each handle is a hit region, so the window
// takes the press there; they sit on the card's own edges, on the screen's sides whatever the language.
// Each handle shows its own resize arrows (a Mac's are shown by the core, from the handles' regions), and while one is
// pulled the whole page keeps them: the window moves under the pointer, which leaves the thin handle.
import type { PointerEvent } from "react";
import type { ResizeEdge } from "../lib/ipc";

export const EDGES = ["n", "s", "e", "w", "ne", "nw", "se", "sw"] as const satisfies readonly ResizeEdge[];

/** Ends the cursor kept for the edge pulled last, if any. */
let release: (() => void) | null = null;

/** The pulled edge's arrows on the whole page (html[data-resizing]) until the press ends: let go, cancelled, its
 *  capture lost, the window left (blur) or the next press. */
function holdCursor(edge: ResizeEdge, press: Event) {
  release?.();
  const root = document.documentElement;
  root.dataset.resizing = edge;
  const ends = ["pointerup", "pointercancel", "lostpointercapture", "blur", "pointerdown"] as const;
  const done = (e?: Event) => {
    // Not the press that began it, nor a button inside losing focus (only the window's own blur).
    if (e === press || (e?.type === "blur" && e.target instanceof Node)) return;
    delete root.dataset.resizing;
    for (const name of ends) window.removeEventListener(name, done, true);
    release = null;
  };
  for (const name of ends) window.addEventListener(name, done, true);
  release = () => done();
}

/** The corners alone: the in-call windows small by default are resized from a corner (RD-1). */
export const CORNERS = ["ne", "nw", "se", "sw"] as const satisfies readonly ResizeEdge[];

export function ResizeHandles({ onResize, edges = EDGES }: { onResize: (edge: ResizeEdge) => void; edges?: readonly ResizeEdge[] }) {
  const press = (edge: ResizeEdge) => (e: PointerEvent) => {
    if (e.button !== 0) return;
    // Not a press on the card under it (its bar would start a drag) and no text selection.
    e.preventDefault();
    e.stopPropagation();
    holdCursor(edge, e.nativeEvent);
    onResize(edge);
  };
  return (
    <>
      {edges.map((edge) => (
        <span key={edge} className={`resize-handle resize-handle--${edge}`} data-edge={edge} data-hit aria-hidden="true" onPointerDown={press(edge)} />
      ))}
    </>
  );
}
