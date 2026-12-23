// A disabled button stays readable (launch polish): it keeps a border, and its words (a 75% mix of secondary text into
// disabled text) read at least 4:1 on its fill and on the surface under it, in both themes, while staying fainter than
// an enabled button's secondary words. Urdu's thin Nastaliq strokes read about a third lower than the colour itself,
// so the colour is at least 4:1 for them to read about 3:1.
import { describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const v2 = readFileSync(join(here, "v2.css"), "utf8");
const tokens = readFileSync(join(here, "..", "..", "tokens.css"), "utf8");
const dark = tokens.slice(tokens.indexOf(":root[data-theme=\"dark\"]"));

const rule = (selector: string) => {
  const at = v2.indexOf(`\n${selector} {`);
  expect(at, selector).toBeGreaterThan(-1);
  return v2.slice(at, v2.indexOf("}", at));
};
const hex = (css: string, name: string) => /#([0-9a-f]{6})/i.exec(css.slice(css.indexOf(`${name}:`)))![1];
const rgb = (h: string) => [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16));
const lum = (c: number[]) => {
  const [r, g, b] = c.map((v) => { const s = v / 255; return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4; });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};
const ratio = (a: number[], b: number[]) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };

describe("a disabled button", () => {
  const disabled = rule(".el-button:disabled");

  it("keeps a border: the field's hairline, never none (a quiet button has none either way)", () => {
    expect(disabled).toMatch(/border-color:\s*var\(--el-role-border-default\)/);
    expect(disabled).not.toMatch(/border-color:\s*transparent/);
  });

  it("its words read at least 4:1 as a colour on its fill and on the surface (about 3:1 in Urdu's strokes), in both themes, fainter than secondary words", () => {
    const mix = /color:\s*color-mix\(in srgb, var\((--el-role-[a-z-]+)\) (\d+)%, var\((--el-role-[a-z-]+)\)\)/.exec(disabled);
    expect(mix, "a mix of two of the design's text colours").not.toBeNull();
    const [, first, share, second] = mix!;
    for (const [theme, css] of [["light", tokens], ["dark", dark]] as const) {
      const p = Number(share) / 100;
      const words = rgb(hex(css, first)).map((v, i) => Math.round(v * p + rgb(hex(css, second))[i] * (1 - p)));
      for (const under of ["--el-role-bg-subtle", "--el-role-bg-surface"]) {
        expect(ratio(words, rgb(hex(css, under))), `${theme}: on ${under}`).toBeGreaterThanOrEqual(4);
      }
      expect(ratio(words, rgb(hex(css, "--el-role-bg-subtle"))), `${theme}: fainter than secondary words`)
        .toBeLessThan(ratio(rgb(hex(css, "--el-role-text-secondary")), rgb(hex(css, "--el-role-bg-subtle"))));
    }
  });
});
