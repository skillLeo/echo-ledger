// During a call that is read only, in the place of the checks and the answers: that nothing is saved, when the text goes, and what is
// off. When somebody presses Record (a key, the menu), the same place asks once.
import { useEffect, useId, useRef, useState } from "react";
import { FrameIcon } from "../frame/icons";
import type { FrameSize } from "../frame/size";
import { Act } from "../pages/Act";
import { word, type WindowLang, type WordKey } from "../words";

/** The words beside the name. In a low window they are one line that may end in "…": a press shows all of it. */
function Line({ as, children }: { as: FrameSize["strip"]; children: string }) {
  const [whole, setWhole] = useState(false);
  if (as !== "row") return <span>{children}</span>;
  return (
    <span className="mdf-holder mdk-line">
      <button type="button" aria-expanded={whole} onClick={() => setWhole(!whole)} onBlur={() => setWhole(false)} onKeyDown={(e) => { if (e.key === "Escape") setWhole(false); }}>{children}</button>
      <span className="mdf-tip mdf-tip--above" aria-hidden="true" data-whole={whole || undefined}>{children}</span>
    </span>
  );
}

/** Before a call with "Read only" chosen: no check and no answer will come, so their waiting places would promise too much. */
export const ReadOnlyWaits = ({ lang, as }: Pick<ReadOnlyStripProps, "lang" | "as">) => (
  <section className="mdk-strip" data-as={as} aria-label={word("readOnly.name", lang)}>
    <FrameIcon name="captions" />
    <div className="mdk-words">
      <strong>{word("readOnly.name", lang)}</strong>
      <Line as={as}>{word("readOnly.off", lang)}</Line>
    </div>
  </section>
);

export interface ReadOnlyStripProps {
  lang: WindowLang;
  as: FrameSize["strip"];
  /** Somebody pressed Record: the question stands here until it is answered. */
  asks: boolean;
  /** The captions that listen now have no translation. */
  untranslated: boolean;
  onGoOn: () => void;
  /** Reading stops; the window then asks everybody for the recording. */
  onRecord: () => void;
}

export function ReadOnlyStrip({ lang, as, asks, untranslated, onGoOn, onRecord }: ReadOnlyStripProps) {
  const title = useId();
  const choices = useRef<HTMLSpanElement>(null);
  const w = (key: WordKey) => word(key, lang);
  // The keyboard lands on the choice that changes nothing, and is back where it was once the question is answered.
  useEffect(() => {
    if (!asks) return;
    const before = document.activeElement;
    choices.current?.querySelector<HTMLElement>("button")?.focus();
    return () => { if (before instanceof HTMLElement && before.isConnected) before.focus(); };
  }, [asks]);
  const row = as === "row";
  const plain = untranslated && !asks;
  return (
    <section className="mdk-strip" data-as={as} data-asks={asks || undefined} aria-labelledby={title}>
      <FrameIcon name={asks ? "start" : "captions"} />
      <div className="mdk-words" role="status">
        <strong id={title}>{w(asks ? "readOnly.switch" : "readOnly.live")}</strong>
        {plain && !row && <span className="mdk-plain">{w("readOnly.untranslated")}</span>}
        <Line as={as}>{plain && row ? `${w("readOnly.untranslated")} ${w("readOnly.live.more")}` : w(asks ? "readOnly.switch.more" : "readOnly.live.more")}</Line>
        {!asks && !row && <span className="mdk-quiet">{w("readOnly.off")}</span>}
      </div>
      {asks && (
        <span ref={choices} className="mdk-acts">
          <Act look="outlined" onPress={onGoOn}>{w("readOnly.switch.keep")}</Act>
          <Act look="tint" onPress={onRecord}>{w("readOnly.switch.do")}</Act>
        </span>
      )}
    </section>
  );
}
