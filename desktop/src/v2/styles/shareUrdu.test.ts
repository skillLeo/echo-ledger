// The Share window's field "Stops working" in Urdu (designer-1 #86), with the real style sheets in jsdom. WebKit and
// Chromium both cut a select's words at its own line and at its padding, and a first ک or گ goes past both: on the
// window's 28 px line "کبھی نہیں" (Never) lost the bar of its ک and read "لبھی", "1 گھنٹے میں" (In 1 hour) the strokes of
// its گ, and "کسی تاریخ پر…" (On a date…) the end of its ک; the lowest strokes were whole. The strokes' lengths are measured
// in both engines (scripts/urduFields.mjs says how); jsdom draws no letters.
import { afterAll, beforeAll, describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { lineOf } from "../../../scripts/urduLine.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const read = (...path: string[]) => readFileSync(join(here, ...path), "utf8");
const tokens = new Map([...read("..", "..", "tokens.css").matchAll(/(--[\w-]+):\s*(-?[\d.]+px);/g)].map((m) => [m[1], m[2]]));
/** jsdom leaves a length out when it holds a variable: each token in px as its number. */
const withTokens = (css: string) => css.replace(/var\((--[\w-]+)\)/g, (all, name: string) => tokens.get(name) ?? all);
/** "48px", "calc(48px + 2 * 1px)" → 48, 50. */
const px = (value: string) => {
  const sum = value.replace(/^calc\((.*)\)$/, "$1").replace(/px/g, "");
  expect(sum, value).toMatch(/^[\d.\s*+]+$/);
  return sum.split("+").reduce((total, part) => total + part.split("*").reduce((product, n) => product * Number(n), 1), 0);
};
let sheet: HTMLStyleElement;

beforeAll(() => {
  sheet = document.createElement("style");
  sheet.textContent = withTokens(`${read("..", "..", "styles.css")}\n${read("classicForms.css")}\n${read("v2.css")}`);
  document.head.appendChild(sheet);
}, 60_000);
afterAll(() => {
  sheet.remove();
  document.documentElement.removeAttribute("data-design");
  document.documentElement.removeAttribute("lang");
});

/** The field as a design ("": classic) and a language draw it, in a window of this class. */
const field = (design: "v2" | "", lang: "ur" | "en", window = "share-sheet") => {
  if (design) document.documentElement.setAttribute("data-design", design);
  else document.documentElement.removeAttribute("data-design");
  document.documentElement.lang = lang;
  document.body.innerHTML = `<div class="sheet-backdrop"><div class="sheet card ${window}"><select class="select"><option>x</option></select></div></div>`;
  const style = getComputedStyle(document.querySelector("select")!);
  return (name: string) => style.getPropertyValue(name);
};

const LETTERS = px(tokens.get("--el-text-urdu-caption-size")!);
/** At 16 px letters: the longest stroke over the words' foot, the deepest under it, and a first ک's before its word. */
const OVER = 35, UNDER = 14, BEFORE = 6;
/** "کسی تاریخ پر…", the longest of the six choices, drawn. */
const LONGEST = 76;

describe("Share's field \"Stops working\" in Urdu", () => {
  it("its line holds the longest stroke over the words and the deepest under them, and the field holds the line", () => {
    const of = field("v2", "ur");
    const line = px(of("line-height"));
    // Where the words' foot is in a line: both engines read it from the face of the space (scripts/urduLine.mjs).
    const face = lineOf(readFileSync(join(here, "..", "..", "assets", "fonts", "urdu-line.ttf")));
    const foot = line / 2 + ((face.up[0] - face.down[0]) / 2) * LETTERS;
    expect(foot).toBeGreaterThanOrEqual((OVER / 16) * LETTERS + 1);
    expect(line - foot).toBeGreaterThanOrEqual((UNDER / 16) * LETTERS + 1);
    expect(px(of("block-size")) - 2).toBe(line);
  });

  it("the words start far enough inside for a first ک, and the longest choice still fits before the arrow", () => {
    const of = field("v2", "ur");
    const before = px(of("text-indent"));
    expect(before).toBeGreaterThanOrEqual((BEFORE / 16) * LETTERS);
    // As far from the edge as in the windows' other fields.
    expect(px(of("padding-inline-start")) + before).toBe(12);
    // The arrow's 32 px at the end and the two borders; a select's own width doesn't count the room before its words.
    expect(px(of("min-inline-size")) - 2 - px(of("padding-inline-start")) - 32).toBeGreaterThanOrEqual(before + LONGEST);
  });

  it("changes nothing in English, in the classic design or in another window", () => {
    for (const of of [field("v2", "en"), field("", "ur"), field("", "en"), field("v2", "ur", "filing-sheet")]) {
      expect(of("line-height")).not.toBe("48px");
      expect(Number.parseFloat(of("text-indent") || "0")).toBe(0);
      expect(of("height")).toBe("36px");
      expect(of("block-size")).toBe("auto");
    }
  });
});
