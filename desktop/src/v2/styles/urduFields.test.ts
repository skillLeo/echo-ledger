// Urdu in a text field (TextField, SearchField, TextArea, a menu's search field). A field draws its words inside a line
// box of its own that clips at the line's edges, wherever the field's padding is, and Nastaliq reaches well past an
// ordinary line: at 16 px a word starting with ک or گ climbs about 35 px above its baseline ("کیجیے", "کٹھمنڈو"), past
// the face's own 30 px ascent; a ے or a final م falls about 9.5 px below it; a starting ک's stroke reaches about 5.5 px
// past where the words start (scripts/urduFields.mjs measures these in WebKit and Chromium). The input used to take
// 100% of its 32 or 36 px frame on the body's 30 px line: Chromium then drew the face's 40 px line and cut it at the
// box, and WebKit, which never draws a field's line shorter than the face's, squeezed that line into the box and showed
// its foot only while the field had focus.
import { describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const v2 = readFileSync(join(here, "v2.css"), "utf8");
const tokens = readFileSync(join(here, "..", "..", "tokens.css"), "utf8");

/** A token's value in px (tokens.css :root), e.g. "--el-space-8" → 8. */
const px = (name: string) => Number(new RegExp(`${name}:\\s*(-?[\\d.]+)px;`).exec(tokens)![1]);
const BODY = px("--el-text-urdu-body-size");

/** The @font-face block for a family, as written (the CSSOM drops its descriptors). */
const face = (family: string) => {
  const block = [...v2.matchAll(/@font-face \{([^}]*)\}/g)].map((m) => m[1]).find((b) => b.includes(`font-family: "${family}";`));
  expect(block, family).toBeDefined();
  return block!;
};
const descriptor = (block: string, name: string) => new RegExp(`\\b${name}:\\s*([^;]+);`).exec(block)?.[1].trim() ?? "";

/** Every style rule in v2.css, parsed by the CSSOM, with its selectors split. */
const rules = (() => {
  const style = document.createElement("style");
  style.textContent = v2;
  document.head.appendChild(style);
  const list = Array.from((style.sheet as CSSStyleSheet).cssRules).filter((r): r is CSSStyleRule => r instanceof CSSStyleRule);
  style.remove();
  return list;
})();
/** A selector list's selectors: split at its own commas, not at those inside :is(…) or :not(…). */
const selectors = (list: string) => {
  const out = [""];
  let depth = 0;
  for (const char of list) {
    if (char === "(") depth++;
    if (char === ")") depth--;
    if (char === "," && depth === 0) out.push("");
    else out[out.length - 1] += char;
  }
  return out.map((s) => s.trim());
};
/** The value the last rule whose selector list has `selector` gives `property`. */
const value = (selector: string, property: string) => {
  const found = rules.filter((r) => selectors(r.selectorText).includes(selector))
    .map((r) => r.style.getPropertyValue(property).trim()).filter(Boolean);
  return found[found.length - 1] ?? "";
};

const SINGLE = ':lang(ur) :is(.el-input > input, input.el-input:not([type="date"]), .el-menu__search-field)';
/** "calc(var(--el-text-urdu-body-size) * k [+ 2 * var(--el-border-hairline)])" → k × the size [+ the borders], in px. */
const calcPx = (css: string) => {
  const m = /^calc\(var\(--el-text-urdu-body-size\) \* ([\d.]+)( \+ 2 \* var\(--el-border-hairline\))?\)$/.exec(css);
  expect(m, css).not.toBeNull();
  return Number(m![1]) * BODY + (m![2] ? 2 * px("--el-border-hairline") : 0);
};

/** The field face's ascent and descent, as parts of its size. */
const overrides = () => {
  const field = face("Noto Nastaliq Urdu Field");
  return { field, ascent: Number.parseFloat(descriptor(field, "ascent-override")) / 100, descent: Number.parseFloat(descriptor(field, "descent-override")) / 100 };
};

