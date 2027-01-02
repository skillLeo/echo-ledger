// The edges and corners a floating window (the captions, the Live Assist card) is resized from. A press on one asks
// the core to follow the pointer while the button is held (overlay/place.rs): a Mac's borderless panel has no edges the
// system resizes from, and outside its card the window lets clicks through. Each handle is a hit region, so the window
// takes the press there; they sit on the card's own edges, on the screen's sides whatever the language.
// Each handle says which arrows it has (data-ptr, pointers.css; a Mac's are shown by the core, from the handles' regions), and while
// one is pulled the whole page keeps them (lib/pull.ts): the window moves under the pointer, which leaves the thin handle.
import type { PointerEvent } from "react";
import type { ResizeEdge } from "../lib/ipc";
import { holdSign } from "../lib/pull";

export const EDGES = ["n", "s", "e", "w", "ne", "nw", "se", "sw"] as const satisfies readonly ResizeEdge[];

/** The arrows of each edge and corner, by its place on the screen whatever the language. */
export const EDGE_SIGNS = { n: "ns", s: "ns", e: "ew", w: "ew", ne: "nesw", sw: "nesw", nw: "nwse", se: "nwse" } as const satisfies Record<ResizeEdge, "ns" | "ew" | "nesw" | "nwse">;

/** The corners alone: the in-call windows small by default are resized from a corner (RD-1). */
export const CORNERS = ["ne", "nw", "se", "sw"] as const satisfies readonly ResizeEdge[];

export function ResizeHandles({ onResize, edges = EDGES }: { onResize: (edge: ResizeEdge) => void; edges?: readonly ResizeEdge[] }) {
  const press = (edge: ResizeEdge) => (e: PointerEvent) => {
    if (e.button !== 0) return;
    // Not a press on the card under it (its bar would start a drag) and no text selection.
    e.preventDefault();
    e.stopPropagation();
    holdSign(EDGE_SIGNS[edge], { press: e.nativeEvent });
    onResize(edge);
  };
  return (
    <>
      {edges.map((edge) => (
        <span key={edge} className={`resize-handle resize-handle--${edge}`} data-edge={edge} data-ptr={EDGE_SIGNS[edge]} data-hit aria-hidden="true" onPointerDown={press(edge)} />
      ))}
    </>
  );
}
