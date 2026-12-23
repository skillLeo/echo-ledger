// The frame both in-call windows have small by default (flag ui_compact_floating, RD-1): the toolbar tab above, right-
// aligned to the body, and the body at (24, 32) in the window the core sizes ((body + 48) x (32 + body + 40)). The core
// keeps the size and the place (overlay/floating.rs); the frame asks for a size, hears it back, tells the core where
// the tab is, and draws the private edge only when the core confirms the window is out of screen shares. Its corners
// resize it; a press on the tab (or on the body, where nothing scrolls) drags it.
import { useMemo, useRef, type PointerEvent, type ReactNode } from "react";
import type { ResizeEdge, WindowShareView } from "../../lib/ipc";
import { dragsFromHeader } from "../../lib/floatingDrag";
import { CORNERS, ResizeHandles } from "../../components/ResizeHandles";
import { FloatingBody, FloatingTab } from "./FloatingTab";
import { coreFloating, useTabRect } from "./coreBridge";
import { useFloatingFrame } from "./useFloatingFrame";
import type { FloatSize } from "./compactFloating";
import "./captions.css";

export interface CompactFrameProps {
  /** The window's name in its tab ("Captions", "Assistant"). */
  name: string;
  className: string;
  /** On screen now (not hidden, idle or concealed): only then do its parts take clicks. */
  shown: boolean;
  share: WindowShareView | null;
  onShare: () => void;
  keys?: Partial<Record<FloatSize, string>>;
  platform: string;
  onDrag: () => void;
  onResize: (edge: ResizeEdge) => void;
  /** The window's text is Urdu (captions grow for Nastaliq at S and M). */
  urdu?: boolean;
  /** Something new to read: a dimmed window comes back. */
  wake?: unknown;
  /** A press on the body drags the window too, at these sizes (where the body doesn't scroll). */
  dragsAt?: readonly (FloatSize | null)[];
  children: (size: FloatSize | null, share: { unconfirmed: boolean }) => ReactNode;
}

export function CompactFrame({ name, className, shown, share, onShare, keys, platform, onDrag, onResize, urdu = false, wake, dragsAt = [], children }: CompactFrameProps) {
  const bridge = useMemo(() => coreFloating(urdu), []); // eslint-disable-line react-hooks/exhaustive-deps
  const frame = useFloatingFrame(bridge, { urdu, wake });
  const tabRef = useRef<HTMLDivElement>(null);
  useTabRect(tabRef, shown);
  const grab = (e: PointerEvent) => {
    if (dragsFromHeader(e.target, e.button)) onDrag();
  };
  // The dashed edge only when the core says the window is out of screen shares; meant to be private but not (yet)
  // confirmed, or failed, the window says so in words (its share line).
  const confirmed = share?.line === "private";
  const unconfirmed = !!share && !share.shown && !confirmed;
  return (
    <div className={`el-fwin ${className}`} data-size={frame.size ?? "custom"} data-urdu={urdu} data-shown={shown} {...frame.focusProps}>
      <div className="el-fwin__tab" ref={tabRef}>
        <FloatingTab name={name} size={frame.size} onSize={frame.setSize} shown={frame.shown && shown} share={share} onShare={onShare}
          keys={keys} platform={platform} onGrab={grab} />
      </div>
      <div className="el-fwin__body" data-hit={shown || undefined} onPointerDown={dragsAt.includes(frame.size) ? grab : undefined}>
        <FloatingBody size={frame.size} onSize={frame.setSize} private={confirmed} dimmed={frame.dimmed}>
          {children(frame.size, { unconfirmed })}
        </FloatingBody>
        {shown && <ResizeHandles onResize={onResize} edges={CORNERS} />}
      </div>
    </div>
  );
}
