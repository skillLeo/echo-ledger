// A button of the pages. One whose work cannot be done now stays in its place, grey, and says why (on hover and on keyboard focus).
import { useId, type ReactNode } from "react";
import { FrameIcon, type FrameIconName } from "../frame/icons";
// The strip and the side panel draw it too, without the pages.
import "./pages.css";

interface ActProps {
  look: "main" | "tint" | "outlined" | "quiet";
  icon?: FrameIconName;
  children: ReactNode;
  /** The button's name when its words alone do not say what it is for: "Hear it: How much …". */
  label?: string;
  pressed?: boolean;
  reason?: string | null;
  /** Pressed, and nothing has answered yet. */
  busy?: boolean;
  /** Where the reason stands: always inside the card, or it would be cut off. */
  tip?: "above" | "below";
  /** Sends the form it stands in. */
  submit?: boolean;
  onPress?: () => void;
}

export function Act({ look, icon, children, label, pressed, reason = null, busy, tip = "above", submit, onPress }: ActProps) {
  const why = useId();
  return (
    <span className="mdf-holder">
      <button type={submit ? "submit" : "button"} className={`mdp-act mdp-act--${look}`} aria-label={label} aria-pressed={pressed} aria-disabled={reason ? true : undefined} aria-describedby={reason ? why : undefined} aria-busy={busy || undefined}
        onClick={() => { if (!reason) onPress?.(); }}>
        {icon && <FrameIcon name={icon} />}<span>{children}</span>
      </button>
      {reason && <span className={`mdf-tip mdf-tip--${tip}`} role="tooltip" id={why}>{reason}</span>}
    </span>
  );
}
