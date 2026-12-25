// A button of the frame. One that cannot work now is grey and says why, on hover and on keyboard focus. The words are drawn
// in the page: a system tip is a window of its own and could be seen in a screen share. It keeps its place in the tab
// order (aria-disabled, not disabled), or the keyboard could never reach the reason.
import { useId, type ReactNode } from "react";
import { FrameIcon, type FrameIconName } from "./icons";

export interface BarButtonProps {
  icon: FrameIconName;
  label: string;
  onPress: () => void;
  /** Why it cannot work now. */
  reason?: string | null;
  /** A switch that is on or off. */
  on?: boolean;
  look?: "plain" | "main" | "record" | "outlined";
  /** After the icon: the voice's bars. */
  beside?: ReactNode;
  expanded?: boolean;
}

export function BarButton({ icon, label, onPress, reason = null, on, look = "plain", beside, expanded }: BarButtonProps) {
  const why = useId();
  return (
    <span className="mdf-holder">
      <button type="button" className={`mdf-bar-button mdf-bar-button--${look}`} aria-disabled={reason ? true : undefined} aria-pressed={reason ? undefined : on}
        aria-expanded={expanded} aria-describedby={reason ? why : undefined} onClick={() => { if (!reason) onPress(); }}>
        <span className="mdf-bar-icon"><FrameIcon name={icon} />{beside}</span>
        <span className="mdf-bar-label">{label}</span>
      </button>
      {reason && <span className="mdf-tip mdf-tip--above" role="tooltip" id={why}>{reason}</span>}
    </span>
  );
}

/** A button that is only an icon: its name is its accessible name and its tip. */
export function IconButton({ icon, label, onPress, expanded, controls, turns }: { icon: FrameIconName; label: string; onPress: () => void; expanded?: boolean; controls?: string; turns?: boolean }) {
  return (
    <span className="mdf-holder">
      <button type="button" className="mdf-icon-button" aria-label={label} aria-expanded={expanded} aria-controls={controls} onClick={onPress}><FrameIcon name={icon} turns={turns} /></button>
      <span className="mdf-tip mdf-tip--below" aria-hidden="true">{label}</span>
    </span>
  );
}
