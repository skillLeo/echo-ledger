// One caption sentence as the window paints it: two rows and, under them, at most one small note. It paints what it
// is given (the core's states) and decides nothing; the styles are in captions.css. memo: a line redraws only when its
// own words change, never because another line did.
import { Fragment, memo, type ComponentProps, type ReactNode } from "react";
import { bidiRuns, langProps, localDigits, rowPieces } from "./bidi";
import { word, type WindowLang } from "./words";

/** How a piece of text looks. The states of docs/MADAD_CONTRACT.md, section 5; without one it is settled and white. */
export type Look = "moving" | "held" | "clear" | "checking" | "ask" | "unsure" | "not_checked";
/** Marks that are not about hearing. */
export type Mark = "diff" | "agreed" | "hint";

export interface Segment {
  text: string;
  look?: Look;
  mark?: Mark;
  /** Changed once after Listen again: a soft background for a moment. */
  corrected?: boolean;
  /** Heard better by the second engine when the line settled: one soft step, no more. */
  soft?: boolean;
}

export interface Row {
  lang: string;
  segments: Segment[];
}

export type Note =
  | { kind: "listening" }
  | { kind: "clear"; value?: string }
  | { kind: "ask"; question: string }
  /** An unsure word you point at. */
  | { kind: "notHeard" }
  /** Only one engine heard a price that sounds like another one. */
  | { kind: "notChecked" }
  /** The translation still says another value; `value` is what was said, when it is one short thing. */
  | { kind: "translation"; value?: string };

export interface PaintedLine {
  side: "them" | "me";
  /** Older lines are smaller and dimmer. */
  old?: boolean;
  /** Taken back: nothing is seen, but its place stays, so no other line moves. */
  gone?: boolean;
  /** Their words (theirs) or what they hear (yours): small and grey. Without words its place stays empty. */
  small?: Row;
  /** Your language (theirs) or your own words (yours): big. */
  big: Row;
  note?: Note;
  /** The window's language, for the note's words. */
  uiLang: WindowLang;
  /** Yours only: "{name} hears:" before the small row of the newest line. */
  hearsName?: string;
  /** The small row stands above on both sides: everybody in one column. */
  smallFirst?: boolean;
  /** ٠-٩ in Arabic rows and ۰-۹ in Urdu ones. */
  localDigits?: boolean;
}

const ICON_CHECK = "M5 12.500l4.500 4.500L19 7.500";
const ICON_AGREED = "M2.500 12.500 7 17l8.500-8.500M12.500 16l1 1L22 8.500";
const ICON_ASK = "M4 5.500h16v11h-9L6.500 20v-3.500H4zM8 11h8";

/** Some words with one look. `inside`: they stand in a <bdi> already. */
function Worn({ text, wears: s, rtl, inside }: { text: string; wears: Segment; rtl: boolean; inside?: boolean }) {
  const runs = inside ? [{ text, isolate: false }] : bidiRuns(text, rtl);
  const words = runs.map((r, j) => (r.isolate ? <bdi key={j}>{r.text}</bdi> : r.text));
  if (!s.look && !s.mark && !s.corrected && !s.soft) return <span>{words}</span>;
  const look = { className: "mdw-w", "data-look": s.look, "data-mark": s.mark, "data-corrected": s.corrected ? "" : undefined, "data-soft": s.soft ? "" : undefined };
  // One number or one name carries its look itself: WebKit draws a box around a <bdi> in two pieces.
  if (runs.length === 1 && runs[0].isolate && s.mark !== "agreed") return <bdi {...look}>{runs[0].text}</bdi>;
  return (
    <span {...look}>
      {s.mark === "agreed" && (
        <svg className="mdw-tick" viewBox="0 0 24 24" aria-hidden="true">
          <path d={ICON_AGREED} />
        </svg>
      )}
      {words}
    </span>
  );
}

function Words({ row, local }: { row: Row; local?: boolean }) {
  const { dir, "data-face": face } = langProps(row.lang);
  const rtl = dir === "rtl";
  const texts = row.segments.map(({ text }) => (local ? localDigits(text, face) : text));
  return rowPieces(texts, rtl).map(({ isolate, pieces }, i) => {
    const words = pieces.map(({ text, of }, j) => <Worn key={j} text={text} wears={row.segments[of]} rtl={rtl} inside={isolate} />);
    return isolate ? <bdi key={i}>{words}</bdi> : <Fragment key={i}>{words}</Fragment>;
  });
}

