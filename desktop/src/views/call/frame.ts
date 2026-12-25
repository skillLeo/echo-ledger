// The call window's two parts, drawn by src/madad/frame/ (index.ts: CallFrame, SmallBar). Until that folder is there the
// windows show a plain line instead, so the core's side of them can be built and tested on its own.
import type { ComponentType } from "react";
import type { CallBarNews } from "../../lib/ipc";

export interface CallFrameProps {
  /** The X: closes the window, never the recording. */
  onClose: () => void;
  /** The square (Windows): as large as the screen allows, and back. A Mac's green button is the system's own. */
  onEnlarge: () => void;
}

export interface SmallBarProps {
  news: CallBarNews;
  /** "Open again". */
  onOpen: () => void;
}

export interface FrameParts {
  CallFrame: ComponentType<CallFrameProps>;
  SmallBar: ComponentType<SmallBarProps>;
}

const found = import.meta.glob<FrameParts>("../../madad/frame/index.{ts,tsx}");

/** The parts, or null while they are not in this build. */
export async function loadFrame(files: Record<string, () => Promise<FrameParts>> = found): Promise<FrameParts | null> {
  const load = Object.values(files)[0];
  return load ? load() : null;
}
