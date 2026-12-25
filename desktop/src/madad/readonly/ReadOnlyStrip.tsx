// During a call that is read only, in the place of the checks and the answers: that nothing is saved, when the text goes, and what is
// off. When somebody presses Record (a key, the menu), the same place asks once.
import { useEffect, useId, useRef } from "react";
import { FrameIcon } from "../frame/icons";
import type { FrameSize } from "../frame/size";
import { Act } from "../pages/Act";
import { word, type WindowLang, type WordKey } from "../words";

/** Before a call with "Read only" chosen: no check and no answer will come, so their waiting places would promise too much. */
export const ReadOnlyWaits = ({ lang, as }: Pick<ReadOnlyStripProps, "lang" | "as">) => (
  <section className="mdk-strip" data-as={as} aria-label={word("readOnly.name", lang)}>
    <FrameIcon name="captions" />
    <div className="mdk-words">
      <strong>{word("readOnly.name", lang)}</strong>
      <span>{word("readOnly.off", lang)}</span>
    </div>
  </section>
);

export interface ReadOnlyStripProps {
  lang: WindowLang;
  as: FrameSize["strip"];
  /** Somebody pressed Record: the question stands here until it is answered. */
  asks: boolean;
  onGoOn: () => void;
  /** Reading stops; the window then asks everybody for the recording. */
  onRecord: () => void;
}

export function ReadOnlyStrip({ lang, as, asks, onGoOn, onRecord }: ReadOnlyStripProps) {
  const title = useId();
  const choices = useRef<HTMLSpanElement>(null);
  const w = (key: WordKey) => word(key, lang);
  // The keyboard lands on the choice that changes nothing.
  useEffect(() => { if (asks) choices.current?.querySelector<HTMLElement>("button")?.focus(); }, [asks]);
  const row = as === "row";
  return (
    <section className="mdk-strip" data-as={as} data-asks={asks || undefined} aria-labelledby={title}>
      <FrameIcon name={asks ? "start" : "captions"} />
      <div className="mdk-words" role="status">
        <strong id={title}>{w(asks ? "readOnly.switch" : "readOnly.live")}</strong>
        <span>{w(asks ? "readOnly.switch.more" : "readOnly.live.more")}</span>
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
