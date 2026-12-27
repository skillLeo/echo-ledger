// The colours of the words on both grounds of the box, light and dark: 4.5:1 or more, on older lines too.
import { describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const tokens = readFileSync(join(here, "../../tokens.css"), "utf8");
const css = readFileSync(join(here, "../captions.css"), "utf8").replace(/\/\*[\s\S]*?\*\//g, "");

const valuesIn = (selector: string) => {
  const at = tokens.indexOf(`\n${selector} {`);
  return Object.fromEntries([...tokens.slice(at, tokens.indexOf("\n}", at)).matchAll(/(--[\w-]+):\s*([^;]+);/g)].map((m) => [m[1], m[2]]));
};
const light = valuesIn(":root");
const themes = { light, dark: { ...light, ...valuesIn(':root[data-theme="dark"]') } };

const parts = (hex: string) => [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16));
const over = (hex: string, ground: string, strength: number) => parts(hex).map((c, i) => c * strength + parts(ground)[i] * (1 - strength));
const luminance = (rgb: number[]) => {
  const [r, g, b] = rgb.map((c) => c / 255).map((c) => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};
const contrast = (a: number[], b: number[]) => {
  const [x, y] = [luminance(a), luminance(b)].sort((p, q) => q - p);
  return (x + 0.05) / (y + 0.05);
};

describe.each(Object.entries(themes))("%s", (_, value) => {
  const grounds = ["--el-role-bg-call", "--el-role-bg-call-raised"].map((name) => value[name]);

  it("every colour a word can wear", () => {
    const worn = [...new Set([...css.matchAll(/\.mdw-(?:w|small|note)[^{}]*\{[^}]*?[^-]color:\s*var\((--el-role-[\w-]+)\)/g)].map((m) => m[1]))];
    // Grey, red, amber, teal and green.
    expect(worn.length).toBeGreaterThanOrEqual(5);
    for (const name of worn) for (const ground of grounds) expect([name, ground, contrast(parts(value[name]), parts(ground)) >= 4.5]).toEqual([name, ground, true]);
  });

  it("the words of an older line are dimmer, and nothing in it is dimmed with them", () => {
    const strength = Number(value["--el-call-caption-older-strength"]);
    expect(strength).toBeLessThan(1);
    for (const ground of grounds) expect(contrast(over(value["--el-role-text-primary"], ground, strength), parts(ground))).toBeGreaterThanOrEqual(4.5);
    const older = [...css.matchAll(/([^{}]*--old[^{}]*)\{([^}]*)\}/g)].map((m) => m[2]);
    expect(older.some((rule) => /[^-]color:\s*color-mix\([^;]*--el-call-caption-older-strength/.test(rule))).toBe(true);
    expect(older.filter((rule) => /opacity|filter/.test(rule))).toEqual([]);
  });
});
