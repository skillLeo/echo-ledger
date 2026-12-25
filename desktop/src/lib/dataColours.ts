// Colours people choose for their own data: a label's colour and a project's colour token (contract 2.0.0-ce "Icons
// and colours"). This is the one place purple and indigo are allowed (DESIGN_SYSTEM rule 2): as data colours, never as
// UI accents. The values are what the server stores; the app draws a preset with its role tokens
// (--el-role-label-<name>-fill, -text, -dot from tokens/), and a custom colour with shades worked out here for the same
// contrast tokens/ checks for the presets.
import { t } from "../i18n";

/** The 12 presets and grey, each as the #rrggbb the server stores (tokens/global/color.json's label ramps, 500). */
export const DATA_COLOURS = {
  red: "#E15F56",
  orange: "#DC6718",
  amber: "#B3820F",
  yellow: "#C9A00C",
  lime: "#6D9B1E",
  green: "#2D9A63",
  teal: "#26978F",
  cyan: "#1D93B8",
  blue: "#458CDE",
  indigo: "#5F6BD9",
  purple: "#9159D6",
  pink: "#D7609C",
  grey: "#8E8A80",
} as const;

export type DataColour = keyof typeof DATA_COLOURS;

/** The eight label colours before 2.0.0-ce, in their order (the pickers without labels_v2). */
export const FIRST_EIGHT: readonly DataColour[] = ["grey", "red", "orange", "amber", "green", "teal", "blue", "pink"];

/** The label picker's order with labels_v2: the 12 presets, then grey. */
export const PRESET_ORDER: readonly DataColour[] = ["red", "orange", "amber", "yellow", "lime", "green", "teal", "cyan", "blue", "indigo", "purple", "pink", "grey"];

/** Each colour's name in the window's language (a swatch's accessible name). */
export function dataColourWords(): Record<DataColour, string> {
  return {
    red: t("Red"), orange: t("Orange"), amber: t("Amber"), yellow: t("Yellow"), lime: t("Lime"), green: t("Green"), teal: t("Teal"),
    cyan: t("Cyan"), blue: t("Blue"), indigo: t("Indigo"), purple: t("Purple"), pink: t("Pink"), grey: t("Grey"),
  };
}

const STORED = /^#[0-9a-f]{6}$/i;

/** A value the server keeps as a colour: "#" and six hex digits. */
export const isStoredColour = (value: string | null | undefined): value is string => STORED.test((value ?? "").trim());

/** The preset a stored colour is (any letter case), among `names`; null for any other value. */
export function dataColourName(stored: string | null | undefined, names: readonly DataColour[] = PRESET_ORDER): DataColour | null {
  const value = (stored ?? "").trim().toLowerCase();
  return names.find((name) => DATA_COLOURS[name].toLowerCase() === value) ?? null;
}

/** The backgrounds a label draws on in each theme: canvas, surface and subtle (tokens.css; dataColours.test checks). */
export const THEME_BACKGROUNDS = {
  light: ["#FAFAF9", "#FFFFFF", "#F4F4F2"],
  dark: ["#111113", "#18181B", "#1F1F23"],
} as const;

/** A colour's three shades in one theme: its chip's fill, the text and icon on it, and its dot. */
export type Shades = { fill: string; text: string; dot: string };

const channel = (hex: string, at: number) => parseInt(hex.slice(at, at + 2), 16) / 255;

function luminance(hex: string): number {
  const [r, g, b] = [1, 3, 5].map((at) => channel(hex, at)).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/** The WCAG contrast ratio of two #rrggbb colours (1 to 21). */
export function contrast(a: string, b: string): number {
  const [x, y] = [luminance(a), luminance(b)].sort((m, n) => n - m);
  return (x + 0.05) / (y + 0.05);
}

type Hsl = { h: number; s: number; l: number };

function toHsl(hex: string): Hsl {
  const [r, g, b] = [1, 3, 5].map((at) => channel(hex, at));
  const max = Math.max(r, g, b);
  const min = Math.min(r, g, b);
  const l = (max + min) / 2;
  if (max === min) return { h: 0, s: 0, l };
  const d = max - min;
  const s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
  const h = max === r ? ((g - b) / d + (g < b ? 6 : 0)) / 6 : max === g ? ((b - r) / d + 2) / 6 : ((r - g) / d + 4) / 6;
  return { h, s, l };
}

function toHex({ h, s, l }: Hsl): string {
  const light = Math.min(1, Math.max(0, l));
  const sat = Math.min(1, Math.max(0, s));
  const part = (p: number, q: number, t0: number) => {
    const t1 = t0 < 0 ? t0 + 1 : t0 > 1 ? t0 - 1 : t0;
    if (t1 < 1 / 6) return p + (q - p) * 6 * t1;
    if (t1 < 1 / 2) return q;
    if (t1 < 2 / 3) return p + (q - p) * (2 / 3 - t1) * 6;
    return p;
  };
  let rgb: number[];
  if (sat === 0) rgb = [light, light, light];
  else {
    const q = light < 0.5 ? light * (1 + sat) : light + sat - light * sat;
    const p = 2 * light - q;
    rgb = [part(p, q, h + 1 / 3), part(p, q, h), part(p, q, h - 1 / 3)];
  }
  return `#${rgb.map((v) => Math.round(v * 255).toString(16).padStart(2, "0")).join("").toUpperCase()}`;
}

/** The colour moved darker (step < 0) or lighter until it reaches `ratio` against every background given. */
function untilReadable(from: Hsl, step: number, ratio: number, backgrounds: readonly string[]): string {
  let l = from.l;
  for (let i = 0; i < 400; i++) {
    const hex = toHex({ ...from, l });
    if (backgrounds.every((bg) => contrast(hex, bg) >= ratio)) return hex;
    // At black or white already: as far as it goes.
    if ((step < 0 && l <= 0) || (step > 0 && l >= 1)) return hex;
    l = Math.min(1, Math.max(0, l + step));
  }
  return toHex({ ...from, l });
}

// A little over the rules (4.5 and 3), as tokens/ does, so rounding never takes a shade under.
const TEXT = 4.6;
const DOT = 3.1;

/**
 * A custom colour's shades for both themes, made as tokens/ makes the presets': a pale fill (dark: a deep one) in its
 * hue, the text darkened (dark: lightened) until it reads at 4.5:1 on that fill and on every background, and the dot
 * the colour itself when it shows at 3:1 on the backgrounds, else moved until it does.
 */
export function customShades(stored: string): { light: Shades; dark: Shades } {
  const base = toHsl(stored.trim());
  const lightFill = toHex({ h: base.h, s: Math.min(base.s, 0.87), l: 0.94 });
  const darkFill = toHex({ h: base.h, s: Math.min(base.s * 0.55, 0.47), l: 0.17 });
  const own = stored.trim().toUpperCase();
  const dotOn = (backgrounds: readonly string[], step: number) =>
    backgrounds.every((bg) => contrast(own, bg) >= DOT) ? own : untilReadable(base, step, DOT, backgrounds);
  return {
    light: { fill: lightFill, text: untilReadable(base, -0.005, TEXT, [lightFill, ...THEME_BACKGROUNDS.light]), dot: dotOn(THEME_BACKGROUNDS.light, -0.005) },
    dark: { fill: darkFill, text: untilReadable(base, 0.005, TEXT, [darkFill, ...THEME_BACKGROUNDS.dark]), dot: dotOn(THEME_BACKGROUNDS.dark, 0.005) },
  };
}
