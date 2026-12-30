// What the person switched off in this call, one line each under the captions, with the way back. The switch itself can stand in a closed
// pop-up, and words that were not written because a voice was off by mistake come back from nowhere.
import { useEffect, useLayoutEffect, useRef, useState } from "react";
import { word, type WindowLang, type WordKey } from "../words";
import type { FrameAction } from "./FrameView";
import type { OnlyYou } from "./onlyYou";
import { FrameIcon, type FrameIconName } from "./icons";

/** The voices that are recorded, and neither written nor checked. */
export interface VoicesOff {
  me: boolean;
  them: boolean;
}

/** A call begins a moment before its captions do: they are off only when they stay so. */
export const STAYS_OFF_MS = 1000;

export interface SwitchedOffProps {
  lang: WindowLang;
  /** The recording is paused, and no other place in the window says what that means. */
  paused?: string | null;
  /** The other side's name. */
  them: string;
  voicesOff: VoicesOff | null;
  captionsOff: boolean;
  /** The recording goes on meanwhile: not in a pause, and not in a call of which nothing is kept. */
  recorded: boolean;
  /** Only our user's microphone is recorded: nobody switched that off, so there is no button. */
  onlyYou?: OnlyYou;
  onTurnOn: (what: FrameAction) => void;
}

export function SwitchedOff({ lang, paused = null, them, voicesOff, captionsOff, recorded, onlyYou = null, onTurnOn }: SwitchedOffProps) {
  const noCaptions = useStaysSo(captionsOff);
  const w = (key: WordKey, fill?: Record<string, string>) => word(key, lang, fill);
  const box = useRef<HTMLDivElement>(null);
  const pressed = useRef<HTMLElement | null>(null);
  // The button goes with its line. Whoever pressed it by keyboard then stands at the captions, and not nowhere.
  useLayoutEffect(() => {
    if (!pressed.current || pressed.current.isConnected) return;
    pressed.current = null;
    if (document.activeElement === document.body) box.current?.closest(".mdf")?.querySelector<HTMLElement>(".mdf-middle")?.focus({ preventScroll: true });
  });
  // Only of a voice that is recorded.
  const goesOn = (isMissing: boolean) => (recorded && !isMissing ? ` ${w("voice.recorded")}` : "");
  const line = (what: FrameAction, icon: FrameIconName, text: string, turnOn: string, of?: string) => (
    <div key={what} className="mdf-off">
      <FrameIcon name={icon} />
      <p>{text}</p>
      <button type="button" className="mdf-turn-on" aria-label={of && `${turnOn}: ${of}`} onClick={(e) => { pressed.current = e.currentTarget; onTurnOn(what); }}>{turnOn}</button>
    </div>
  );
  return (
    <div ref={box} className="mdf-offs" role="status">
      {paused && <div className="mdf-off mdf-off--paused"><FrameIcon name="pause" /><p>{paused}</p></div>}
      {recorded && onlyYou && <div className="mdf-off mdf-off--missing"><FrameIcon name="warn" /><p>{w(onlyYou)}</p></div>}
      {/* Without captions no voice is written: which of the two is off makes no difference then. */}
      {noCaptions ? line("captions", "captions", w("window.captionsOff"), w("window.captionsOn")) : (
        <>
          {voicesOff?.me && line("your_voice", "micOff", w("voice.offMe") + goesOn(onlyYou === "voice.nothing"), w("voice.turnOn"), w("bar.0"))}
          {voicesOff?.them && line("their_voice", "speakerOff", w("voice.offThem", { name: them }) + goesOn(onlyYou !== null), w("voice.turnOn"), w("bar.1", { name: them }))}
        </>
      )}
    </div>
  );
}

function useStaysSo(is: boolean): boolean {
  const [stays, setStays] = useState(false);
  useEffect(() => {
    if (!is) return;
    const late = setTimeout(() => setStays(true), STAYS_OFF_MS);
    return () => { clearTimeout(late); setStays(false); };
  }, [is]);
  return is && stays;
}
