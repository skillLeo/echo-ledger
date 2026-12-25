// A saved pretend call (docs/MADAD_CONTRACT.md) at one moment, for pictures only: its messages go through the window's own store, from which the
// caption box and the strip draw. Nothing here adds a word.
import type { CallEvent, CallState, Fact } from "../../src/madad/store/events";
import { createLineStore, type CallView, type LineStore } from "../../src/madad/store/lineStore";

export interface Story {
  at_ms: number;
  /** The user's name as the other side says it in the call. */
  me: string;
  state: CallState;
  call: CallView;
  /** The fact the open card is about. */
  fact?: Fact;
  store: LineStore;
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
    at_ms, state, call, store,
    me: typeof name?.value === "string" ? name.value : "",
    fact: facts(card?.why?.line_id)?.find((fact) => fact.id === card?.why?.fact_id),
  };
}
