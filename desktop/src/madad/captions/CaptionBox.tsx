// The caption box: the middle of the call window (flag md_window), in three layouts. Two sides: yours and theirs, each
// going its own way. One column: everybody, for a narrow window too. Only the last line: one sentence, big.
// It takes the lines from the line store around it and fills the element it stands in.
import { memo, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState, type CSSProperties, type ReactNode } from "react";
import { CaptionLine } from "../CaptionLine";
import { langProps } from "../bidi";
import { useCallState, useLineIds } from "../store/hooks";
import type { Rows } from "../store/paintLine";
import { word, type WindowLang } from "../words";
import "../styles";
import "./captionBox.css";
import { Column, usePainted, type BoxView, type Tell } from "./Column";
import { Face, nameOf } from "./people";
import { stayPut, type StayPut } from "./stayPut";

export interface CaptionBoxProps {
  layout: "split" | "column" | "focus";
  /** The window's language. */
  uiLang: WindowLang;
  /** Our user's name, for the letter in the round picture. The messages of a call do not carry it. */
  myName?: string;
  /** The size of the newest line in px, 22 to 44. Nothing until the user picks one: 30, and 26 for Urdu. */
  letters?: number | null;
  /** `local`: ٠-٩ in Arabic rows, ۰-۹ in Urdu ones. */
  digits?: "latin" | "local";
  /** The row with the words that were said, and the one with the translation. With one of them only that one is big. */
  original?: boolean;
  translation?: boolean;
  /** Two sides: your share of the width, 0 to 1. */
  split?: number;
  /** Two sides: what stands on the line between them, to move it. */
  divider?: ReactNode;
  /** Two sides: what stands above the lines of each and does not move with them. */
  heads?: { me?: ReactNode; them?: ReactNode };
}

const rowsOf = (original: boolean, translation: boolean): Rows => (original && translation ? "both" : original ? "spoken" : "yours");
/** Sentences that a screen reader may still be reading. */
const TOLD = 4;

interface LastLineProps {
  view: BoxView;
  sizes: string;
  tell: Tell;
}

/** Lines that are looked at for the first words of their big row. */
const LATEST = 3;

/** Only the last line that has something to read: while the translation of a new one is not there yet, the one before it
 *  stays. */
function LastLine({ view, sizes, tell }: LastLineProps) {
  const ids = useLineIds("all").slice(-LATEST);
  const [readable, setReadable] = useState<readonly string[]>([]);
  const shown = [...ids].reverse().find((id) => readable.includes(id)) ?? ids[ids.length - 1];
  const now = useRef<readonly string[]>([]);
  const [stay] = useState(() => stayPut({ ids: () => now.current, setHeight: () => {}, forgetHeights: () => {} }, () => {}));
  const box = useRef<HTMLDivElement>(null);
  const page = useRef<HTMLDivElement>(null);
  useLayoutEffect(() => stay.attach(box.current!, page.current!), [stay]);
  useLayoutEffect(() => {
    now.current = shown ? [shown] : [];
    stay.holds({ start: 0, ids: now.current, above: 0, below: 0 });
  }, [stay, shown]);
  useLayoutEffect(() => stay.resized(), [stay, sizes]);
  const hasWords = useCallback((id: string) => setReadable((before) => [...before.slice(1 - LATEST), id]), []);
  return (
    <div className="mdb-column" data-list="all">
      <div ref={box} className="mdb-box mdb-box--last">
        <div className="mdb-page">
          <div ref={page} className="mdb-last">
            {ids.map((id) => <BigLine key={id} id={id} isShown={id === shown} view={view} stay={stay} tell={tell} hasWords={hasWords} />)}
          </div>
        </div>
      </div>
    </div>
  );
}

function BigLine({ id, isShown, view, stay, tell, hasWords }: { id: string; isShown: boolean; view: BoxView; stay: StayPut; tell: Tell; hasWords: (id: string) => void }) {
  const { line, painted, ...pointing } = usePainted(id, view, false, tell);
  const isReadable = painted !== undefined && !painted.gone && painted.big.segments.length > 0;
  useEffect(() => {
    if (isReadable) hasWords(id);
  }, [id, isReadable, hasWords]);
  const el = useRef<HTMLDivElement>(null);
  useLayoutEffect(() => {
    if (isShown && painted) stay.drawn(id, el.current, true);
    return () => stay.drawn(id, null);
  }, [stay, id, isShown, painted]);
  const { name, letter } = nameOf(line?.record, view.call, view.uiLang, view.myName);
  const dir = painted && langProps(painted.big.lang).dir;
  const who = useMemo(() => <div className="mdb-who" dir={dir}><Face letter={letter} />{name && <bdi>{name}</bdi>}</div>, [name, letter, dir]);
  return isShown && painted ? <CaptionLine ref={el} line={painted} who={who} {...pointing} /> : null;
}

export const CaptionBox = memo(function CaptionBox({ layout, uiLang, myName, letters, digits, original = true, translation = true, split, divider, heads }: CaptionBoxProps) {
  const call = useCallState();
  const rows = rowsOf(original, translation);
  const them = call?.sides.them.name;
  const view = useMemo<BoxView>(
    () => ({ uiLang, myName, call, rows, hearsName: them, smallFirst: layout !== "split" || undefined, localDigits: digits === "local" || undefined }),
    [uiLang, myName, call, rows, them, layout, digits],
  );

  const told = useRef<HTMLDivElement>(null);
  const tell = useCallback<Tell>((line) => {
    const p = document.createElement("p");
    const { lang, dir } = langProps(line.big.lang);
    Object.assign(p, { lang, dir, textContent: line.big.segments.map(({ text }) => text).join("") });
    told.current?.append(p);
    while (told.current && told.current.children.length > TOLD) told.current.firstElementChild!.remove();
  }, []);

  const sizes = `${letters} ${rows} ${uiLang}`;
  const column = (list: "me" | "them" | "all", label: string) => <Column list={list} label={label} view={view} sizes={sizes} tell={tell} />;
  const you = word("L.you", uiLang);
  return (
    <div className="mdw mdb" {...langProps(uiLang)} data-layout={layout} style={{ "--mdw-size": letters ? `${letters}px` : undefined, "--mdb-split": split } as CSSProperties}>
      {layout === "split" && (
        <>
          <section className="mdb-side mdb-side--me">
            {heads?.me}
            {column("me", you)}
          </section>
          <div className="mdb-edge">{divider}</div>
          <section className="mdb-side mdb-side--them">
            {heads?.them}
            {column("them", them ?? word("bar.3", uiLang))}
          </section>
        </>
      )}
      {layout === "column" && column("all", word("bar.3", uiLang))}
      {layout === "focus" && <LastLine view={view} sizes={sizes} tell={tell} />}
      <div ref={told} className="mdb-told" role="log" />
    </div>
  );
});
