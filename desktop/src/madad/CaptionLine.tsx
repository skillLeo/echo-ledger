// One caption sentence as the window paints it: two rows and, under them, at most one small note. It paints what it
// is given (the core's states) and decides nothing; the styles are in captions.css. memo: a line redraws only when its
// own words change, never because another line did.
import { Fragment, memo, type ComponentProps, type CSSProperties, type MouseEvent, type ReactNode } from "react";
import { bidiRuns, langProps, localDigits, rowPieces, type Face } from "./bidi";
import { CaptionIcon } from "./captions/icons";
import { reach } from "./reach";
import { word, type WindowLang } from "./words";

/** How a piece of text looks. The states of docs/MADAD_CONTRACT.md, section 5; without one it is settled and white. */
export type Look = "moving" | "held" | "clear" | "checking" | "ask" | "unsure" | "not_checked";
/** Marks that are not about hearing. */
export type Mark = "diff" | "agreed" | "hint";

export interface Segment {
  text: string;
  look?: Look;
  mark?: Mark;
  /** A name that is on the list of the person or project, and was heard so. Every other name is a word like any other. */
  known?: boolean;
  /** Changed once after Listen again: a soft background for a moment. */
  corrected?: boolean;
  /** Heard better by the second engine when the line settled: one soft step, no more. */
  soft?: boolean;
  /** Stands in the text, so every place behind it is right, but is not drawn: the full stop behind "4:15 or 4:50?". */
  unseen?: boolean;
}

export interface Row {
  lang: string;
  segments: Segment[];
  /** Only the end of what was said has room: "…" stands before it. */
  isEnd?: boolean;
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
  /** The translation that stood here before a better one said something else. It stays until our user puts it away. */
  was?: Row;
  /** The window's language, for the note's words. */
  uiLang: WindowLang;
  /** Yours only: "{name} hears:" before the small row of the newest line. */
  hearsName?: string;
  /** The small row stands above on both sides: everybody in one column. */
  smallFirst?: boolean;
  /** ٠-٩ in Arabic rows and ۰-۹ in Urdu ones. */
  localDigits?: boolean;
  /** A long line that has to fit: its big letters, as a share of their size. */
  letters?: number;
}

/** The looks with the red wave: only they need to know how deep the letters are. */
const WAVY: ReadonlySet<Look | undefined> = new Set<Look>(["checking", "ask", "unsure"]);

/** A picture (👍) with everything that joins it to the next one. By its places and not by \p{RGI_Emoji}: getting that ready takes WebKit 20 ms. */
const PICTURE = /([\u2600-\u27BF\u2B1B-\u2B55\u{1F000}-\u{1FAFF}][\u2190-\u21FF\u2600-\u27BF\u2B1B-\u2B55\u{1F000}-\u{1FAFF}\uFE0F\u200D\u20E3\u{E0020}-\u{E007F}]*)/u;
/** In a row that is read from the right a picture stands in a piece of its own. In one piece with the letters, WebKit gets ready for it
 *  once for every size, language and weight, and the window stands still for that. */
const apart = (text: string, rtl: boolean): ReactNode => (rtl && PICTURE.test(text) ? text.split(PICTURE).map((part, i) => (i % 2 ? <span key={i}>{part}</span> : part)) : text);

/** Some words with one look. `inside`: they stand in a <bdi> already. */
function Worn({ text, wears: s, rtl, face, inside }: { text: string; wears: Segment; rtl: boolean; face: Face; inside?: boolean }) {
  const runs = inside ? [{ text, isolate: false }] : bidiRuns(text, rtl);
  const words = runs.map((r, j) => (r.isolate ? <bdi key={j}>{r.text}</bdi> : <Fragment key={j}>{apart(r.text, rtl)}</Fragment>));
  if (s.unseen) return <span hidden>{text}</span>;
  if (!s.look && !s.mark && !s.known && !s.corrected && !s.soft) return <span>{words}</span>;
  const deep = WAVY.has(s.look) || s.known ? reach(text, face) : 0;
  const look = { className: "mdw-w", "data-look": s.look, "data-mark": s.mark, "data-known": s.known ? "" : undefined, "data-corrected": s.corrected ? "" : undefined, "data-soft": s.soft ? "" : undefined, style: deep ? ({ "--mdw-reach": deep } as CSSProperties) : undefined };
  // One number or one name carries its look itself: WebKit draws a box around a <bdi> in two pieces.
  if (runs.length === 1 && runs[0].isolate && s.mark !== "agreed") return <bdi {...look}>{runs[0].text}</bdi>;
  return (
    <span {...look}>
      {s.mark === "agreed" && <CaptionIcon name="agreed" className="mdw-tick" />}
      {words}
    </span>
  );
}

