// What stays when the call window is closed during a recording: a small bar that says the recording goes on (or is paused),
// and one button that opens the window again in the same place. Before and after a call the window just closes.
import type { ReactNode } from "react";
import type { ShareLineKind } from "../../lib/ipc";
import { word, type WindowLang, type WordKey } from "../words";
import { menuProps } from "./menuText";
import type { OnlyYou } from "./onlyYou";
import { PRIVACY } from "./privacy";

export interface SmallBarViewProps {
  lang: WindowLang;
  /** "crashed": the big window stopped three times in a minute; the recording goes on. "coming": it is on its way again,
   *  "comingPaused": while the recording is paused. */
  state: "recording" | "paused" | "crashed" | "coming" | "comingPaused";
  privacy: ShareLineKind;
  /** Said in place of "Recording continues", which would not be the whole truth. */
  onlyYou?: OnlyYou;
  onOpen: () => void;
  /** The last line and the open card, under the bar. */
  children?: ReactNode;
}

const SAYS: Record<SmallBarViewProps["state"], WordKey> = { recording: "L.closedT", paused: "window.closedPaused", crashed: "window.crashedOften", coming: "window.crashed", comingPaused: "window.pausedStrip" };

export function SmallBarView({ lang, state, privacy, onlyYou = null, onOpen, children }: SmallBarViewProps) {
  const paused = state === "paused" || state === "comingPaused";
  return (
    <main className="mdw mdf-small" {...menuProps(lang)} data-moment={paused ? "paused" : "live"} data-edge={PRIVACY[privacy].tone}>
      <div className="mdf-small-bar">
        <span className="mdf-dot" aria-hidden="true" />
        <span className="mdf-small-words" role="status">{word((!paused && onlyYou) || SAYS[state], lang)}</span>
        <button type="button" className="mdf-small-open" onClick={onOpen}>{word("L.openAgain", lang)}</button>
      </div>
      {children}
    </main>
  );
}
