import { useId, useRef, type KeyboardEvent } from "react";
import { Icon } from "./Button";
import { LABEL_COLOURS, LabelDot, type LabelColour } from "./Label";
import { AppearanceIcon, CheckIcon } from "./icons";

/** The eight colours in the picker's order, which is also LABEL_COLOURS' order (grey first: the default). */
export const COLOUR_ORDER = Object.keys(LABEL_COLOURS) as LabelColour[];

/** Each colour's name for assistive tools and the tooltip, in English; a page in another language passes its own. */
export const COLOUR_NAMES: Readonly<Record<LabelColour, string>> = {
  grey: "Grey", red: "Red", orange: "Orange", amber: "Amber", green: "Green", teal: "Teal", blue: "Blue", pink: "Pink",
};

const rtl = (el: Element) => {
  const computed = typeof getComputedStyle === "function" ? getComputedStyle(el).direction : "";
  if (computed) return computed === "rtl";
  return el.closest('[dir="rtl"], [dir="ltr"]')?.getAttribute("dir") === "rtl";
};

export type ColourPickerProps<T extends string = LabelColour> = {
  /** The chosen colour, by name; null while none of them is (a custom colour, labels_v2). */
  value: T | null;
  onChange: (colour: T) => void;
  /** The group's name ("Colour"), shown above the dots. */
  label: string;
  /** Keep the label for assistive tools only (a dialog whose title already says it: Change colour). */
  hideLabel?: boolean;
  names?: Readonly<Record<T, string>>;
  /** The colours offered, in order (the eight by default; labels_v2's editor: the 12 presets and grey). */
  order?: readonly T[];
  /** labels_v2: one more choice at the end, a custom colour (drawn in it once there is one). */
  custom?: { checked: boolean; label: string; colour: string | null; onPick: () => void };
};

/**
 * The label colours as one radio group: 32 px dots in 44 px targets, the chosen one ringed in the primary text
 * colour with a check. The group is one tab stop; the arrow keys move and choose (left and right follow the reading
 * direction, so ArrowLeft moves on in Urdu), and Home and End go to the first and last colour.
 */
export function ColourPicker<T extends string = LabelColour>({ value, onChange, label, hideLabel = false, names, order, custom }: ColourPickerProps<T>) {
  const id = useId();
  const buttons = useRef<(HTMLButtonElement | null)[]>([]);
  const colours = (order ?? COLOUR_ORDER) as readonly T[];
  const said = (names ?? COLOUR_NAMES) as Readonly<Record<T, string>>;
  const count = colours.length + (custom ? 1 : 0);
  const chosen = value === null ? -1 : colours.indexOf(value);
  const at = custom?.checked ? colours.length : Math.max(0, chosen);

  const pick = (i: number) => {
    if (i < colours.length) onChange(colours[i]);
    else custom?.onPick();
  };
  const go = (to: number) => {
    const i = ((to % count) + count) % count;
    pick(i);
    buttons.current[i]?.focus();
  };
  const keyDown = (e: KeyboardEvent<HTMLButtonElement>, i: number) => {
    const back = rtl(e.currentTarget);
    const moves: Record<string, number> = {
      ArrowRight: back ? i - 1 : i + 1,
      ArrowLeft: back ? i + 1 : i - 1,
      ArrowDown: i + 1,
      ArrowUp: i - 1,
      Home: 0,
      End: count - 1,
    };
    if (!(e.key in moves)) return;
    e.preventDefault();
    go(moves[e.key]);
  };

  return (
    <div className="el-colour-picker">
      <span id={`${id}-label`} className={hideLabel ? "el-visually-hidden" : "el-field__label"}>{label}</span>
      <div className="el-colour-picker__options" role="radiogroup" aria-labelledby={`${id}-label`}>
        {colours.map((colour, i) => {
          const on = !custom?.checked && i === chosen;
          return (
            <button key={colour} type="button" role="radio" aria-checked={on} aria-label={said[colour]} title={said[colour]}
              tabIndex={i === at ? 0 : -1} className="el-colour-picker__option" ref={(el) => { buttons.current[i] = el; }}
              onClick={() => onChange(colour)} onKeyDown={(e) => keyDown(e, i)}>
              <span className={`el-label-dot el-label--${colour} el-colour-picker__dot`} aria-hidden="true">
                {on && <Icon icon={CheckIcon} />}
              </span>
            </button>
          );
        })}
        {custom && (
          <button type="button" role="radio" aria-checked={custom.checked} aria-label={custom.label} title={custom.label}
            tabIndex={at === colours.length ? 0 : -1} className="el-colour-picker__option el-colour-picker__option--custom"
            ref={(el) => { buttons.current[colours.length] = el; }} onClick={custom.onPick} onKeyDown={(e) => keyDown(e, colours.length)}>
            {custom.colour
              ? <LabelDot name={custom.label} colour={custom.colour} decorative className="el-colour-picker__dot">{custom.checked && <Icon icon={CheckIcon} />}</LabelDot>
              : <span className="el-label-dot el-label--other el-colour-picker__dot el-colour-picker__dot--custom" aria-hidden="true"><Icon icon={AppearanceIcon} /></span>}
          </button>
        )}
      </div>
    </div>
  );
}
