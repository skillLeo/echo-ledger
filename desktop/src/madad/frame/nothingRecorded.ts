// Whether a recording that runs holds nothing, because the app may not use what it needs. The core says every second what is missing.
import { useEffect, useState } from "react";
import { listenTo, type MissingPermission, type RecordingState } from "../../lib/ipc";

export function isNothingRecorded({ active, mode, missing }: Pick<RecordingState, "active" | "mode" | "missing">): boolean {
  // The computer's sound that was only silent so far is recorded.
  const isMissing = (what: MissingPermission["kind"]) => missing?.some(({ kind, otherSide }) => kind === what && otherSide !== "no_sound") ?? false;
  if (!active || !isMissing("microphone")) return false;
  // A recording in the room has the microphone alone.
  return mode === "mic_note" || (mode === "call" && isMissing("system_audio"));
}

export function useNothingRecorded(): boolean {
  const [now, setNow] = useState(false);
  useEffect(() => {
    const listening = listenTo("recording:state", (state) => setNow(isNothingRecorded(state)));
    return () => void listening.then((stop) => stop()).catch(() => undefined);
  }, []);
  return now;
}
