// The line store in React. A component that uses useLine(id) draws again only when that line changed; one that uses
// useLineIds() only when a line of that list came or left.
import { createContext, useCallback, useContext, useSyncExternalStore } from "react";
import type { CallState } from "./events";
import type { CallView, LineStore, ListName, StoredLine } from "./lineStore";

const StoreContext = createContext<LineStore | null>(null);
export const LineStoreProvider = StoreContext.Provider;

export function useLineStore(): LineStore {
  const store = useContext(StoreContext);
  if (!store) throw new Error("the call window's lines need a LineStoreProvider");
  return store;
}

/** Nothing when the line has left since the list was drawn. */
export function useLine(id: string): StoredLine | undefined {
  const store = useLineStore();
  const subscribe = useCallback((run: () => void) => store.subscribeLine(id, run), [store, id]);
  return useSyncExternalStore(subscribe, () => store.line(id));
}

export function useLineIds(list: ListName = "all"): readonly string[] {
  const { subscribe, ids } = useLineStore().lists[list];
  return useSyncExternalStore(subscribe, ids);
}

/** Somebody of this side is speaking: their newest line still moves. Draws again only when that begins or ends, and then right
 *  after the frame that shows the word: whoever asks draws much around the lines, and the first word of a line would wait for it. */
export function useTalking(side: "me" | "them"): boolean {
  const store = useLineStore();
  const talks = useCallback(() => {
    const ids = store.lists[side].ids();
    const line = store.line(ids[ids.length - 1] ?? "");
    return line?.record.state === "moving" && !line.gone;
  }, [store, side]);
  const subscribe = useCallback((run: () => void) => {
    let told = talks();
    return store.subscribeLines(() => {
      if (talks() === told) return;
      told = !told;
      setTimeout(run);
    });
  }, [store, talks]);
  return useSyncExternalStore(subscribe, talks);
}

/** Who talks in which language, whether captions and checks run. Draws again only when one of them changed. */
export function useCallState(): CallState | undefined {
  const store = useLineStore();
  return useSyncExternalStore(store.subscribeCall, () => store.call().state);
}

/** The call around the lines: its state, the open card, the sentence to say and the deal. */
export function useCall(): CallView {
  const store = useLineStore();
  return useSyncExternalStore(store.subscribeCall, store.call);
}
