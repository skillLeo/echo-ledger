// Urdu in a text field (TextField, SearchField, TextArea, a menu's search field; the Assistant's Composer and a sent
// item being edited, a transcript line being edited, the title row's search and the command palette). A field draws its
// words inside a line box of its own that clips at the line's edges, wherever the field's padding is, and Nastaliq
// reaches well past an ordinary line: at 16 px a word starting with ک or گ climbs about 35 px above its baseline
// ("کیجیے", "کٹھمنڈو"), past the face's own 30 px ascent; a ے or a final م falls 9.5 px below it, the deepest words
// nearly 14; a starting ک's stroke reaches about 5.5 px past where the words start (scripts/urduFields.mjs measures
// these in WebKit and Chromium).
// The input used to take 100% of its 32 or 36 px frame on the body's 30 px line: Chromium then drew the face's 40 px
// line and cut it at the box, and WebKit, which never draws a field's line shorter than the face's, squeezed that line
// into the box and showed its foot only while the field had focus. A text area scrolls, so it clips at its own padding
// edge: the room goes inside it. With the window in English a field reads its direction from what is typed in it
// (dir="auto"), so Urdu typed there is a field written right to left.
import { describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { lineOf, tablesOf } from "../../../scripts/urduLine.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const v2 = readFileSync(join(here, "v2.css"), "utf8");
const classicForms = readFileSync(join(here, "classicForms.css"), "utf8");
const assistant = readFileSync(join(here, "..", "assistant", "assistant.css"), "utf8");
const tokens = readFileSync(join(here, "..", "..", "tokens.css"), "utf8");

/** A token's value in px (tokens.css :root), e.g. "--el-space-8" → 8. */
const px = (name: string) => Number(new RegExp(`${name}:\\s*(-?[\\d.]+)px;`).exec(tokens)![1]);
const BODY = px("--el-text-urdu-body-size");
const CAPTION = px("--el-text-urdu-caption-size");
const FIELD_FONT = '"Noto Nastaliq Urdu Field", var(--el-text-urdu-body-font)';

/** The @font-face block for a family, as written (the CSSOM drops its descriptors). */
const face = (family: string) => {
  const block = [...v2.matchAll(/@font-face \{([^}]*)\}/g)].map((m) => m[1]).find((b) => b.includes(`font-family: "${family}";`));
  expect(block, family).toBeDefined();
  return block!;
};
const descriptor = (block: string, name: string) => new RegExp(`\\b${name}:\\s*([^;]+);`).exec(block)?.[1].trim() ?? "";

