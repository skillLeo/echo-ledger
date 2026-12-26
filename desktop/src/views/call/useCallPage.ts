// What the call window's page and the small bar's share: whether to draw (the core says so: a closed window draws
// nothing and lets clicks through), the parts to draw with, and the word to the core that the page is there.
import { useEffect, useState } from "react";
import { api } from "../../lib/ipc";
import { listenHere } from "../../lib/listenHere";
import { useConcealed } from "../../lib/privacy";
import { loadFrame, type FrameParts } from "./frame";

export function useCallPage(more: () => Promise<() => void>[]): { shown: boolean; parts: FrameParts | null } {
  const [shown, setShown] = useState(false);
  const [parts, setParts] = useState<FrameParts | null>(null);
  const concealed = useConcealed();

  useEffect(() => {
    let alive = true;
    // Its own only: the core tells the other of the two windows the opposite under the same name.
    const listening = [listenHere("call:show", (on) => setShown(!!on)), ...more()];
    // Ready once it listens and has its parts: the core shows the window only then, so nobody sees it half drawn. A part
    // that cannot be loaded never keeps the window away.
    void Promise.allSettled([loadFrame().then((loaded) => { if (alive) setParts(loaded); }), ...listening])
      .then(() => (alive ? api.callWindow("ready") : undefined))
      .catch(() => undefined);
    return () => {
      alive = false;
      listening.forEach((p) => p.then((unlisten) => unlisten()).catch(() => undefined));
    };
    // One subscription for the page's life.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  return { shown: shown && !concealed, parts };
}
