// The middle of the page: the caption box with the heads above the two sides and the line between them, as in the window.
import { useCallback, useEffect, useState } from "react";
import { DragLine, type CallChoices } from "../adjust";
import { CaptionBox } from "../captions/CaptionBox";
// Not from "../frame": its index also brings the desktop's commands, and this page only reads (onlyReads.test.ts).
import { SideHead } from "../frame/SideHead";
import "../frame/frame.css";
import { useCallState, useTalking } from "../store/hooks";
import { word, type WindowLang } from "../words";

export interface LinesProps {
  lang: WindowLang;
  them: string;
  /** Everything stands in one column: no room for two sides. */
  stacked: boolean;
  choices: CallChoices;
  onChange: (change: Partial<CallChoices>) => void;
}

const Head = ({ lang, side, name }: { lang: WindowLang; side: "me" | "them"; name: string }) => <SideHead lang={lang} side={side} name={name} speaks={useCallState()?.sides[side].lang} talking={useTalking(side)} />;

export function Lines({ lang, them, stacked, choices, onChange }: LinesProps) {
  // While it is dragged only this page moves; it is kept when it is let go.
  const [split, setSplit] = useState(choices.split);
  useEffect(() => setSplit(choices.split), [choices.split]);
  /** From only the last line to all of it. */
  const openAll = useCallback(() => onChange({ layout: "split" }), [onChange]);
  const { layout, letters, digits, original, translation } = choices;
  return (
    <CaptionBox layout={stacked && layout === "split" ? "column" : layout} uiLang={lang} letters={letters} digits={digits} original={original} translation={translation} split={split} onWholeLine={openAll}
      divider={<DragLine label={word("adjust.line", lang)} split={split} onMove={setSplit} onLetGo={(next) => onChange({ split: next })} />}
      heads={{ me: <Head lang={lang} side="me" name={word("L.you", lang)} />, them: <Head lang={lang} side="them" name={them} /> }} />
  );
}