/** Every style rule in a stylesheet, parsed by the CSSOM. */
const rulesOf = (css: string) => {
  const style = document.createElement("style");
  style.textContent = css;
  document.head.appendChild(style);
  const list = Array.from((style.sheet as CSSStyleSheet).cssRules).filter((r): r is CSSStyleRule => r instanceof CSSStyleRule);
  style.remove();
  return list;
};
const rules = rulesOf(v2);
const assistantRules = rulesOf(assistant);
/** A selector list's selectors: split at its own commas, not at those inside :is(…), :not(…) or :has(…). */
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
/** The value the last rule whose selector list has `selector` gives `property` (in v2.css unless `from` says). */
const value = (selector: string, property: string, from = rules) => {
  const found = from.filter((r) => selectors(r.selectorText).includes(selector))
    .map((r) => r.style.getPropertyValue(property).trim()).filter(Boolean);
  return found[found.length - 1] ?? "";
};
/** A length made of tokens ("var(--el-space-8)", "calc((var(--el-text-urdu-caption-line) - var(--el-text-urdu-caption-size) * 3.375) / 2)"), in px. */
const resolve = (css: string): number => {
  const expression = css.trim().replace(/^calc(?=\()/, "").replace(/var\((--[\w-]+)\)/g, (_, name: string) => String(px(name)));
  expect(expression, css).toMatch(/^[\d.\s*/+()-]+$/);
  const parts = expression.match(/\d*\.?\d+|[-+*/()]/g) ?? [];
  let at = 0;
  const sum = (): number => {
    let total = product();
    while (parts[at] === "+" || parts[at] === "-") total = parts[at++] === "+" ? total + product() : total - product();
    return total;
  };
  const product = (): number => {
    let total = factor();
    while (parts[at] === "*" || parts[at] === "/") total = parts[at++] === "*" ? total * factor() : total / factor();
    return total;
  };
  const factor = (): number => {
    const part = parts[at++];
    if (part === "-") return -factor();
    if (part !== "(") return Number(part);
    const inner = sum();
    at++;
    return inner;
  };
  const total = sum();
  expect(at, css).toBe(parts.length);
  return total;
};
/** A padding written as tokens ("var(--el-space-16) var(--el-space-12) var(--el-space-8)"), each in px. */
const sides = (css: string) => css.split(/\s+/).map((v) => (/^0(px)?$/.test(v) ? 0 : resolve(v)));
/** The same, as [top, inline, bottom], and a padding-block as [top, bottom] (one value stands for all). */
const box = (css: string) => { const [top, inline = top, bottom = top] = sides(css); return [top, inline, bottom]; };
const block = (css: string) => { const [top, bottom = top] = sides(css); return [top, bottom]; };

/** The font file a face names (its url is written from styles/), and that file's line in parts of the letter's size. */
const fileOf = (family: string) => readFileSync(join(here, /url\("([^"]+)"\)/.exec(descriptor(face(family), "src"))![1]));
const line = (family: string) => {
  const { up, down, gap } = lineOf(fileOf(family));
  // The Mac reads one of the file's three ways of saying it, Windows another: all three say the same.
  expect([new Set(up).size, new Set(down).size, ...gap], family).toEqual([1, 1, 0, 0]);
  return { ascent: up[0], descent: down[0] };
};
const FIELD = line("Noto Nastaliq Urdu Field");
/** The field face's line at a size, in px. */
const faceLine = (size: number) => (FIELD.ascent + FIELD.descent) * size;
/** How far into a line of a fixed height Urdu words have their baseline: both engines take it from the space's face. */
const LABEL = line("EL Urdu Line");
const baseline = (height: number, size: number) => height / 2 + ((LABEL.ascent - LABEL.descent) / 2) * size;

const SINGLE = ':lang(ur) :is(.el-input > input, input.el-input:not([type="date"]), .el-menu__search-field)';
const BORDERED = ':lang(ur) :is(input.el-input:not([type="date"]), .el-menu__search-field)';
const AREAS = ":lang(ur) :is(.el-input > textarea, textarea.el-input)";
/** The tallest and the deepest stroke at the body size, in px. */
const TALLEST = 35, DEEPEST = 14;
/** Room a text area's first line needs above it: its baseline is 25 px into the 30 px line, so a 35 px stroke needs 10. */
const ABOVE = TALLEST - baseline(px("--el-text-urdu-body-line"), BODY);
/** Below its last line, 5 px under the baseline: a 14 px stroke needs 9. */
const BELOW = DEEPEST - (px("--el-text-urdu-body-line") - baseline(px("--el-text-urdu-body-line"), BODY));
/** At the start of each line: a starting ک's stroke reaches 5.5 px past it. */
const START = 6;

describe("Urdu in a text field", () => {
  it("has a field face: the same Nastaliq, the same letters, a line with room for its tallest and deepest strokes", () => {
    const nastaliq = face("EL Nastaliq");
    const field = face("Noto Nastaliq Urdu Field");
    expect(descriptor(field, "unicode-range")).toBe(descriptor(nastaliq, "unicode-range"));
    expect(descriptor(field, "font-weight")).toBe(descriptor(nastaliq, "font-weight"));
    // 35 px above the baseline at 16 px, with a pixel to spare; nearly 14 below, with four, so that the words' middle
    // (about 9 px above their baseline) is the line's.
    expect(FIELD.ascent * BODY).toBeGreaterThanOrEqual(TALLEST + 1);
    expect(FIELD.descent * BODY).toBeGreaterThanOrEqual(DEEPEST);
    expect(Math.abs(((FIELD.ascent - FIELD.descent) / 2) * BODY - 9)).toBeLessThanOrEqual(0.5);
    // Its own file, with the same letters: only the two tables that hold the line's heights differ.
    const letters = tablesOf(fileOf("EL Nastaliq")), typed = tablesOf(fileOf("Noto Nastaliq Urdu Field"));
    expect(Object.keys(typed)).toEqual(Object.keys(letters));
    expect(Object.keys(letters).filter((table) => !letters[table].equals(typed[table])).sort()).toEqual(["OS/2", "hhea"]);
  });

  it("keeps every line's heights in the font files: a Mac's web view follows no ascent-override", () => {
    for (const css of [v2, classicForms]) expect(css.replace(/\/\*[^]*?\*\//g, "")).not.toMatch(/(ascent|descent|line-gap)-override/);
  });

  it("draws a single-line field in that face, on that face's own line, never shorter than the line", () => {
    expect(value(SINGLE, "font-family")).toBe(FIELD_FONT);
    // "normal" is the face's line in every engine; a fixed line height would put the baseline where Chromium's system
    // face has it, and WebKit draws a field's line no shorter than the face's anyway.
    expect(value(SINGLE, "line-height")).toBe("normal");
    expect(value(`${SINGLE}::placeholder`, "line-height")).toBe("normal");
    // No percentage height (a box shorter than the line squeezes or cuts it) and no padding inside the line's box.
    expect(value(SINGLE, "block-size")).toBe("auto");
    expect(value(SINGLE, "padding-block")).toMatch(/^0(px)?$/);
    // At least the face's line: the same height at rest and focused, empty or typed in.
    expect(resolve(value(SINGLE, "min-block-size"))).toBeCloseTo(faceLine(BODY), 3);
    // A field with its own border holds the line inside it, at the caption size: 49 px, not 56.
    expect(value(BORDERED, "font-size")).toBe("var(--el-text-urdu-caption-size)");
    expect(resolve(value(BORDERED, "min-block-size"))).toBeCloseTo(faceLine(CAPTION) + 2 * px("--el-border-hairline"), 3);
  });

  it("lets the line reach over its frame by as much above as below, so the frame is as high as the buttons beside it", () => {
    const reach = resolve(value(":lang(ur) .el-input > input", "margin-block"));
    expect(reach).toBeLessThan(0);
    expect(faceLine(BODY) + 2 * reach + 2 * px("--el-border-hairline")).toBe(px("--el-component-pill-height-urdu"));
    expect(px("--el-component-pill-height-urdu")).toBeGreaterThanOrEqual(px("--el-component-field-height"));
    // Nothing of it is cut there: the frame clips nothing.
    expect(value(".el-input", "overflow")).toBe("");
  });

  it("writes a password's dots, a time and digits in the computer's own face, and what stands there while it is empty in Urdu's", () => {
    const own = ':lang(ur) :is(.el-input > input, input.el-input):is([type="password"], [type="time"], [type="date"], [type="number"], [type="email"], [type="url"], [type="tel"])';
    expect(value(own, "font-family")).toBe("var(--el-text-body-font)");
    // It stands after the rule it changes, and says as much about the field.
    const at = (selector: string) => rules.findIndex((r) => selectors(r.selectorText).includes(selector));
    expect(at(own)).toBeGreaterThan(at(SINGLE));
    const empty = rules.find((r) => r.selectorText.includes('[type="password"]') && r.selectorText.startsWith(":lang(ur) ") && r.selectorText.endsWith("::placeholder"));
    expect(empty?.style.getPropertyValue("font-family")).toBe(FIELD_FONT);
    // Classic's forms in the new design (sign in, Share), and its lock page.
    const forms = rulesOf(classicForms).filter((r) => /input\[type="password"\]\.input:lang\(ur\)$/.test(r.selectorText));
    expect(forms.map((r) => r.style.getPropertyValue("font-family"))).toEqual(["var(--el-text-body-font)"]);
    for (const place of [".sheet", ".sign-in", ".pairing", ".lock-card"]) expect(forms[0].selectorText).toContain(place);
  });

  it("starts the words far enough inside the line's box for a starting ک's stroke, where they started before", () => {
    const indent = value(SINGLE, "text-indent");
    expect(indent).toBe("var(--el-space-8)");
    expect(px("--el-space-8")).toBeGreaterThanOrEqual(START);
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
    const [top, inline, bottom] = box(value(AREAS, "padding"));
    expect(top).toBeGreaterThanOrEqual(ABOVE);
    expect(bottom).toBeGreaterThanOrEqual(BELOW);
    expect(inline).toBe(px("--el-space-12"));
  });

  it("leaves English as it was: the field face only for Urdu or words written right to left, the shared rules unchanged", () => {
    for (const rule of rules) {
      if (!rule.style.getPropertyValue("font-family").includes("Nastaliq Urdu Field")) continue;
      expect(rule.selectorText).toMatch(/^:lang\(ur\) |:dir\(rtl\):not\(:lang\(ur\)\)$/);
    }
    expect(value(".el-input > input", "block-size")).toBe("100%");
    expect(value(".el-input > input", "padding-block")).toBe("var(--el-space-4)");
    expect(value(".el-input--area", "padding-block")).toBe("var(--el-space-8)");
    expect(value(".el-input > textarea", "padding")).toMatch(/^0(px)?$/);
    expect(value(".el-input", "min-block-size")).toBe("var(--el-component-field-height)");
    // The other fields' own rules, as English draws them.
    expect(value(".el-box__field", "padding", assistantRules)).toBe("var(--el-space-8) var(--el-space-4)");
    expect(value(".el-bubble__field", "padding", assistantRules)).toBe("var(--el-space-8) var(--el-space-12)");
    expect(value(".el-line-editor", "padding")).toBe("var(--el-space-4) var(--el-space-8)");
    expect(px("--el-desktop-search-height")).toBe(28);
    expect(value(".el-titlerow__search", "block-size")).toBe("var(--el-desktop-search-height)");
    expect(value(".el-titlerow__search", "font-size")).toBe("var(--el-desktop-text-secondary-size)");
    expect(value(".el-titlerow__field", "padding")).toMatch(/^0(px)?$/);
    expect(value(".el-titlerow__field::-webkit-search-cancel-button", "margin-inline-start")).toBe("");
    expect(value(".el-titlerow__scope", "font-size")).toBe("var(--el-desktop-text-small-size)");
    expect(value(".el-palette .palette-input", "padding")).toMatch(/^var\(--el-space-16\) 0(px)?$/);
    expect(value(".el-palette--row .palette-input", "padding")).toMatch(/^var\(--el-space-8\) 0(px)?$/);
  });
});

describe("Urdu in the other fields that clip it", () => {
  it("gives the Assistant's Composer room inside its own box, its frame keeping its look", () => {
    const [top, inline, bottom] = box(value(":lang(ur) .el-box__field", "padding"));
    expect(top).toBeGreaterThanOrEqual(ABOVE);
    expect(bottom).toBeGreaterThanOrEqual(BELOW);
    expect(inline).toBeGreaterThanOrEqual(START);
    // The field reaches into the gaps beside it (the frame's, the buttons') by as much as its start grew: its words
    // start where they did, the frame and the buttons stay put.
    const [, baseInline] = sides(value(".el-box__field", "padding", assistantRules));
    expect(resolve(value(":lang(ur) .el-box__field", "margin-inline"))).toBe(baseInline - inline);
    expect(inline - baseInline).toBeLessThanOrEqual(resolve(value(".el-box__input", "gap", assistantRules)));
  });

  it("gives a sent item being edited room above its first line and below its last (its sides have room already)", () => {
    const [top, bottom] = block(value(":lang(ur) .el-bubble__field", "padding-block"));
    expect(top).toBeGreaterThanOrEqual(ABOVE);
    expect(bottom).toBeGreaterThanOrEqual(BELOW);
    expect(sides(value(".el-bubble__field", "padding", assistantRules))[1]).toBeGreaterThanOrEqual(START);
  });

  it("gives a transcript line being edited the same room, by the line's own language (an Urdu transcript in an English window too)", () => {
    // On the editor itself, not an ancestor: in an Urdu window an English transcript's line keeps its own look.
    const [top, bottom] = block(value(".el-line-editor:lang(ur)", "padding-block"));
    expect(top).toBeGreaterThanOrEqual(ABOVE);
    expect(bottom).toBeGreaterThanOrEqual(BELOW);
    // Also at the transcript's own, larger letters.
    const size = px("--el-text-urdu-transcript-size"), height = px("--el-text-urdu-transcript-line"), part = size / BODY;
    expect(top).toBeGreaterThanOrEqual(TALLEST * part - baseline(height, size));
    expect(bottom).toBeGreaterThanOrEqual(DEEPEST * part - (height - baseline(height, size)));
    expect(sides(value(".el-line-editor", "padding"))[1]).toBeGreaterThanOrEqual(START);
    // The paragraph around it has only this field, so dir="auto" makes it left to right and it has the Latin words' face.
    expect(value(".el-line-editor:lang(ur)", "font-family")).toMatch(/^"EL Urdu Line", var\(--el-text-urdu-body-font\)$/);
  });

  it("keeps the title row's height: its search box is no higher than the controls beside it, its line reaches over it inside the row", () => {
    const box = resolve(value(":root:lang(ur)", "--el-desktop-search-height"));
    expect(box).toBe(px("--el-component-field-height"));
    // D4: Urdu is never under 14 px; the row is 52 px on a Mac and 48 with Windows' own title row, and holds the box and
    // the field face's whole line, which stands in the box's middle.
    expect(CAPTION).toBeGreaterThanOrEqual(14);
    expect(value(":lang(ur) .el-titlerow__search", "font-size")).toBe("var(--el-text-urdu-caption-size)");
    expect(value(".el-titlerow__search", "align-items")).toBe("center");
    expect(value(".el-titlerow__search", "overflow")).toBe("");
    for (const height of [box, faceLine(CAPTION)]) {
      expect(height).toBeLessThanOrEqual(px("--el-desktop-titlerow-height-windows"));
      expect(height).toBeLessThanOrEqual(px("--el-desktop-titlerow-height"));
    }
    // One token sets the box and the least height of the row (zoomed, the row is never shorter than the box).
    const uses = rules.filter((r) => Array.from({ length: r.style.length }, (_, i) => r.style.getPropertyValue(r.style[i])).some((v) => v.includes("--el-desktop-search-height")));
    expect(uses.map((r) => r.selectorText)).toEqual(expect.arrayContaining([".el-titlerow__search", '[data-platform="macos"] .el-rail__top, [data-platform="macos"] .el-titlerow, [data-platform="macos"] .el-panel__head']));
  });

  it("draws the title row's field, its button's words and its scope on the field face's line, the words where they were", () => {
    const words = ":lang(ur) :is(.el-titlerow__field, .el-titlerow__placeholder, .el-titlerow__scope > span)";
    expect(value(words, "font-family")).toBe(FIELD_FONT);
    expect(value(words, "line-height")).toBe("normal");
    expect(value(":lang(ur) .el-titlerow__field::placeholder", "line-height")).toBe("normal");
    // The field and the button's words reach back into the gap after the magnifier by their indent or padding; the
    // scope's words take its start padding inside (the span clips for its ellipsis).
    expect(value(":lang(ur) :is(.el-titlerow__field, .el-titlerow__placeholder)", "margin-inline-start")).toBe("calc(var(--el-space-8) * -1)");
    expect(value(".el-titlerow__search", "gap")).toBe("var(--el-space-8)");
    expect(value(":lang(ur) .el-titlerow__field", "text-indent")).toBe("var(--el-space-8)");
    expect(value(":lang(ur) :is(.el-titlerow__placeholder, .el-titlerow__scope > span)", "padding-inline-start")).toBe("var(--el-space-8)");
    expect(value(".el-titlerow__scope", "padding-inline")).toBe("var(--el-space-8) var(--el-space-2)");
    expect(value(":lang(ur) .el-titlerow__scope", "padding-inline-start")).toMatch(/^0(px)?$/);
    expect(value(":lang(ur) .el-titlerow__scope", "font-size")).toBe("var(--el-text-urdu-caption-size)");
    // The field is never shorter than the face's line: a field's own height follows the system face's line otherwise.
    expect(resolve(value(":lang(ur) .el-titlerow__field", "min-block-size"))).toBeCloseTo(faceLine(CAPTION), 3);
    // The scope chip is an Urdu chip's height (D4 §3: the caption line), inside the box; its words keep the face's whole
    // line and reach past the chip by as much above as below.
    const [chipBlock] = sides(value(":lang(ur) .el-titlerow__scope", "padding-block"));
    const reach = resolve(value(":lang(ur) .el-titlerow__scope > span", "margin-block"));
    const chip = faceLine(CAPTION) + 2 * reach + 2 * chipBlock;
    expect(chip).toBeCloseTo(px("--el-text-urdu-caption-line"), 3);
    expect(chip).toBeLessThanOrEqual(resolve(value(":root:lang(ur)", "--el-desktop-search-height")) - 2 * px("--el-border-hairline"));
    expect(reach).toBeLessThan(0);
    // Beside that chip the field is narrower: its clear button (the field's own, at its end) keeps a gap from the words,
    // a small one, so a short word still fits the field at the box's widest without scrolling.
    const clear = resolve(value(":lang(ur) .el-titlerow__field::-webkit-search-cancel-button", "margin-inline-start"));
    expect(clear).toBeGreaterThanOrEqual(px("--el-space-4"));
    expect(clear).toBeLessThanOrEqual(px("--el-space-8"));
  });

  it("draws the command palette's field on the field face's line at its size, the same empty or typed", () => {
    const palette = ":lang(ur) .el-palette .palette-input";
    expect(value(palette, "font-family")).toBe(FIELD_FONT);
    expect(value(palette, "line-height")).toBe("normal");
    expect(value(`${palette}::placeholder`, "line-height")).toBe("normal");
    const [block] = sides(value(palette, "padding-block"));
    expect(resolve(value(palette, "min-block-size"))).toBeCloseTo(faceLine(px("--el-text-title-s-size")) + 2 * block, 3);
    expect(value(palette, "text-indent")).toBe("var(--el-space-8)");
    expect(value(palette, "margin-inline-start")).toBe("calc(var(--el-space-8) * -1)");
    expect(value(".el-palette .palette-field", "gap")).toBe("var(--el-space-8)");
    // From the title row (v2's), at the desktop body size, with no padding of its own.
    const row = ":lang(ur) .el-palette--row .palette-input";
    expect(block).toBe(0);
    expect(value(row, "padding-block")).toBe("");
    expect(resolve(value(row, "min-block-size"))).toBeCloseTo(faceLine(px("--el-desktop-text-body-size")), 3);
    // It reaches over its row by as much above as below, no more than a tall word leaves free.
    const reach = resolve(value(row, "margin-block"));
    expect(-reach).toBeLessThanOrEqual((FIELD.ascent - TALLEST / BODY) * px("--el-desktop-text-body-size") + 4);
  });
});

describe("Urdu typed with the window in English", () => {
  const RTL = ":dir(rtl):not(:lang(ur))";

  it("gives a single-line field written right to left the Urdu field, at the Urdu body size", () => {
    const single = `:is(.el-input > input, input.el-input:not([type="date"]), .el-menu__search-field)${RTL}`;
    for (const property of ["font-family", "line-height", "block-size", "min-block-size", "padding-block", "text-indent"]) {
      expect(value(single, property), property).toBe(value(SINGLE, property));
    }
    expect(value(single, "font-size")).toBe("var(--el-text-urdu-body-size)");
    for (const property of ["margin-block", "margin-inline-start"]) {
      expect(value(`.el-input > input${RTL}`, property), property).toBe(value(":lang(ur) .el-input > input", property));
    }
    expect(value(`.el-input > input[type="password"]${RTL}`, "font-family")).toBe("var(--el-text-body-font)");
    for (const property of ["font-size", "min-block-size"]) {
      expect(value(`:is(input.el-input:not([type="date"]), .el-menu__search-field)${RTL}`, property), property).toBe(value(BORDERED, property));
    }
    expect(value(`input.el-input:not([type="date"])${RTL}`, "padding-inline-start")).toBe(value(':lang(ur) input.el-input:not([type="date"])', "padding-inline-start"));
    expect(value(`.el-menu__search-field${RTL}`, "padding-inline-start")).toBe(value(":lang(ur) .el-menu__search-field", "padding-inline-start"));
  });

  it("grows the title row's search box for it, and gives the palette's field the Urdu line", () => {
    // On the root: zoomed in, the rail's top and the panel's head keep the title row's height.
    expect(value(`:root:has(.el-titlerow__field:dir(rtl)):not(:lang(ur))`, "--el-desktop-search-height").replace(/\s/g, ""))
      .toBe(value(":root:lang(ur)", "--el-desktop-search-height").replace(/\s/g, ""));
    const field = `.el-titlerow__field${RTL}`;
    expect(value(field, "font-family")).toBe(FIELD_FONT);
    expect(value(field, "font-size")).toBe("var(--el-text-urdu-caption-size)");
    expect(value(field, "line-height")).toBe("normal");
    expect(value(field, "min-block-size")).toBe(value(":lang(ur) .el-titlerow__field", "min-block-size"));
    expect(value(field, "text-indent")).toBe(value(":lang(ur) .el-titlerow__field", "text-indent"));
    expect(value(field, "margin-inline-start")).toBe(value(":lang(ur) :is(.el-titlerow__field, .el-titlerow__placeholder)", "margin-inline-start"));
    for (const property of ["font-family", "line-height", "min-block-size", "padding-block", "text-indent", "margin-inline-start"]) {
      expect(value(`.el-palette .palette-input${RTL}`, property), property).toBe(value(":lang(ur) .el-palette .palette-input", property));
    }
    for (const property of ["min-block-size", "margin-block"]) {
      expect(value(`.el-palette--row .palette-input${RTL}`, property), property).toBe(value(":lang(ur) .el-palette--row .palette-input", property));
    }
  });

  it("gives a text area written right to left the Urdu body and the Urdu room", () => {
    const areas = `:is(.el-input > textarea, textarea.el-input, .el-box__field, .el-bubble__field, .el-line-editor)${RTL}`;
    // With the face that puts the words in the middle of their line, as the window in Urdu has it on its root.
    expect(value(areas, "font-family")).toBe('"EL Urdu Line", var(--el-text-urdu-body-font)');
    expect(value(areas, "font-size")).toBe("var(--el-text-urdu-body-size)");
    expect(value(areas, "line-height")).toBe("var(--el-text-urdu-body-line)");
    expect(value(`.el-input--area:has(> textarea:dir(rtl)):not(:lang(ur))`, "padding")).toMatch(/^0(px)?$/);
    expect(value(`:is(.el-input > textarea, textarea.el-input)${RTL}`, "padding")).toBe(value(AREAS, "padding"));
    expect(value(`.el-box__field${RTL}`, "padding")).toBe(value(":lang(ur) .el-box__field", "padding"));
    expect(value(`.el-box__field${RTL}`, "margin-inline")).toBe(value(":lang(ur) .el-box__field", "margin-inline"));
    expect(value(`:is(.el-bubble__field, .el-line-editor)${RTL}`, "padding-block")).toBe(value(":lang(ur) .el-bubble__field", "padding-block"));
    expect(value(`:is(.el-bubble__field, .el-line-editor)${RTL}`, "padding-block")).toBe(value(".el-line-editor:lang(ur)", "padding-block"));
  });

  it("keeps those rules apart, and only for words written right to left outside Urdu", () => {
    const fields = /el-input|el-menu__search-field|el-titlerow|palette-input|el-box__field|el-bubble__field|el-line-editor/;
    const rtl = rules.filter((r) => r.selectorText.includes(":dir(rtl)") && fields.test(r.selectorText));
    expect(rtl.length).toBeGreaterThanOrEqual(12);
    for (const rule of rtl) {
      // One selector per rule: an engine without :dir() drops only these, never an Urdu rule beside them.
      expect(selectors(rule.selectorText), rule.selectorText).toHaveLength(1);
      expect(rule.selectorText).toMatch(/:not\(:lang\(ur\)\)$/);
    }
  });
});
