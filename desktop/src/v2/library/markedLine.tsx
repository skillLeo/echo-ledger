// A transcript's line with every mark that stands in it, one over the other too: its suggested fixes, the words Find found,
// those the engine was not sure of, and what to check. The recording page's and the one of a recording somebody sent.
import { Fragment, type ReactNode } from "react";
import type { TranscriptSuggestion } from "../../lib/ipc";
import { piecesOf, type Place, type ShownLine } from "../../lib/lineMarks";
import { t, wordsIn, type Lang } from "../../i18n";
import { doubted } from "../components";

/** The tooltip of a word the engine was not sure of (kept as heard): in the window's language, or `lang`. */
export const unsureWord = (lang?: Lang) => wordsIn(lang).t("Not sure of this word. Click to hear it.");

/**
 * An unsure word as heard: a press plays from it (`play`, none while there is nothing to play). Out of the Tab order (a long
 * transcript would be hundreds of stops): the line's time plays it from the keys.
 */
export const unsureButton = (word: { text: string; start_ms: number }, key: number, play?: (ms: number) => void, on = false): ReactNode => (
  <button key={key} type="button" tabIndex={-1} className={on ? "el-word el-word--unsure el-word--on" : "el-word el-word--unsure"} title={unsureWord()}
    aria-label={play ? t(":word, not sure of this word, play it", { word: word.text }) : t(":word, not sure of this word", { word: word.text })}
    disabled={!play} onClick={(e) => { e.stopPropagation(); play?.(word.start_ms); }}>{word.text}</button>
);

/** Inside a fix an unsure word is no button of its own (the fix is one). `found`: the matches by their number, `current` the one Find is at. */
export function markedLine({ line, found, current, play, fixes = [], openFix = null, onFix }: {
  line: ShownLine;
  found: readonly Place<number>[];
  current: number;
  play?: (ms: number) => void;
  fixes?: readonly Place<TranscriptSuggestion>[];
  openFix?: number | null;
  onFix?: (fix: TranscriptSuggestion) => void;
}): ReactNode {
  const words = (from: number, to: number, inFix: boolean) => piecesOf(line.text, from, to, line.unsure).map((p) => {
    const said = doubted(p.text, p.from, line.checks);
    if (p.mark === undefined) return <Fragment key={p.from}>{said}</Fragment>;
    // A found word can end inside it: then it is two pieces, and a press belongs to the whole word.
    return p.mark && p.text === p.mark.text && !inFix ? unsureButton(p.mark, p.from, play)
      : <span key={p.from} className="el-word el-word--unsure" title={unsureWord()}>{said}</span>;
  });
  const search = (from: number, to: number, inFix: boolean) => piecesOf(line.text, from, to, found).map((p) => (p.mark === undefined
    ? <Fragment key={p.from}>{words(p.from, p.to, inFix)}</Fragment>
    : <mark key={p.from} className={p.mark === current ? "el-find el-find--current" : "el-find"}>{words(p.from, p.to, inFix)}</mark>));
  return piecesOf(line.text, 0, line.text.length, fixes).map((p) => {
    const fix = p.mark;
    if (!fix) return <Fragment key={p.from}>{search(p.from, p.to, false)}</Fragment>;
    return (
      <button key={p.from} type="button" className="el-suggest" aria-expanded={openFix === fix.id}
        title={fix.reason ? t("Suggested: :to (:reason)", { to: fix.to, reason: fix.reason }) : t("Suggested: :to", { to: fix.to })}
        aria-label={t("Suggested fix: :from to :to", { from: p.text, to: fix.to })} onClick={(e) => { e.stopPropagation(); onFix?.(fix); }}>
        {search(p.from, p.to, true)}
      </button>
    );
  });
}
