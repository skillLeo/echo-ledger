// The two languages of the call that runs: which they are, and another one picked while it goes on. The core does the change (madad/languages.rs):
// it answers once the captions go on in the new language, or that it could not be started and the one before goes on. One change at a time:
// what is picked meanwhile waits, and of several picks only the last one is asked for (the arrow keys pick on their way).
import { useCallback, useEffect, useRef, useState } from "react";
import { api, type CallLanguages } from "../../lib/ipc";

export interface LanguagesOfCall {
  /** As the core has them, or as they were just picked. Null: not known, or nothing can be changed now. */
  now: CallLanguages | null;
  isChanging: boolean;
  /** How the last pick ended. */
  ended: "changed" | "failed" | null;
  pick: (side: "me" | "them", language: string) => void;
}

/** `of`: the call that runs. `me` and `them` are what it says of its two sides: when they change elsewhere, the core is asked again. */
export function useLanguages(of: string | undefined, me?: string, them?: string): LanguagesOfCall {
  const [now, setNow] = useState<CallLanguages | null>(null);
  const [isChanging, setChanging] = useState(false);
  const [ended, setEnded] = useState<LanguagesOfCall["ended"]>(null);
  /** Counts the calls, so an answer about one before changes nothing. */
  const turn = useRef(0);
  /** The last pick that the core has not heard of yet. */
  const next = useRef<CallLanguages | null>(null);
  const isAsking = useRef(false);

  useEffect(() => {
    turn.current++;
    next.current = null;
    isAsking.current = false;
    setNow(null);
    setChanging(false);
    setEnded(null);
  }, [of]);
  // Not while one is picked: what stands there is newer than what the call says. After a refusal the core says which ones go on.
  useEffect(() => {
    if (of === undefined || isChanging) return;
    let isOver = false;
    void api.madadLanguages(of).catch(() => null).then((languages) => { if (!isOver) setNow(languages); });
    return () => { isOver = true; };
  }, [of, me, them, isChanging]);

  const pick = useCallback((side: "me" | "them", language: string) => {
    if (of === undefined || !now || now[side] === language) return;
    next.current = { ...now, [side]: language };
    setNow(next.current);
    setChanging(true);
    setEnded(null);
    if (isAsking.current) return;
    isAsking.current = true;
    const mine = turn.current;
    void (async () => {
      let how: LanguagesOfCall["ended"] = null;
      while (mine === turn.current && next.current) {
        const asked = next.current;
        next.current = null;
        how = await api.madadLanguagesSet(of, asked.me, asked.them).then(() => "changed" as const, () => "failed" as const);
      }
      if (mine !== turn.current) return;
      isAsking.current = false;
      setChanging(false);
      setEnded(how);
    })();
  }, [now, of]);
  return { now, isChanging, ended, pick };
}
