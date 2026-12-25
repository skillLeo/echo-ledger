// "Read only, keep nothing" as the core tells it (read_only/shown.rs). A press never changes what is shown: only the core's answer
// or its news does. Null: the core has not answered yet, so the window neither offers the choice nor says that nothing is saved.
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { api, listenTo, type ReadOnlyDoes, type ReadOnlyFacts } from "../../lib/ipc";
import type { CallTime } from "../frame/clock";

export interface ReadOnlyCore {
  facts: ReadOnlyFacts | null;
  /** How long both sides were heard. */
  time: CallTime;
  choose: () => void;
  /** Everybody said yes to the question that stands in the window. */
  yes: () => void;
  no: () => void;
  askAgain: () => void;
  pause: () => void;
  goOn: () => void;
  end: () => void;
  /** Somebody pressed Record: the call stays read only, … */
  keepReading: () => void;
  /** … or it ends and everybody is asked for the recording. */
  stopAndRecord: () => void;
}

const quiet = () => undefined;
const NOT_YET: CallTime = { ms: 0, running: false };

export function useReadOnly(): ReadOnlyCore {
  const [facts, setFacts] = useState<ReadOnlyFacts | null>(null);
  /** Answers and news can overtake each other. An answer counts only if nothing was asked and nothing came since; otherwise the
   *  core is asked once more how it stands now. */
  const newest = useRef(0);
  const isOpen = useRef(true);

  const ask = useCallback((does: ReadOnlyDoes, run?: number) => {
    const mine = ++newest.current;
    api.readOnly(does, run).then((now) => {
      if (!isOpen.current) return;
      if (mine === newest.current) setFacts(now);
      else ask("look");
    }, quiet);
  }, []);

  useEffect(() => {
    isOpen.current = true;
    let alive = true;
    const listening = listenTo("read-only:changed", (now) => {
      if (!alive) return;
      newest.current++;
      setFacts(now);
    });
    // Asked only once it listens, so no news in between is lost.
    const look = () => { if (alive) ask("look"); };
    listening.then(look, look);
    return () => {
      alive = isOpen.current = false;
      listening.then((stop) => stop(), quiet);
    };
  }, [ask]);

  return useMemo(() => ({
    facts,
    time: facts ? { ms: facts.elapsedMs, running: facts.moment === "live" } : NOT_YET,
    choose: () => ask("choose"),
    // With the number of the question the person saw: a yes to an earlier one starts nothing.
    yes: () => { if (facts) ask("yes", facts.run); },
    no: () => ask("no"),
    askAgain: () => ask("ask_again"),
    pause: () => ask("pause"),
    goOn: () => ask("go_on"),
    end: () => ask("end"),
    keepReading: () => ask("keep_reading"),
    stopAndRecord: () => ask("stop_and_record"),
  }), [facts, ask]);
}
