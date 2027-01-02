// The in-call windows' frame (flag ui_compact_floating): the toolbar tab above each window (its name, S, M and L, and
// the privacy lock) and the window's body. The tab shows while the pointer is over the window or the keyboard is in
// it, and never changes the window's size by itself: only a click on S, M or L, or a double-click on the body, asks
// for a new size. The body dims after a while without the pointer (useIdleDim) and is dashed green while private.
import type { MouseEvent, PointerEvent, ReactNode } from "react";
import { prettyShortcut } from "../../lib/format";
import { ShareToggle } from "../../components/ShareVisibility";
import type { WindowShareView } from "../../lib/ipc";
import { t } from "../../i18n";
import { FLOAT_SIZES, toggledSize, type FloatSize } from "./compactFloating";
import "./floating.css";

/** What each size is called to a screen reader and in its tip (the button itself shows S, M or L). */
export const SIZE_NAMES: Readonly<Record<FloatSize, string>> = { S: "Small", M: "Medium", L: "Large" };

export type FloatingTabProps = {
  /** The window's name: "Captions", "Assistant". */
  name: string;
  /** The size now; null after a corner was dragged (none of the three is chosen). */
  size: FloatSize | null;
  onSize: (size: FloatSize) => void;
  /** Shown while the pointer is over the window or the keyboard is in it. */
  shown: boolean;
  /** The window's own screen-share state and its lock; none while the privacy feature is off. */
  share?: WindowShareView | null;
  onShare?: () => void;
  /** The call-only shortcuts for S, M and L as the person has them (accelerators), for the buttons' tips. */
  keys?: Partial<Record<FloatSize, string>>;
  platform?: string;
  /** A press on the tab outside its buttons: the window is dragged from there. */
  onGrab?: (e: PointerEvent<HTMLDivElement>) => void;
};

export function FloatingTab({ name, size, onSize, shown, share, onShare, keys, platform = "macos", onGrab }: FloatingTabProps) {
  // Its parts take clicks only while it shows: hidden, the window lets them through to the app below.
  const hit = shown || undefined;
  return (
    <div className="el-ftab" data-ptr={onGrab && "grab"} role="toolbar" aria-label={name} data-shown={shown} data-hit={onGrab ? hit : undefined} data-testid="floating-tab" onPointerDown={onGrab}>
      <span className="el-ftab__name">{name}</span>
      <div className="el-ftab__sizes" role="group" aria-label={t("Window size")}>
        {FLOAT_SIZES.map((s) => {
          const word = t(SIZE_NAMES[s]);
          const shortcut = keys?.[s];
          return (
            <button key={s} type="button" className="el-ftab__size" data-hit={hit} aria-pressed={size === s} aria-label={word}
              title={shortcut ? `${word} · ${prettyShortcut(shortcut, platform)}` : word} onClick={() => size !== s && onSize(s)}>
              <span aria-hidden="true">{s}</span>
            </button>
          );
        })}
      </div>
      {share && onShare && <ShareToggle view={share} onToggle={onShare} compact testId="floating-tab-share" hit={shown} />}
    </div>
  );
}

export type FloatingBodyProps = {
  children: ReactNode;
  size: FloatSize | null;
  onSize: (size: FloatSize) => void;
  /** Private: hidden from screen shares, drawn with a dashed green edge; visible: a solid edge. */
  private?: boolean;
  dimmed?: boolean;
  /** Reduce Transparency (from the core on a Mac, the media query elsewhere): a solid surface. */
  solid?: boolean;
  className?: string;
};

/** What a double-click belongs to rather than the window: a control, a field, or words being selected. */
const OWN_DOUBLE_CLICK = "button, a, input, textarea, select, [role='button'], [contenteditable='true'], [data-hit]";

/**
 * The window's body: a double-click on it switches between S and M (from L or a dragged size, back to S), unless it
 * was on one of its controls or picked words.
 */
export function FloatingBody({ children, size, onSize, private: hidden = false, dimmed = false, solid = false, className = "" }: FloatingBodyProps) {
  const doubleClick = (e: MouseEvent<HTMLDivElement>) => {
    // Only what is inside the body counts: the window around it may be a hit region itself.
    const own = e.target instanceof Element ? e.target.closest(OWN_DOUBLE_CLICK) : null;
    if (own && own !== e.currentTarget && e.currentTarget.contains(own)) return;
    if (!(window.getSelection()?.isCollapsed ?? true)) return;
    onSize(toggledSize(size));
  };
  return (
    <div className={`el-fbody ${className}`.trim()} data-share={hidden ? "private" : "visible"} data-dim={dimmed} data-solid={solid}
      data-size={size ?? "custom"} data-testid="floating-body" onDoubleClick={doubleClick}>
      {children}
    </div>
  );
}
