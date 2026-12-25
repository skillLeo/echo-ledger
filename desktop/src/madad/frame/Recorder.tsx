// The buttons of the call window that the core answers: Start, Pause, Resume, Stop and Mark, the captions, and the two voices. A press asks
// for it, and what the window shows of the call changes only when the core says so. What went wrong stands over the bar until something
// else is pressed.
import { useCallback, useEffect, useLayoutEffect, useRef, useState, type ReactNode } from "react";
import { t } from "../../i18n";
import { api, errorMessage } from "../../lib/ipc";
import type { ReadOnlyCore } from "../readonly/useReadOnly";
import { word, type WindowLang } from "../words";
import type { FrameAction, Moment, Said } from "./FrameView";
import type { VoicesOff } from "./SwitchedOff";

/** How it is when the button is pressed: the press asks for the other. */
interface Now {
  captionsOn: boolean;
  turn: (voice: keyof VoicesOff) => Promise<void>;
  /** The call that is read only: nothing records it, so its own core hears the presses. */
  read: ReadOnlyCore | null;
}

const ASKS = {
  start: () => api.startRecording(),
  pause: ({ read }: Now) => read?.pause() ?? api.pauseRecording(),
  resume: ({ read }: Now) => read?.goOn() ?? api.resumeRecording(),
  stop: ({ read }: Now) => read?.end() ?? api.stopRecording(),
  mark: () => api.markMoment(),
  captions: ({ captionsOn }: Now) => api.madadCaptions(!captionsOn),
  your_voice: ({ turn }: Now) => turn("me"),
  their_voice: ({ turn }: Now) => turn("them"),
} as const;
type Press = keyof typeof ASKS;

/** What this part does of the frame's buttons. */
export const RECORDER = Object.keys(ASKS) as readonly Press[];
/** Done when the call says so, not with the answer. */
const WITH_THE_CALL: readonly Press[] = ["start", "pause", "resume", "stop", "captions"];
export const isRecorder = (action: FrameAction): action is Press => (RECORDER as readonly FrameAction[]).includes(action);

/** So long "Marked" stands. */
export const MARKED_MS = 4000;
/** The core did it, but the call does not say so yet. After this the button takes a press again. */
export const SETTLES_MS = 2000;

export interface Recorder {
  press: (action: Press) => void;
  /** Pressed, and nothing has answered yet. */
  busy: Press | null;
  said: Said | null;
  /** Null: the core has not said it, or no call runs. */
  voicesOff: VoicesOff | null;
  /** A press beside the bar went wrong: it is said over the bar too. */
  failed: (why: unknown) => void;
  /** Start, once the call that was read only is gone from the window. */
  startAfterReading: () => void;
}

interface Asked {
  action: Press | null;
  late?: ReturnType<typeof setTimeout>;
}

interface RecorderOfProps {
  lang: WindowLang;
  moment: Moment;
  /** "Everybody said yes" is asked: a start that waits for it did not go wrong, and the page says what comes first. */
  waits: boolean;
  captionsOn: boolean;
  /** "Read only" is chosen, or such a call goes on. */
  read?: ReadOnlyCore | null;
  children: (recorder: Recorder) => ReactNode;
}

export function RecorderOf({ lang, moment, waits, captionsOn, read = null, children }: RecorderOfProps) {
  const [busy, setBusy] = useState<Press | null>(null);
  const [said, setSaid] = useState<Said | null>(null);
  /** The press that counts: the answer to an older one says nothing any more. */
  const last = useRef<Asked>({ action: null });
  const asks = useRef(waits);
  const runs = moment === "live" || moment === "paused";
  const [voicesOff, turn] = useVoices(runs);
  const now = useRef<Now>({ captionsOn, turn, read });
  useLayoutEffect(() => { now.current = { captionsOn, turn, read }; });

  const settle = useCallback(() => {
    clearTimeout(last.current.late);
    last.current = { action: null };
    setBusy(null);
  }, []);
  // The call has moved on, or the question stands on the page: nothing that was said of a press before is true any more.
  useLayoutEffect(() => {
    asks.current = waits;
    return () => { settle(); setSaid(null); };
  }, [moment, waits, captionsOn, settle]);

  const press = useCallback((action: Press) => {
    if (last.current.action === action) return;
    clearTimeout(last.current.late);
    const mine: Asked = (last.current = { action });
    setBusy(action);
    setSaid(null);
    ASKS[action](now.current).then(() => {
      if (mine !== last.current) return;
      if (WITH_THE_CALL.includes(action)) return void (mine.late = setTimeout(settle, SETTLES_MS));
      settle();
      if (action === "mark") setSaid({ text: word("bar.marked", lang) });
    }, (e: unknown) => {
      if (mine !== last.current) return;
      settle();
      if (!asks.current) setSaid({ text: t(errorMessage(e)), bad: true });
    });
  }, [lang, settle]);

  const failed = useCallback((why: unknown) => setSaid({ text: t(errorMessage(why)), bad: true }), []);
  const startsNext = useRef(false);
  const startAfterReading = useCallback(() => { if (now.current.read) startsNext.current = true; else press("start"); }, [press]);
  const reads = read !== null;
  useEffect(() => {
    if (reads || !startsNext.current) return;
    startsNext.current = false;
    press("start");
  }, [reads, press]);

  useEffect(() => {
    if (!said) return;
    const gone = () => setSaid(null);
    if (!said.bad) {
      const late = setTimeout(gone, MARKED_MS);
      return () => clearTimeout(late);
    }
    const key = (e: KeyboardEvent) => { if (e.key === "Escape") gone(); };
    document.addEventListener("click", gone, true);
    document.addEventListener("keydown", key, true);
    return () => {
      document.removeEventListener("click", gone, true);
      document.removeEventListener("keydown", key, true);
    };
  }, [said]);

  return children({ press, busy, said, voicesOff, failed, startAfterReading });
}

/** Which voices are off in the call that runs, and a way to turn one. The core keeps it with the recording, so a window that opens again asks
 *  for it, and the next call starts with both. */
function useVoices(runs: boolean) {
  const [off, setOff] = useState<VoicesOff | null>(null);
  /** The call that runs: what is answered about an older one counts no more. */
  const call = useRef<{ off: VoicesOff | null } | null>(null);
  const ask = useCallback(async (voice: keyof VoicesOff | null, isOff: boolean) => {
    const of = call.current;
    const now = await api.madadVoice(voice, isOff);
    if (of && of === call.current) setOff(of.off = now);
  }, []);
  useEffect(() => {
    if (!runs) return;
    call.current = { off: null };
    ask(null, false).catch(() => undefined);
    return () => { call.current = null; setOff(null); };
  }, [runs, ask]);
  const turn = useCallback((voice: keyof VoicesOff) => ask(voice, !call.current?.off?.[voice]), [ask]);
  return [off, turn] as const;
}
