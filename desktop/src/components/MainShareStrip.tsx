// The main window's own screen-share toggle (CA-A4: in the title row, top right, next to the avatar) and its line (at the
// window's foot). Said while it matters: during a call, a recording or the Assistant (the window is private by default
// then), or while it is private or the person's own choice holds; otherwise the main window is an ordinary window and
// says nothing. While it is said the whole window has a frame: dashed while private, solid while visible. Only with
// `ca_privacy_v2` (the core offers the main window's toggle then).
import { useEffect } from "react";
import type { WindowShareView } from "../lib/ipc";
import { ShareLine, ShareToggle, frameOf, useShareToggle } from "./ShareVisibility";

/** Whether the main window says its screen-share state now (pure). */
export function mainShareSaid(view: Pick<WindowShareView, "toggle" | "inCall" | "shown" | "chosen"> | null): boolean {
  return !!view && view.toggle && (view.inCall || !view.shown || view.chosen);
}

/** The toggle, for the title row. Always there with `ca_privacy_v2`, so the person can make the window private any time.
 * Never part of the row's drag region (Tauri's data-tauri-drag-region="false" for it and its problem line): a press on
 * it, its lock or its word is a press on the switch on a Mac and on Windows, whatever the row around it drags. `whole`
 * (the new design's title row): the whole words, and a quiet colour while the window is an ordinary one. */
export function MainShareToggle({ whole = false }: { whole?: boolean }) {
  const { view, toggle, problem } = useShareToggle(null);
  if (!view || !view.toggle) return null;
  return (
    <span className={`main-share-toggle${whole ? " main-share-toggle--whole" : ""}`} data-said={mainShareSaid(view) || undefined} data-tauri-drag-region="false" data-testid="main-share-toggle-box">
      <ShareToggle view={view} onToggle={toggle} whole={whole} testId="main-share-toggle" />
      {problem && <span className="privacy-line warning" role="alert">{problem}</span>}
    </span>
  );
}

/** The line at the window's foot, and the frame round the window. */
export function MainShareLine() {
  const { view } = useShareToggle(null);
  const said = mainShareSaid(view);
  const frame = said ? frameOf(view) : null;
  useEffect(() => {
    const root = document.documentElement;
    if (frame) root.dataset.shareFrame = frame;
    else delete root.dataset.shareFrame;
    return () => {
      delete root.dataset.shareFrame;
    };
  }, [frame]);
  if (!view || !said) return null;
  return <div className="main-share" data-testid="main-share"><ShareLine view={view} /></div>;
}
