// "Read only, keep nothing" as the core tells it (read_only/shown.rs). A press never changes what is shown: only the core's answer
// or its news does. Null: the core has not answered yet, so the window neither offers the choice nor says that nothing is saved.
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { api, listenTo, type ReadOnlyDoes, type ReadOnlyFacts } from "../../lib/ipc";
import type { CallTime } from "../frame/clock";

/** The call that is read only now, from the choice to its end. */
export interface ReadsNow {
  moment: Exclude<ReadOnlyFacts["moment"], "off">;
  /** How long both sides were heard. */
  time: CallTime;
  /** The captions connect again. */
  back: boolean;
}

/** Each press fails when the core refuses it, and says why. */
type Press = () => Promise<void>;

export interface ReadOnlyCore {
  facts: ReadOnlyFacts | null;
  /** Null: no call is read only. */
  now: ReadsNow | null;
  choose: Press;
  /** Everybody said yes to the question that stands in the window. */
  yes: Press;
  no: Press;
  askAgain: Press;
  pause: Press;
  goOn: Press;
  end: Press;
  /** Somebody pressed Record: the call stays read only, … */
  keepReading: Press;
  /** … or it ends and everybody is asked for the recording. */
  stopAndRecord: Press;
}

const quiet = () => undefined;

const nowOf = ({ moment, elapsedMs, back }: ReadOnlyFacts): ReadsNow | null =>
  moment === "off" ? null : { moment, time: { ms: elapsedMs, running: moment === "live" }, back };

export function useReadOnly(): ReadOnlyCore {
  const [facts, setFacts] = useState<ReadOnlyFacts | null>(null);
  /** Answers and news can overtake each other. An answer counts only if nothing was asked and nothing came since; otherwise the
   *  core is asked once more how it stands now. */
  const newest = useRef(0);
  const isOpen = useRef(true);

  const ask = useCallback(async (does: ReadOnlyDoes, run?: number): Promise<void> => {
    const mine = ++newest.current;
    const now = await api.readOnly(does, run);
    if (!isOpen.current) return;
    if (mine === newest.current) setFacts(now);
    else ask("look").catch(quiet);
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
    const look = () => { if (alive) ask("look").catch(quiet); };
    listening.then(look, look);
    return () => {
      alive = isOpen.current = false;
      listening.then((stop) => stop(), quiet);
    };
  }, [ask]);

  return useMemo(() => ({
    facts,
    now: facts && nowOf(facts),
    choose: () => ask("choose"),
    // With the number of the question the person saw: a yes to an earlier one starts nothing.
    yes: async () => { if (facts) await ask("yes", facts.run); },
    no: () => ask("no"),
    askAgain: () => ask("ask_again"),
    pause: () => ask("pause"),
    goOn: () => ask("go_on"),
    end: () => ask("end"),
    keepReading: () => ask("keep_reading"),
    stopAndRecord: () => ask("stop_and_record"),
  }), [facts, ask]);
}