describe("Urdu in a text field", () => {
  it("has a field face: the same Nastaliq, the same letters, a line with room for its tallest and deepest strokes", () => {
    const nastaliq = face("Noto Nastaliq Urdu");
    const { field, ascent, descent } = overrides();
    expect(descriptor(field, "src")).toBe(descriptor(nastaliq, "src"));
    expect(descriptor(field, "unicode-range")).toBe(descriptor(nastaliq, "unicode-range"));
    expect(descriptor(field, "font-weight")).toBe(descriptor(nastaliq, "font-weight"));
    // 35 px above the baseline at 16 px, with a pixel to spare; 9.5 px below, with a pixel and a half.
    expect(ascent * BODY).toBeGreaterThanOrEqual(36);
    expect(descent * BODY).toBeGreaterThanOrEqual(11);
  });

  it("draws a single-line field in that face, on that face's own line, never shorter than the line", () => {
    expect(value(SINGLE, "font-family")).toBe('"Noto Nastaliq Urdu Field", var(--el-text-urdu-body-font)');
    // "normal" is the face's line in every engine; a fixed line height would put the baseline where Chromium's system
    // face has it, and WebKit draws a field's line no shorter than the face's anyway.
    expect(value(SINGLE, "line-height")).toBe("normal");
    expect(value(`${SINGLE}::placeholder`, "line-height")).toBe("normal");
    // No percentage height (a box shorter than the line squeezes or cuts it) and no padding inside the line's box.
    expect(value(SINGLE, "block-size")).toBe("auto");
    expect(value(SINGLE, "padding-block")).toMatch(/^0(px)?$/);
    // At least the face's line: the same height at rest and focused, empty or typed in.
    const { ascent, descent } = overrides();
    const line = (ascent + descent) * BODY;
    expect(calcPx(value(SINGLE, "min-block-size"))).toBeCloseTo(line, 3);
    // A field with its own border holds the line inside it.
    expect(calcPx(value(':lang(ur) :is(input.el-input:not([type="date"]), .el-menu__search-field)', "min-block-size"))).toBeCloseTo(line + 2 * px("--el-border-hairline"), 3);
  });

  it("starts the words far enough inside the line's box for a starting ک's stroke, where they started before", () => {
    const indent = value(SINGLE, "text-indent");
    expect(indent).toBe("var(--el-space-8)");
    expect(px("--el-space-8")).toBeGreaterThanOrEqual(6);
    // The same place as before: the box starts that much earlier (in its frame) or its own padding is that much less.
    expect(value(":lang(ur) .el-input > input", "margin-inline-start")).toBe("calc(var(--el-space-8) * -1)");
    expect(px("--el-space-4") + px("--el-space-8")).toBe(px("--el-space-12"));
    expect(value(".el-input", "padding-inline")).toBe("var(--el-space-12)");
    expect(value(':lang(ur) input.el-input:not([type="date"])', "padding-inline-start")).toBe("var(--el-space-4)");
    expect(value(".el-menu__search-field", "padding-inline")).toBe("var(--el-space-8)");
    expect(value(":lang(ur) .el-menu__search-field", "padding-inline-start")).toMatch(/^0(px)?$/);
  });

  it("gives a text area's lines room inside its own box: above the first, below the last, at the start of each", () => {
    expect(value(":lang(ur) .el-input--area", "padding")).toMatch(/^0(px)?$/);
    const pad = value(":lang(ur) :is(.el-input > textarea, textarea.el-input)", "padding").split(/\s+/).map((v) => px(/var\((--[\w-]+)\)/.exec(v)![1]));
    const [top, inline, bottom] = pad;
    // Chromium puts the first line's baseline about 21 px into its 30 px line (the system face's place for it; WebKit
    // about 25), so a 35 px stroke needs 14 above the line, and a pixel to spare. WebKit's last baseline sits 5 px above
    // the line's foot: a 9.5 px stroke needs 5 below it, and a few to spare.
    expect(top).toBeGreaterThanOrEqual(15);
    expect(bottom).toBeGreaterThanOrEqual(8);
    expect(inline).toBe(px("--el-space-12"));
  });

  it("leaves English as it was: the field face only in Urdu rules, the shared rules unchanged", () => {
    for (const rule of rules) {
      if (rule.style.getPropertyValue("font-family").includes("Nastaliq Urdu Field")) expect(rule.selectorText).toMatch(/^:lang\(ur\) /);
    }
    expect(value(".el-input > input", "block-size")).toBe("100%");
    expect(value(".el-input > input", "padding-block")).toBe("var(--el-space-4)");
    expect(value(".el-input--area", "padding-block")).toBe("var(--el-space-8)");
    expect(value(".el-input > textarea", "padding")).toMatch(/^0(px)?$/);
    expect(value(".el-input", "min-block-size")).toBe("var(--el-component-field-height)");
  });
});
