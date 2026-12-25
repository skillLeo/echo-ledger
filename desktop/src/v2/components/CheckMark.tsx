// "Check amount" on a transcript line (GT-02), for the recording page and the shared page: the number underlined where it
// stands, and beside the line the words to check with the original's. Both sit inside the line, so a press on the mark
// plays its moment and a screen reader reads it with the line.
import { Fragment, type ReactNode } from "react";
import { useT } from "../../i18n";
import type { ViewCheck } from "../../lib/ipc";
import { checkNotes, doubtPieces } from "../../lib/checkMarks";
import "./checkMark.css";

/** A piece of a line that starts at `from` in it, the words to check underlined; the same text when none are in it. */
export function doubted(text: string, from: number, checks: readonly ViewCheck[]): ReactNode {
  const pieces = doubtPieces(text, from, checks);
  if (!pieces.some((p) => p.doubt)) return text;
  return pieces.map((p, k) => (p.doubt ? <span key={k} className="el-doubt">{p.text}</span> : <Fragment key={k}>{p.text}</Fragment>));
}

/** The mark beside a line; nothing for a line with nothing to check. `lang` is the original's language: its letters. */
export function CheckMark({ checks, lang }: { checks: readonly ViewCheck[]; lang?: string }) {
  const { t } = useT();
  const labels = { "Check amount": t("Check amount"), "Check number": t("Check number"), "Check date": t("Check date"), "Check time": t("Check time") };
  return checkNotes(checks).map((n, k) => (
    <Fragment key={k}>
      {" "}
      <span className="el-segment__note el-doubt-note">
        {/* The dot stands in the line's direction. The label, its colon and the original's words read as one piece in the
            label's own direction, so an Urdu label comes first on an English line too; the words keep theirs inside it. */}
        · <bdi>
          {labels[n.label]}
          {n.heard !== null && <>: <bdi dir="auto" lang={lang} className="el-doubt-note__heard">{n.heard}</bdi></>}
        </bdi>
      </span>
    </Fragment>
  ));
}
