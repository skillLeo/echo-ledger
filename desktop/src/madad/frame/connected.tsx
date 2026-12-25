// The two parts as the call window's pages load them (views/call/frame.ts). The page gives the window's own buttons; all that
// is about the call comes from the core. What the core has not said is not shown as known: a window whose hiding nobody
// checked is never called private, and a button whose work is not connected says why.
import { useLanguage } from "../../i18n";
import { AdjustPanel, useCallTheme, useChoices } from "../adjust";
import type { WindowLang } from "../words";
import { FrameView, type FrameAction } from "./FrameView";
import { SmallBarView } from "./SmallBarView";
import { useCallCore } from "./useCallCore";
import { useCallZoom } from "./useCallZoom";

export interface CallFrameProps {
  /** The X closes the window, never the recording: during a call the small bar stays. */
  onClose: () => void;
  /** Windows' middle button: as large as the screen allows, and back. */
  onEnlarge: () => void;
}

export interface SmallBarProps {
  news: { paused: boolean; why: "closed" | "failed" };
  onOpen: () => void;
}

/** What is connected so far. Everything else is grey and says so. */
const WORKS: readonly FrameAction[] = ["adjust", "small_bar", "bigger", "whole_window", "close"];

/** A Mac has the system's own three buttons above the page. */
const drawsButtons = () => document.documentElement.dataset.platform !== "macos";

export function CallFrame({ onClose, onEnlarge }: CallFrameProps) {
  const lang: WindowLang = useLanguage();
  const [choices, change] = useChoices();
  useCallTheme(choices.theme);
  useCallZoom();
  const core = useCallCore();
  const { facts } = core;
  const act = (action: FrameAction) => {
    if (action === "close" || action === "small_bar") onClose();
    if (action === "bigger") onEnlarge();
    if (action === "whole_window") core.bigWindow();
  };
  return (
    <FrameView lang={lang} moment="before" time={{ ms: 0, running: false }} assistant="EchoLedger" file={null} them="" privacy={facts?.line ?? "not_checked"} sideView={facts?.side ?? null} layout={choices.layout} onLayout={(layout) => change({ layout })}
      onAction={act} works={WORKS} captionsOn={false} ownButtons={drawsButtons()} panel={() => null} panelShown={choices.panel}
      adjust={(as) => <AdjustPanel {...as} lang={lang} captionLang={lang} choices={choices} onChange={change} onSideView={facts && core.sideView}
        hidden={facts && { on: !facts.shown, set: core.hide }} onTop={facts && { on: facts.onTop, set: core.keepOnTop }} />}>
      {null}
    </FrameView>
  );
}

export function SmallBar({ news, onOpen }: SmallBarProps) {
  const lang: WindowLang = useLanguage();
  const { facts } = useCallCore();
  const [{ theme }] = useChoices();
  useCallTheme(theme);
  // Paused goes first: "Recording continues" would not be true.
  return <SmallBarView lang={lang} state={news.paused ? "paused" : news.why === "failed" ? "crashed" : "recording"} privacy={facts?.line ?? "not_checked"} onOpen={onOpen} />;
}
