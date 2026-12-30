// During the call: a sign beside the privacy sign that says what was pressed and when. Behind it the sentence once more, for
// somebody who joins later, and "Someone said no", which asks once and then ends the call's capture for good.
import { useEffect, useId, useRef, useState } from "react";
import { Halves } from "../frame/Halves";
import { FrameIcon } from "../frame/icons";
import { PopUp } from "../frame/PopUp";
import { Act } from "../pages/Act";
import { word, type WindowLang, type WordKey } from "../words";
import { Notice } from "./Notice";
import { pressedAt, type YesKind } from "./said";

export interface TheirYesProps {
  lang: WindowLang;
  kind: YesKind;
  pressed: Date;
  theirLanguage?: string | null;
  /** A recording is stopped and deleted, "Read only" is stopped. */
  onNo: () => void;
}

export function TheirYes({ lang, kind, pressed, theirLanguage, onNo }: TheirYesProps) {
  const place = useRef<HTMLSpanElement>(null);
  const about = useId();
  const [open, setOpen] = useState(false);
  const [asks, setAsks] = useState(false);
  const goOn = useRef<HTMLDivElement>(null);
  const w = (key: WordKey, fill?: Record<string, string>) => word(key, lang, fill);
  const close = () => { setOpen(false); setAsks(false); };
  // The question takes the place of the button that opened it. The keyboard lands on the choice that deletes nothing.
  useEffect(() => { if (asks) goOn.current?.querySelector<HTMLElement>("button")?.focus(); }, [asks]);
  return (
    <span ref={place} className="mdf-sign-place">
      <button type="button" className="mdf-sign mdy-sign" aria-expanded={open} aria-controls={open ? about : undefined} aria-label={w("yes.sign")} onClick={() => (open ? close() : setOpen(true))}><FrameIcon name="check" /><span><Halves>{w("yes.sign")}</Halves></span></button>
      {open && (
        <PopUp id={about} label={w("yes.sign")} from={place} onClose={close} className="mdf-about mdy-about">
          {asks ? (
            <>
              <strong>{w(`yes.stop.${kind}`)}</strong>
              <p className="mdy-quiet">{w(`yes.stop.${kind}.more`)}</p>
              <div className="mdy-acts" ref={goOn}>
                <Act look="outlined" onPress={() => { place.current?.querySelector("button")?.focus(); close(); }}>{w("yes.stop.keep")}</Act>
                <span className="mdy-danger"><Act look="outlined" onPress={() => { close(); onNo(); }}>{w(`yes.stop.${kind}.do`)}</Act></span>
              </div>
            </>
          ) : (
            <>
              <p>{w("yes.pressed", { time: pressedAt(pressed, lang) })}</p>
              <strong>{w("yes.joined")}</strong>
              <Notice lang={lang} kind={kind} theirLanguage={theirLanguage} />
              <div className="mdy-acts mdy-end"><Act look="outlined" onPress={() => setAsks(true)}>{w("yes.no")}</Act></div>
            </>
          )}
        </PopUp>
      )}
    </span>
  );
}
