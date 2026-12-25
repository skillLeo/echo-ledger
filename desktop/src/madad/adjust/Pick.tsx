// One of a few: Dark or Light, 123 or ١٢٣, the three layouts. One stop for Tab; the arrow keys move along it the way the
// eye reads, Home and End go to its ends, and moving chooses, as a radio group does.
import { useId, useRef, type KeyboardEvent, type ReactNode } from "react";

export interface PickOption<T extends string> {
  value: T;
  label: string;
  /** Drawn above the label. */
  icon?: ReactNode;
}

interface PickProps<T extends string> {
  label: string;
  /** Null: not known, so nothing is shown as chosen. */
  value: T | null;
  options: readonly PickOption<T>[];
  onPick: (value: T) => void;
  look?: "row" | "tiles";
  /** Why it cannot be chosen now: the id of words that stand beside it, or the words themselves, as a tip. */
  reasonId?: string;
  reason?: string | null;
}

export function Pick<T extends string>({ label, value, options, onPick, look = "row", reasonId, reason = null }: PickProps<T>) {
  const tip = useId();
  const held = Boolean(reasonId || reason);
  const box = useRef<HTMLSpanElement>(null);
  const go = (to: number) => {
    const next = options[(to + options.length) % options.length];
    onPick(next.value);
    box.current?.querySelector<HTMLElement>(`[data-value="${next.value}"]`)?.focus();
  };
  const key = (e: KeyboardEvent, at: number) => {
    const rtl = getComputedStyle(e.currentTarget).direction === "rtl";
    const by: Record<string, number> = { ArrowRight: rtl ? -1 : 1, ArrowLeft: rtl ? 1 : -1, ArrowDown: 1, ArrowUp: -1 };
    const to = e.key === "Home" ? 0 : e.key === "End" ? options.length - 1 : e.key in by ? at + by[e.key] : null;
    if (to === null) return;
    e.preventDefault();
    if (!held) go(to);
  };
  const pick = (
    <span ref={box} className={`mda-pick mda-pick--${look}`} role="radiogroup" aria-label={label} aria-disabled={held || undefined} aria-describedby={reasonId ?? (reason ? tip : undefined)}>
      {options.map((o, n) => (
        <button key={o.value} type="button" role="radio" data-value={o.value} aria-checked={o.value === value} tabIndex={o.value === value || (value === null && n === 0) ? 0 : -1}
          aria-disabled={held || undefined} onKeyDown={(e) => key(e, n)} onClick={() => { if (!held) onPick(o.value); }}>
          {o.icon}<span>{o.label}</span>
        </button>
      ))}
    </span>
  );
  return reason ? <span className="mdf-holder">{pick}<span className="mdf-tip mdf-tip--above" role="tooltip" id={tip}>{reason}</span></span> : pick;
}
