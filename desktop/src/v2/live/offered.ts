// What Live and Coach offer, asked the same way in both places (and in Live's panel).
import { useEffect, useState } from "react";
import { listenTo, type AppStatus } from "../../lib/ipc";
import { translateAvailability, useTranslateAvailability } from "../../lib/translate";
import { useLocked } from "../../views/main/Upgrade";

/** Live Assist is offered (Live's card, the Coach place) to someone who may record, while live_assist is on. */
export function liveAssistOffered({ liveAssist, canRecord }: { liveAssist: boolean; canRecord: boolean }): boolean {
  return liveAssist && canRecord;
}

/**
 * Live Translate: whether Live lists it, where it runs, and where it is held back by the system or the plan (saying
 * which); a server without it at all doesn't list it. As today's Record page: a plan without it shows it locked.
 */
export function useLiveTranslate(status: Pick<AppStatus, "platform" | "plan">) {
  const locked = useLocked("live_translate");
  const answer = useTranslateAvailability();
  const translate = translateAvailability(answer, status.platform, status.plan.liveTranslate && !locked);
  const shown = translate.available || translate.reason === "platform" || locked || answer?.reason === "plan";
  return { translate, shown };
}

/**
 * "Get help on this call" is offered while the call `clientRef` records with no Live Assist on it: the core's
 * once-a-second recording state says so (`assistHelp`). Until it has, it is offered.
 */
export function useAssistHelp(clientRef: string | null): boolean {
  const [help, setHelp] = useState<{ ref: string; on: boolean } | null>(null);
  useEffect(() => {
    if (!clientRef) return;
    let gone = false;
    const off = listenTo("recording:state", (state) => {
      if (!gone && (!state.recordingId || state.recordingId === clientRef)) setHelp({ ref: clientRef, on: state.assistHelp !== false });
    });
    return () => {
      gone = true;
      void off.then((f) => f());
    };
  }, [clientRef]);
  return !!clientRef && (help?.ref !== clientRef || help.on);
}
