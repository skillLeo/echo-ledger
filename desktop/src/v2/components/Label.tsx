import { createContext, useContext, type CSSProperties, type ReactNode } from "react";
import { Icon } from "./Button";
import { CloseIcon } from "./icons";
import { labelIcon } from "../labels/labelIcons";
import { DATA_COLOURS, FIRST_EIGHT, customShades, dataColourName, isStoredColour } from "../../lib/dataColours";

/**
 * The eight label colours before 2.0.0-ce by name, each as the theme-independent #rrggbb the server stores
 * (lib/dataColours, tokens/global/label.json, --el-label-<name> in tokens.css; bars.test.tsx checks they agree). Apps
 * never draw with these values: a label draws with its colour's role tokens (--el-role-label-<name>-fill, -text, -dot)
 * for the current theme. labels_v2's picker offers the 12 presets and grey (lib/dataColours PRESET_ORDER).
 */
export const LABEL_COLOURS = Object.fromEntries(FIRST_EIGHT.map((name) => [name, DATA_COLOURS[name]])) as Record<"grey" | "red" | "orange" | "amber" | "green" | "teal" | "blue" | "pink", string>;

export type LabelColour = keyof typeof LABEL_COLOURS;

/** The colour's name when a stored value is one of the eight (in any letter case), or null for any other value. */
export function labelColourName(stored: string | null | undefined): LabelColour | null {
  return dataColourName(stored, FIRST_EIGHT) as LabelColour | null;
}

/**
 * labels_v2 (contract 2.0.0-ce): a custom colour draws with its own shades, worked out for the same contrast as the
 * presets' (lib/dataColours customShades). Without it, a colour outside the presets is a dot only, as before.
 */
export const CustomLabelColours = createContext(false);

/**
 * The class and the inline values a label draws with. A preset (the 12 and grey) takes its role tokens through the
 * class. With labels_v2 a custom colour takes its shades for both themes as --label-own-light-* and -dark-* (the
 * stylesheet picks the theme's); without it, any other colour reaches the CSS only as --label-own, which the
 * stylesheet uses for the dot alone: never as text or fill. A value that isn't #rrggbb isn't used at all.
 */
function look(colour: string | null | undefined, custom: boolean): { className: string; style?: CSSProperties } {
  if (!colour) return { className: "el-label--other" }; // no colour stored (older data): the neutral chip
  const name = dataColourName(colour);
  if (name) return { className: `el-label--${name}` };
  if (!isStoredColour(colour)) return { className: "el-label--other" };
  if (!custom) return { className: "el-label--other", style: { ["--label-own" as string]: colour.trim() } };
  const { light, dark } = customShades(colour);
  return {
    className: "el-label--own",
    style: Object.fromEntries(
      (["fill", "text", "dot"] as const).flatMap((part) => [[`--label-own-light-${part}`, light[part]], [`--label-own-dark-${part}`, dark[part]]]),
    ) as CSSProperties,
  };
}

/**
 * A label's colour dot alone (a row's labels when there is no room for chips); named by the label for assistive tools.
 * `decorative` hides it from them where the label's name is already written next to it (a list chip, a menu row).
 */
export function LabelDot({ name, colour, decorative = false, className: extra, children }: { name: string; colour: string | null | undefined; decorative?: boolean; className?: string; children?: ReactNode }) {
  const { className, style } = look(colour, useContext(CustomLabelColours));
  const cls = ["el-label-dot", className, extra].filter(Boolean).join(" ");
  if (decorative) return <span className={cls} style={style} aria-hidden="true">{children}</span>;
  return <span className={cls} style={style} role="img" aria-label={name} title={name} />;
}

/**
 * A label's mark (labels_v2): its icon in its colour, or its dot when it has none or this app doesn't know it. Named by
 * the label for assistive tools unless `decorative` (its name is written beside it). Without labels_v2 a colour outside
 * the presets draws the icon in the text colour: only a dot may take any colour.
 */
export function LabelMark({ name, colour, icon, decorative = false }: { name: string; colour: string | null | undefined; icon?: string | null; decorative?: boolean }) {
  const custom = useContext(CustomLabelColours);
  const glyph = labelIcon(icon);
  if (!glyph) return <LabelDot name={name} colour={colour} decorative={decorative} />;
  const { className, style } = look(colour, custom);
  const named = decorative ? { "aria-hidden": true as const } : { role: "img", "aria-label": name, title: name };
  return <span className={`el-label-icon ${className}`} style={className === "el-label--own" ? style : undefined} {...named}><Icon icon={glyph} /></span>;
}

/**
 * A label as a chip: its dot and its name, on the colour's fill with the colour's text for a preset (and with
 * labels_v2 a custom colour), or on the neutral chip with primary text and only the dot in the stored colour for any
 * other. With onRemove it has its own remove button, like an applied filter's Chip.
 */
export function LabelChip({ name, colour, icon, onRemove, removeLabel }: { name: string; colour: string | null | undefined; icon?: string | null; onRemove?: () => void; removeLabel?: string }) {
  const { className, style } = look(colour, useContext(CustomLabelColours));
  // labels_v2: its icon in place of the dot when it has one this app draws.
  const glyph = labelIcon(icon);
  return (
    <span className={`el-label-chip ${className}${onRemove ? " el-label-chip--removable" : ""}`} style={style}>
      {glyph ? <span className="el-label-icon el-label-chip__icon" aria-hidden="true"><Icon icon={glyph} /></span> : <span className="el-label-dot" aria-hidden="true" />}
      <span className="el-label-chip__name" dir="auto">{name}</span>
      {onRemove && (
        <button type="button" className="el-chip__remove" aria-label={removeLabel ?? `Remove label: ${name}`} onClick={onRemove}>
          <Icon icon={CloseIcon} />
        </button>
      )}
    </span>
  );
}
