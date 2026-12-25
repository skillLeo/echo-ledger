// A saved pretend call (docs/MADAD_CONTRACT.md) at one moment, for pictures only: its messages go through the window's own store and its lines
// through the window's own painting. Nothing here adds a word.
import type { PaintedLine } from "../../src/madad/CaptionLine";
import type { CallEvent, CallState } from "../../src/madad/store/events";
import { createLineStore, type ListName } from "../../src/madad/store/lineStore";
import { paintLine, type LineView } from "../../src/madad/store/paintLine";

export interface Saved {
  at_ms: number;
  /** The user's name as the other side says it in the call. */
  me: string;
  /** Every message up to that moment. */
  events: CallEvent[];
}
export interface Story extends Omit<Saved, "events"> {
  state: CallState;
  lines: (list: ListName, view: Omit<LineView, "call" | "old">) => PaintedLine[];
}

export function readStory({ events, ...given }: Saved): Story {
  // One paint, at the moment itself: what was seen only for a moment before it is over.
  let paint = (_now: number) => {};
  const store = createLineStore({ clock: { now: () => given.at_ms, later: () => {}, frame: (run) => { paint = run; } } });
  for (const event of events) store.push(event);
  paint(given.at_ms);
  const { state } = store.call();
  if (!state || store.skipped()) throw new Error(`the saved call cannot be read: ${store.skipped()} messages skipped`);
  return {
    ...given, state,
    lines: (list, view) => {
      const ids = store.lists[list].ids();
      // The newest line of each side is big; the ones above it are not.
      const newest = new Set((["me", "them"] as const).map((side) => store.lists[side].ids().slice(-1)[0]));
      return ids.map((id) => paintLine(store.line(id)!, { ...view, call: state, old: !newest.has(id) }));
    },
  };
}
