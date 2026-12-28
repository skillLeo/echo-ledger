// The caption box: the middle of the call window (flag md_window), in three layouts. Two sides: yours and theirs, each
// going its own way. One column: everybody, for a narrow window too. Only the last line: one sentence, big.
// It takes the lines from the line store around it and fills the element it stands in.
import { memo, useEffect, useMemo, useRef, type CSSProperties, type ReactNode } from "react";
import { useCardGoesToo } from "../again";
import { langProps } from "../bidi";
import { useCallState } from "../store/hooks";
import type { Rows } from "../store/paintLine";
import { word, type WindowLang } from "../words";
import "../styles";
import "./captionBox.css";
import { Column, type BoxView } from "./Column";
import { LastLine } from "./LastLine";
import { Told } from "./Told";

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
  /** Only the last line: the user wants to read all of it. The window goes back to its normal layout, and the box opens it at
   *  this line. */
  onWholeLine?: () => void;
}

const rowsOf = (original: boolean, translation: boolean): Rows => (original && translation ? "both" : original ? "spoken" : "yours");

export const CaptionBox = memo(function CaptionBox({ layout, uiLang, myName, letters, digits, original = true, translation = true, split, divider, heads, onWholeLine }: CaptionBoxProps) {
  useCardGoesToo();
  const call = useCallState();
  const rows = rowsOf(original, translation);
  const them = call?.sides.them.name;
  const view = useMemo<BoxView>(
    () => ({ uiLang, myName, call, rows, hearsName: them, smallFirst: layout !== "split" || undefined, localDigits: digits === "local" || undefined }),
    [uiLang, myName, call, rows, them, layout, digits],
  );

  const sizes = `${letters} ${rows} ${uiLang}`;
  /** The line the normal layout begins at, only when the user came from it. */
  const opensAt = useRef<string>(undefined);
  const openWhole = useMemo(() => onWholeLine && ((id: string) => {
    opensAt.current = id;
    onWholeLine();
  }), [onWholeLine]);
  useEffect(() => {
    if (layout !== "focus") opensAt.current = undefined;
  }, [layout]);
  const column = (list: "me" | "them" | "all", label: string) => <Column list={list} label={label} view={view} sizes={sizes} opensAt={opensAt} />;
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
      {layout === "focus" && <LastLine view={view} sizes={sizes} onOpen={openWhole} />}
      <Told view={view} />
    </div>
  );
});
