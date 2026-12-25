// The data colours (labels and projects, contract 2.0.0-ce) are tokens/' presets, and a custom colour's shades read
// as well as the presets' do in both themes.
import { describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { DATA_COLOURS, FIRST_EIGHT, PRESET_ORDER, THEME_BACKGROUNDS, contrast, customShades, dataColourName, isStoredColour, type DataColour } from "./dataColours";

const here = dirname(fileURLToPath(import.meta.url));
const tokensCss = readFileSync(join(here, "..", "tokens.css"), "utf8");
const palette = JSON.parse(readFileSync(join(here, "..", "..", "..", "tokens", "global", "color.json"), "utf8")).color;
/** The CSS of one block of tokens.css: the light :root, or the dark theme chosen in the app. */
const block = (opening: string) => {
  const from = tokensCss.indexOf(opening);
  return tokensCss.slice(from, tokensCss.indexOf("}", from));
};
const light = block(":root {");
const dark = block(':root[data-theme="dark"] {');
const value = (css: string, name: string) => new RegExp(`${name}:\\s*(#[0-9A-Fa-f]{6});`).exec(css)?.[1]?.toUpperCase();

describe("the data colours", () => {
  it("are the 12 presets and grey, each the value of tokens/' label ramp it names", () => {
    expect(PRESET_ORDER).toHaveLength(13);
    expect(new Set(PRESET_ORDER)).toEqual(new Set(Object.keys(DATA_COLOURS)));
    for (const name of PRESET_ORDER) expect(DATA_COLOURS[name], name).toBe(palette[`label${name}`]["500"].$value.toUpperCase());
    expect(FIRST_EIGHT.every((name) => PRESET_ORDER.includes(name))).toBe(true);
  });

  it("each preset has its fill, text and dot in both themes in tokens.css", () => {
    for (const name of PRESET_ORDER) {
      for (const part of ["fill", "text", "dot"]) {
        expect(value(light, `--el-role-label-${name}-${part}`), `${name} ${part} light`).toBeDefined();
        expect(value(dark, `--el-role-label-${name}-${part}`), `${name} ${part} dark`).toBeDefined();
      }
    }
  });

  it("knows a stored value in any letter case, and only among the names it is given", () => {
    expect(dataColourName("#9159d6")).toBe("purple");
    expect(dataColourName(" #26978F ")).toBe("teal");
    expect(dataColourName("#9159d6", FIRST_EIGHT)).toBeNull();
    expect(dataColourName("#123abc")).toBeNull();
    expect(dataColourName(null)).toBeNull();
    expect(isStoredColour("#123abc")).toBe(true);
    expect(isStoredColour("red; background: url(x)")).toBe(false);
  });

  it("works on the backgrounds tokens.css has for canvas, surface and subtle", () => {
    expect(["canvas", "surface", "subtle"].map((bg) => value(light, `--el-role-bg-${bg}`))).toEqual([...THEME_BACKGROUNDS.light]);
    expect(["canvas", "surface", "subtle"].map((bg) => value(dark, `--el-role-bg-${bg}`))).toEqual([...THEME_BACKGROUNDS.dark]);
  });
});

describe("a custom colour's shades", () => {
  const colours = [...Object.values(DATA_COLOURS), "#FFFF00", "#000000", "#FFFFFF", "#123ABC", "#00FF00", "#808080", "#FF00FF", "#7FDBFF", "#3D0C02"];

  it.each(colours)("%s: its text reads at 4.5:1 on its fill and every background, its dot at 3:1, in both themes", (colour) => {
    const shades = customShades(colour);
    for (const theme of ["light", "dark"] as const) {
      const s = shades[theme];
      for (const bg of [s.fill, ...THEME_BACKGROUNDS[theme]]) expect(contrast(s.text, bg), `${theme} text on ${bg}`).toBeGreaterThanOrEqual(4.5);
      for (const bg of THEME_BACKGROUNDS[theme]) expect(contrast(s.dot, bg), `${theme} dot on ${bg}`).toBeGreaterThanOrEqual(3);
      for (const part of [s.fill, s.text, s.dot]) expect(isStoredColour(part)).toBe(true);
    }
  });

  it("keeps the colour itself as the dot when it already shows", () => {
    expect(customShades("#1D93B8").light.dot).toBe("#1D93B8");
    expect(customShades("#C9A00C").light.dot).not.toBe("#C9A00C");
  });

  it("names a preset's shades as tokens/ does, near enough to read as the same colour", () => {
    // Not equal (tokens/ was tuned by hand for a few), but the same hue family: the fill stays pale in light, deep in dark.
    const purple = customShades(DATA_COLOURS.purple as string);
    expect(contrast(purple.light.fill, "#FFFFFF")).toBeLessThan(1.3);
    expect(contrast(purple.dark.fill, "#000000")).toBeLessThan(2);
    const name: DataColour = "purple";
    expect(dataColourName(DATA_COLOURS[name])).toBe(name);
  });
});
