// How the call window stands, as the core reads it back from the system, and what its own choices ask of the core. A press never changes
// what is shown: only the core's answer does. Null: the core has not answered yet, so nothing is said to be true.
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { api, listenTo, type CallFacts } from "../../lib/ipc";
import { ZOOM_EVENT, zoomNow } from "../../lib/zoom";

export interface CallCore {
  facts: CallFacts | null;
  sideView: () => void;
  bigWindow: () => void;
  keepOnTop: (on: boolean) => void;
  hide: (hidden: boolean) => void;
}

const quiet = () => undefined;

export function useCallCore(): CallCore {
  const [facts, setFacts] = useState<CallFacts | null>(null);
  /** Answers can overtake each other: only the one asked for last counts. */
  const asked = useRef(0);
  const take = useCallback((ask: () => Promise<CallFacts>) => {
    const mine = ++asked.current;
    ask().then((now) => { if (mine === asked.current) setFacts(now); }, quiet);
  }, []);

  useEffect(() => {
    let alive = true;
    const listening = listenTo("call:changed", () => take(api.callFacts));
    // Asked only once it listens, so no change in between is lost.
    listening.then(() => { if (alive) take(api.callFacts); }, () => { if (alive) take(api.callFacts); });
    return () => {
      alive = false;
      asked.current++;
      listening.then((stop) => stop(), quiet);
    };
  }, [take]);

  const side = facts?.side ?? false;
  useEffect(() => {
    if (!side) return;
    // Larger text needs a wider column.
    const wider = () => void api.callWindow("side", zoomNow()).catch(quiet);
    window.addEventListener(ZOOM_EVENT, wider);
    return () => window.removeEventListener(ZOOM_EVENT, wider);
  }, [side]);

  return useMemo(() => ({
    facts,
    sideView: () => void api.callWindow("side", zoomNow()).catch(quiet),
    bigWindow: () => void api.callWindow("full").catch(quiet),
    keepOnTop: (on) => void api.callWindow(on ? "on_top" : "not_on_top").catch(quiet),
    hide: (hidden) => take(() => api.callShare(!hidden)),
  }), [facts, take]);
}
