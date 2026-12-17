// The edges and corners a floating window (the captions, the Live Assist card) is resized from. A press on one asks
// the core to follow the pointer while the button is held (overlay/place.rs): a Mac's borderless panel has no edges the
// system resizes from, and outside its card the window lets clicks through. Each handle is a hit region, so the window
// takes the press there; they sit on the card's own edges, on the screen's sides whatever the language.
import type { PointerEvent } from "react";
import type { ResizeEdge } from "../lib/ipc";

export const EDGES = ["n", "s", "e", "w", "ne", "nw", "se", "sw"] as const satisfies readonly ResizeEdge[];

export function ResizeHandles({ onResize }: { onResize: (edge: ResizeEdge) => void }) {
  const press = (edge: ResizeEdge) => (e: PointerEvent) => {
    if (e.button !== 0) return;
    // Not a press on the card under it (its bar would start a drag) and no text selection.
    e.preventDefault();
    e.stopPropagation();
    onResize(edge);
  };
  return (
    <>
      {EDGES.map((edge) => (
        <span key={edge} className={`resize-handle resize-handle--${edge}`} data-edge={edge} data-hit aria-hidden="true" onPointerDown={press(edge)} />
      ))}
    </>
  );
}
