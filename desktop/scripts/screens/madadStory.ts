// A saved pretend call (docs/MADAD_CONTRACT.md) at one moment, for pictures only: its messages go through the window's own store and its lines
// through the window's own painting. Nothing here adds a word.
import type { PaintedLine } from "../../src/madad/CaptionLine";
import type { CallEvent, CallState, Fact } from "../../src/madad/store/events";
import { createLineStore, type CallView, type ListName } from "../../src/madad/store/lineStore";
import { paintLine, type LineView } from "../../src/madad/store/paintLine";

export interface Story {
  at_ms: number;
  /** The user's name as the other side says it in the call. */
  me: string;
  state: CallState;
  call: CallView;
  /** The fact the open card is about. */
  fact?: Fact;
  lines: (list: ListName, view: Omit<LineView, "call" | "old">) => PaintedLine[];
}

export function readStory(all: CallEvent[], at_ms: number): Story {
  // One paint, at the moment itself: what was seen only for a moment before it is over.
  let paint = (_now: number) => {};
  const store = createLineStore({ clock: { now: () => at_ms, later: () => {}, frame: (run) => { paint = run; } } });
  for (const event of all) if (event.at_ms <= at_ms) store.push(event);
  paint(at_ms);
  const call = store.call();
  const { state, card } = call;
  if (!state || store.skipped()) throw new Error(`the saved call cannot be read: ${store.skipped()} messages skipped`);
  const facts = (id = "") => store.line(id)?.record.facts as Fact[] | undefined;
  const name = store.lists.them.ids().flatMap((id) => facts(id) ?? []).find((fact) => fact.kind === "name");
  return {
    at_ms, state, call,
    me: typeof name?.value === "string" ? name.value : "",
    fact: facts(card?.why?.line_id)?.find((fact) => fact.id === card?.why?.fact_id),
    lines: (list, view) => {
      const ids = store.lists[list].ids();
      // The newest line of each side is big; the ones above it are not.
      const newest = new Set((["me", "them"] as const).map((side) => store.lists[side].ids().slice(-1)[0]));
      return ids.map((id) => paintLine(store.line(id)!, { ...view, call: state, old: !newest.has(id) }));
    },
  };
}
