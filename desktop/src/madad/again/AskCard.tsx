// The ready sentence for the other side, over the captions: to read out or to copy. It stands still with the words it came with while the
// lines go on: whoever is reading it out must not see it change. Nothing of it is sent.
import { useEffect, useLayoutEffect, useRef, useState, type RefObject } from "react";
import { createPortal } from "react-dom";
import { CaptionIcon } from "../captions/icons";
import { Said } from "../cards/Said";
import { menuProps } from "../frame/menuText";
import { PopUp } from "../frame/PopUp";
import { useCallState } from "../store/hooks";
import { word, type WindowLang } from "../words";
import { placeIn, stays } from "./AddName";
import type { AskThem } from "./askThem";

/** So long the button says "Copied". */
const COPIED_MS = 1500;

interface AskCardProps {
  lang: WindowLang;
  says: AskThem;
  /** The button it came from, inside the line. */
  from: RefObject<HTMLElement | null>;
  onClose: () => void;
}

export function AskCard({ lang, says, from, onClose }: AskCardProps) {
  const [copied, setCopied] = useState<"yes" | "no">();
  const holder = useRef<HTMLSpanElement>(null);
  // Where it was opened: the line may be gone from the page a moment later.
  const [{ line, all }] = useState(() => {
    const at = from.current?.closest(".mdw-line");
    return { line: at, all: at?.closest(".mdb") };
  });
  useLayoutEffect(() => {
    if (!all || !line || !holder.current) return;
    for (const [name, px] of Object.entries(placeIn(all, line))) holder.current.style.setProperty(name === "inlineSize" ? "inline-size" : name, `${px}px`);
  }, [all, line]);
  useEffect(() => {
    if (copied !== "yes") return;
    const end = setTimeout(() => setCopied(undefined), COPIED_MS);
    return () => clearTimeout(end);
  }, [copied]);
  // The call is over: there is nobody to ask any more.
  const state = useCallState()?.state;
  const close = useRef(onClose);
  useEffect(() => void (close.current = onClose));
  useEffect(() => {
    if (state !== "live" && state !== "paused") close.current();
  }, [state]);

  const copy = () => {
    const wrote = navigator.clipboard?.writeText(says.text) ?? Promise.reject(new Error("no clipboard"));
    wrote.then(() => setCopied("yes"), () => setCopied("no"));
  };
  if (!all) return null;
  return createPortal(
    <span ref={holder} className="mdg-over" onClick={stays} onKeyDown={stays} onPointerDown={stays}>
      <PopUp id="mdg-ask-card" label={word("again.askThem", lang)} from={from} onClose={onClose} className="mdg-card">
        <div className="mdg-to-say" {...menuProps(lang)}>
          {/* It is read aloud as it stands: its digits are its own. */}
          <Said as="p" className="mdg-says-it" text={says.text} lang={says.lang} />
          {says.meaning && <Said as="p" className="mdg-means" text={says.meaning.text} lang={says.meaning.lang} />}
          <div className="mdg-to-say-acts">
            <button type="button" className="mdg-do" onClick={copy}>{copied === "yes" && <CaptionIcon name="check" />}<span aria-live="polite">{word(copied === "yes" ? "strip.copied" : "strip.copy", lang)}</span></button>
            <button type="button" className="mdg-do mdg-do--quiet" onClick={onClose}>{word("again.close", lang)}</button>
          </div>
          {copied === "no" && <p className="mdg-says" role="alert">{word("yes.copyFailed", lang)}</p>}
        </div>
      </PopUp>
    </span>,
    all,
  );
}