function Words({ row, local }: { row: Row; local?: boolean }) {
  const { dir, "data-face": face } = langProps(row.lang);
  const rtl = dir === "rtl";
  const texts = row.segments.map(({ text }) => (local ? localDigits(text, face) : text));
  const words = rowPieces(texts, rtl).map(({ isolate, pieces }, i) => {
    const words = pieces.map(({ text, of }, j) => <Worn key={j} text={text} wears={row.segments[of]} rtl={rtl} face={face} inside={isolate} />);
    return isolate ? <bdi key={i}>{words}</bdi> : <Fragment key={i}>{words}</Fragment>;
  });
  return <>{row.isEnd && <span className="mdw-cut" aria-hidden="true">…</span>}{words}</>;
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
      return { tone: "clear", sign: <CaptionIcon name="check" />, words: said(note.value === undefined ? word("line.clear", lang) : word("line.clearNow", lang, { value: note.value })) };
    case "ask":
      return {
        tone: "ask",
        sign: <CaptionIcon name="ask" />,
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

/** "Corrected", and all that stood there before. No doubt and no question, so nothing of it is red: the words above it are the better
 *  ones. It has a row of its own under the line, on older lines too, and never goes by itself. */
function WasRow({ was, lang, local, onSeen }: { was: Row; lang: WindowLang; local?: boolean; onSeen?: () => void }) {
  return (
    <div className="mdw-was" {...langProps(lang)}>
      <b className="mdw-was-sign"><CaptionIcon name="changed" />{word("line.changed", lang)}</b>
      <span className="mdw-was-words">
        {word("line.before", lang)} <bdi {...langProps(was.lang)}><Words row={was} local={local} /></bdi>
      </span>
      {onSeen && <button type="button" className="mdw-was-seen" aria-label={`${word("line.changedSeen", lang)}: ${word("line.changed", lang)}`} onClick={onSeen}>{word("line.changedSeen", lang)}</button>}
    </div>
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
  // Its name comes with the first word of the translation: alone it stood over one's own words, as if those were what they hear. The
  // row has its height before, so nothing moves.
  const isThere = row.segments.some(({ text, unseen }) => !unseen && text.trim());
  return (
    <p className="mdw-small" {...langProps(line.uiLang)} data-words={langProps(row.lang)["data-face"]}>
      {isThere && (
        <span className="mdw-hears">
          <Words row={{ lang: line.uiLang, segments: [{ text: hears }] }} />{" "}
        </span>
      )}
      <bdi {...langProps(row.lang)}>
        <Words row={row} local={line.localDigits} />
      </bdi>
    </p>
  );
}

function BigRow({ row, local, letters }: { row: Row; local?: boolean; letters?: number }) {
  return (
    <p className="mdw-big" {...langProps(row.lang)} style={letters ? ({ "--mdw-letters": letters } as CSSProperties) : undefined}>
      <Words row={row} local={local} />
    </p>
  );
}

interface CaptionLineProps extends Pick<ComponentProps<"div">, "ref" | "onPointerEnter" | "onPointerLeave"> {
  line: PaintedLine;
  /** Who said it, above the small row: where the sides do not stand apart. */
  who?: ReactNode;
  /** In the note's place while there is no note: the button that asks for the line again. */
  under?: ReactNode;
  /** Our user has seen what stood here before. */
  onSeen?: () => void;
  /** A click opens the whole line. Marking its words does not, and what stands under it has its own work. */
  onOpen?: () => void;
}

export const CaptionLine = memo(function CaptionLine({ line, who, under, onSeen, onOpen, ...onTheLine }: CaptionLineProps) {
  const cls = `mdw-line mdw-line--${line.side}${line.old ? " mdw-line--old" : ""}`;
  const smallFirst = line.side === "them" || line.smallFirst;
  const small = <SmallRow line={line} />;
  const big = <BigRow row={line.big} local={line.localDigits} letters={line.letters} />;
  const open = ({ target }: MouseEvent) => !(target as Element).closest("button") && window.getSelection()?.isCollapsed !== false && onOpen?.();
  return (
    <div {...onTheLine} className={cls} data-opens={onOpen && ""} data-ptr={onOpen && "click"} onClick={onOpen && open} data-big-dir={langProps(line.big.lang).dir} data-gone={line.gone ? "" : undefined} aria-hidden={line.gone || undefined}>
      {who ? <div className="mdw-top">{who}{small}</div> : smallFirst ? small : big}
      {who || smallFirst ? big : small}
      {line.was && !line.gone && <WasRow was={line.was} lang={line.uiLang} local={line.localDigits} onSeen={onSeen} />}
      {line.note && !line.gone && <NoteLine note={line.note} lang={line.uiLang} local={line.localDigits} />}
      {under}
    </div>
  );
});
