// The line store in React. A component that uses useLine(id) draws again only when that line changed; one that uses
// useLineIds() only when a line of that list came or left.
import { createContext, useCallback, useContext, useSyncExternalStore } from "react";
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

/** The call around the lines: its state, the open card, the sentence to say and the deal. */
export function useCall(): CallView {
  const store = useLineStore();
  return useSyncExternalStore(store.subscribeCall, store.call);
}
