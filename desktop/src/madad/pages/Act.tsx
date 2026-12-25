// A button of the pages. One whose work cannot be done now stays in its place, grey, and says why (on hover and on keyboard focus).
import { useId, type ReactNode } from "react";
import { FrameIcon, type FrameIconName } from "../frame/icons";

interface ActProps {
  look: "main" | "tint" | "outlined" | "quiet";
  icon?: FrameIconName;
  children: ReactNode;
  /** The button's name when its words alone do not say what it is for: "Hear it: How much …". */
  label?: string;
  pressed?: boolean;
  reason?: string | null;
  onPress: () => void;
}

export function Act({ look, icon, children, label, pressed, reason = null, onPress }: ActProps) {
  const why = useId();
  return (
    <span className="mdf-holder">
      <button type="button" className={`mdp-act mdp-act--${look}`} aria-label={label} aria-pressed={pressed} aria-disabled={reason ? true : undefined} aria-describedby={reason ? why : undefined}
        onClick={() => { if (!reason) onPress(); }}>
        {icon && <FrameIcon name={icon} />}<span>{children}</span>
      </button>
      {reason && <span className="mdf-tip mdf-tip--above" role="tooltip" id={why}>{reason}</span>}
    </span>
  );
}
