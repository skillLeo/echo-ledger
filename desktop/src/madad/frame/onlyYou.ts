// Whether the recording of this call has only our user's microphone, as the core says it every second. It is said for as long as it is true.
import { useEffect, useState } from "react";
import { listenTo, type RecordingState } from "../../lib/ipc";
import type { WordKey } from "../words";

/** What is said of it: the other side may still come, or it is not allowed, or our user's side is missing too. Null: nothing is known to be missing. */
export type OnlyYou = Extract<WordKey, "voice.onlyYouYet" | "voice.onlyYou" | "voice.nothing"> | null;

export function onlyYouOf({ active, mode, missing }: Pick<RecordingState, "active" | "mode" | "missing">): OnlyYou {
  const found = active && mode === "call" ? missing?.find(({ otherSide }) => otherSide === "not_yet" || otherSide === "permission")?.otherSide : undefined;
  if (found && missing?.some(({ kind }) => kind === "microphone")) return "voice.nothing";
  return found ? (found === "not_yet" ? "voice.onlyYouYet" : "voice.onlyYou") : null;
}

export function useOnlyYou(): OnlyYou {
  const [now, setNow] = useState<OnlyYou>(null);
  useEffect(() => {
    const listening = listenTo("recording:state", (state) => setNow(onlyYouOf(state)));
    return () => void listening.then((stop) => stop()).catch(() => undefined);
  }, []);
  return now;
}
