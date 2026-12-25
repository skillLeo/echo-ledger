// How the call window stands, as the core reads it back from the system, and what its own choices ask of the core. A press never changes
// what is shown: only the core's answer does. One thing goes on the press itself: "private", with every card that is only for the user, when
// the window is to be shown to others. Null: the core has not answered yet, so nothing is said to be true.
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { flushSync } from "react-dom";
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
/** So long an old answer may stand while a new one is asked for. A later answer still counts. */
export const ANSWER_MS = 1000;
/** A window that is hidden draws no picture: it is not waited for longer than this. */
const DRAWN_MS = 100;

const notChecked = (facts: CallFacts): CallFacts => ({ ...facts, line: "not_checked", lineWords: "" });

/** When what stands in the page now is on the screen: the picture after the next one. */
const drawn = () => new Promise<void>((done) => {
  const late = setTimeout(done, DRAWN_MS);
  requestAnimationFrame(() => requestAnimationFrame(() => { clearTimeout(late); done(); }));
});

export function useCallCore(): CallCore {
  const [facts, setFacts] = useState<CallFacts | null>(null);
  /** Answers can overtake each other: only the one asked for last counts. */
  const asked = useRef(0);
  /** Asks to show the window to others that the core has not answered: until then no older answer makes it private again. */
  const showing = useRef(0);
  /** The last press: "Shown" waits for a picture and "Hidden" does not, so the later one has to win whatever comes first. */
  const wantsShown = useRef(false);
  const isOpen = useRef(true);
  const take = useCallback((ask: () => Promise<CallFacts>) => {
    const mine = ++asked.current;
    // Something changed and nobody can say what. The window keeps its place, but nothing may go on promising that nobody else sees it.
    const unknown = () => { if (mine === asked.current) setFacts((old) => old && notChecked(old)); };
    const late = setTimeout(unknown, ANSWER_MS);
    ask().then((now) => { if (mine === asked.current) setFacts(showing.current && now.line === "private" ? notChecked(now) : now); }, unknown).finally(() => clearTimeout(late));
    return () => mine === asked.current;
  }, []);

  /** The core shows the window before it answers, so what is only for the user leaves the screen before the core is asked. */
  const show = useCallback(() => {
    showing.current++;
    wantsShown.current = true;
    flushSync(() => setFacts((old) => old && notChecked(old)));
    const isLast = take(async () => {
      let sent = false;
      try {
        await drawn();
        if (!wantsShown.current) return await api.callFacts();
        sent = true;
        return await api.callShare(true);
      } finally {
        showing.current--;
        // "Hidden" was pressed while this was on its way: it is said again, so the window ends hidden.
        if (sent && !wantsShown.current) take(() => api.callShare(false));
        // Another answer was asked for in between and may have been held back: once more.
        else if (isOpen.current && !isLast()) take(api.callFacts);
      }
    });
  }, [take]);

  const hide = useCallback(() => {
    wantsShown.current = false;
    take(() => api.callShare(false));
  }, [take]);

  useEffect(() => {
    let alive = true;
    isOpen.current = true;
    const listening = listenTo("call:changed", () => take(api.callFacts));
    // Asked only once it listens, so no change in between is lost.
    listening.then(() => { if (alive) take(api.callFacts); }, () => { if (alive) take(api.callFacts); });
    return () => {
      alive = isOpen.current = false;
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
    hide: (hidden) => (hidden ? hide() : show()),
  }), [facts, hide, show]);
}
