// Whether the recording of this call has only our user's microphone, as the core says it every second. It is said for as long as it is true.
import { useEffect, useState } from "react";
import { api, listenTo, type MissingPermission, type RecordingState } from "../../lib/ipc";
import type { WordKey } from "../words";

/** What is said of it: the other side may still come, or it is not allowed, or our user's side is missing too. Null: nothing is known to be missing. */
export type OnlyYou = Extract<WordKey, "voice.onlyYouYet" | "voice.onlyYou" | "voice.nothing"> | null;

type Said = Pick<RecordingState, "active" | "mode" | "missing">;

/** Whether it holds nothing, because the app may not use what it needs. */
function isNothingRecorded({ active, mode, missing }: Said): boolean {
  // The computer's sound that was only silent so far is recorded.
  const isMissing = (what: MissingPermission["kind"]) => missing?.some(({ kind, otherSide }) => kind === what && otherSide !== "no_sound") ?? false;
  if (!active || !isMissing("microphone")) return false;
  // A recording in the room has the microphone alone.
  return mode === "mic_note" || (mode === "call" && isMissing("system_audio"));
}

export function onlyYouOf(state: Said): OnlyYou {
  if (isNothingRecorded(state)) return "voice.nothing";
  const { active, mode, missing } = state;
  const found = active && mode === "call" ? missing?.find(({ otherSide }) => otherSide === "not_yet" || otherSide === "permission")?.otherSide : undefined;
  return found ? (found === "not_yet" ? "voice.onlyYouYet" : "voice.onlyYou") : null;
}

export function useOnlyYou(): OnlyYou {
  const [now, setNow] = useState<OnlyYou>(null);
  useEffect(() => {
    let isOld = false;
    const listening = listenTo("recording:state", (state) => {
      isOld = true;
      setNow(onlyYouOf(state));
    });
    // The bar comes with each closing of the window: it asks at once, and an answer that is late never goes over what was said since.
    api.recordingState().then((state) => { if (!isOld) setNow(onlyYouOf(state)); }).catch(() => undefined);
    return () => {
      isOld = true;
      void listening.then((stop) => stop()).catch(() => undefined);
    };
  }, []);
  return now;
}
