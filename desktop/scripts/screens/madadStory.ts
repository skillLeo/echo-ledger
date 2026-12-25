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
  /** The same call later, in the same store: what is drawn goes on as in a real call. */
  to: (at_ms: number) => Story;
}

/** Longer than the store waits between two paints. */
const NEXT_PAINT_MS = 100;

export function readStory(all: CallEvent[], at_ms: number): Story {
  // One paint, at the moment itself: what was seen only for a moment before it is over.
  let paint: ((now: number) => void) | undefined;
  let now = at_ms;
  let timers: { due: number; run: () => void }[] = [];
  const store = createLineStore({ clock: { now: () => now, later: (run, ms) => void timers.push({ due: now + ms, run }), frame: (run) => { paint = run; } } });
  let sent = 0;
  const to = (ms: number): Story => {
    if (sent) now = Math.max(ms, now + NEXT_PAINT_MS);
    const due = timers.filter((timer) => timer.due <= now);
    timers = timers.filter((timer) => timer.due > now);
    due.forEach(({ run }) => run());
    for (; sent < all.length && all[sent].at_ms <= ms; sent++) store.push(all[sent]);
    const run = paint;
    paint = undefined;
    run?.(now);
    return seen(store, ms, to);
  };
  return to(at_ms);
}

function seen(store: LineStore, at_ms: number, to: Story["to"]): Story {
  const call = store.call();
  const { state, card } = call;
  if (!state || store.skipped()) throw new Error(`the saved call cannot be read: ${store.skipped()} messages skipped`);
  const facts = (id = "") => store.line(id)?.record.facts as Fact[] | undefined;
  const name = store.lists.them.ids().flatMap((id) => facts(id) ?? []).find((fact) => fact.kind === "name");
  return {
    at_ms, state, call, store, to,
    me: typeof name?.value === "string" ? name.value : "",
    fact: facts(card?.why?.line_id)?.find((fact) => fact.id === card?.why?.fact_id),
  };
}