function Icon({ d }: { d: string }) {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <path d={d} />
    </svg>
  );
}

/** The class of the note's colour, its small picture, and its words. */
function noteParts(note: Note, lang: WindowLang, local?: boolean): { tone: string; sign?: ReactNode; words: ReactNode } {
  const said = (text: string) => <Words row={{ lang, segments: [{ text }] }} local={local} />;
  switch (note.kind) {
    case "listening":
      return {
        tone: "doubt",
        sign: (
          <span className="mdw-dots" aria-hidden="true">
            <i />
            <i />
            <i />
          </span>
        ),
        words: word("line.listening", lang),
      };
    case "notHeard":
      return { tone: "doubt", words: word("line.notHeard", lang) };
    case "notChecked":
      return { tone: "quiet", words: word("line.notChecked", lang) };
    case "translation":
      return { tone: "doubt", words: said(note.value === undefined ? word("line.translationUnsure", lang) : word("line.translationDoubt", lang, { value: note.value })) };
    case "clear":
      return { tone: "clear", sign: <Icon d={ICON_CHECK} />, words: said(note.value === undefined ? word("line.clear", lang) : word("line.clearNow", lang, { value: note.value })) };
    case "ask":
      return {
        tone: "ask",
        sign: <Icon d={ICON_ASK} />,
        words: (
          <>
            <b>{word("line.ask", lang)}</b> <bdi className="mdw-ask-q">{said(note.question)}</bdi>
          </>
        ),
      };
  }
}

/** The note has its own place under the line (captions.css), so it comes and goes without moving a word. */
function NoteLine({ note, lang, local }: { note: Note; lang: WindowLang; local?: boolean }) {
  const { tone, sign, words } = noteParts(note, lang, local);
  return (
    <span className={`mdw-note mdw-note--${tone}`} {...langProps(lang)} role="status">
      {sign}
      <span className="mdw-note-words">{words}</span>
    </span>
  );
}

function SmallRow({ line }: { line: PaintedLine }) {
  const row = line.small;
  if (!row) return null;
  const hears = line.side === "me" && !line.old && line.hearsName ? word("L.hears", line.uiLang, { name: line.hearsName }) : null;
  // The row keeps its own language's direction, so English punctuation stays where it belongs under Arabic; it only
  // lines up with the big row (captions.css, data-big-dir). With "{name} hears:" first, the row is in the window's
  // language and the words they hear are isolated.
  if (!hears) {
    return (
      <p className="mdw-small" {...langProps(row.lang)}>
        <Words row={row} local={line.localDigits} />
      </p>
    );
  }
  return (
    <p className="mdw-small" {...langProps(line.uiLang)}>
      <span className="mdw-hears">
        <Words row={{ lang: line.uiLang, segments: [{ text: hears }] }} />{" "}
      </span>
      <bdi {...langProps(row.lang)}>
        <Words row={row} local={line.localDigits} />
      </bdi>
    </p>
  );
}

function BigRow({ row, local }: { row: Row; local?: boolean }) {
  return (
    <p className="mdw-big" {...langProps(row.lang)}>
      <Words row={row} local={local} />
    </p>
  );
}

interface CaptionLineProps extends Pick<ComponentProps<"div">, "ref" | "onPointerEnter" | "onPointerLeave"> {
  line: PaintedLine;
  /** Who said it, above the small row: where the sides do not stand apart. */
  who?: ReactNode;
}

export const CaptionLine = memo(function CaptionLine({ line, who, ...onTheLine }: CaptionLineProps) {
  const cls = `mdw-line mdw-line--${line.side}${line.old ? " mdw-line--old" : ""}`;
  const smallFirst = line.side === "them" || line.smallFirst;
  const small = <SmallRow line={line} />;
  const big = <BigRow row={line.big} local={line.localDigits} />;
  return (
    <div {...onTheLine} className={cls} data-big-dir={langProps(line.big.lang).dir} data-gone={line.gone ? "" : undefined} aria-hidden={line.gone || undefined}>
      {who ? <div className="mdw-top">{who}{small}</div> : smallFirst ? small : big}
      {who || smallFirst ? big : small}
      {line.note && !line.gone && <NoteLine note={line.note} lang={line.uiLang} local={line.localDigits} />}
    </div>
  );
});
