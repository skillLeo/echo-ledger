// Whether a recording that runs holds nothing, because the app may not use what it needs. The core says every second what is missing.
import { useEffect, useState } from "react";
import { api, listenTo, type MissingPermission, type RecordingState } from "../../lib/ipc";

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
    let isOld = false;
    const listening = listenTo("recording:state", (state) => {
      isOld = true;
      setNow(isNothingRecorded(state));
    });
    // The bar comes with each closing of the window: it asks at once, and an answer that is late never goes over what was said since.
    api.recordingState().then((state) => { if (!isOld) setNow(isNothingRecorded(state)); }).catch(() => undefined);
    return () => {
      isOld = true;
      void listening.then((stop) => stop()).catch(() => undefined);
    };
  }, []);
  return now;
}
