import { RingShape } from "../../components/ControlIcons";

/** Round a row's mark (as large as the mark), or in a line before its words. */
const BOX = { mark: 32, line: 16 } as const;

/**
 * How far something on its way is: one thin ring. Round a row's mark it is the circle that mark fills once the recording
 * is ready; in a line it stands before the words. Its arc is there only where the app knows how far (`value`, in
 * percent): without a value the ring is an empty circle, and says nothing to a screen reader. It runs clockwise in every
 * language, as a clock does.
 */
export function Ring({ value, label, size = "mark", still = false }: {
  value: number | null;
  /** What goes on ("Upload of Interview"): a screen reader reads the percent with it when asked, never by itself. */
  label?: string;
  size?: keyof typeof BOX;
  /** It stands still there (a paused upload): without the accent. */
  still?: boolean;
}) {
  const part = value === null ? 0 : Math.round(Math.min(100, Math.max(0, value)));
  const says = value === null || !label ? { "aria-hidden": true as const } : { role: "progressbar", "aria-label": label, "aria-valuemin": 0, "aria-valuemax": 100, "aria-valuenow": part };
  return <span className={`el-ring el-ring--${size}${still ? " el-ring--still" : ""}`} {...says}><RingShape box={BOX[size]} part={part} /></span>;
}
