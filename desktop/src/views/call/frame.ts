// The call window's two parts, drawn by src/madad/frame/. Loaded by their name, so the test of each window's commands
// (tests/window_commands.rs) follows them too.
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

/** The parts. When they cannot be loaded the page shows its plain line. */
export const loadFrame = (): Promise<FrameParts> => import("../../madad/frame");
