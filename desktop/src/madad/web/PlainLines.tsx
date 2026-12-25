// Stands in the middle until the caption box is there (EL-Captions): the newest lines, oldest first, each drawn by itself.
import { memo } from "react";
import { CaptionLine } from "../CaptionLine";
import type { WindowLang } from "../words";
import { useCall, useLine, useLineIds } from "../store/hooks";
import { paintLine, type Rows } from "../store/paintLine";

const SHOWN = 30;

export function PlainLines({ lang, rows, localDigits }: { lang: WindowLang; rows: Rows; localDigits: boolean }) {
  const ids = useLineIds("all").slice(-SHOWN);
  return <div className="mdw-lines mdww-lines">{ids.map((id) => <Line key={id} id={id} lang={lang} rows={rows} localDigits={localDigits} old={id !== ids[ids.length - 1]} />)}</div>;
}

const Line = memo(function Line({ id, lang, rows, localDigits, old }: { id: string; lang: WindowLang; rows: Rows; localDigits: boolean; old: boolean }) {
  const line = useLine(id);
  const { state } = useCall();
  return line ? <CaptionLine line={paintLine(line, { uiLang: lang, call: state, old, rows, localDigits })} /> : null;
});
