// Appearance › Density: Compact changes the open window through the design's own sheets. The switch is set as the app
// sets it, and each element is asked which of the sheets' density rules match it and what the last of them says.
import { afterEach, describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { applyPreferences, DEFAULT_PREFERENCES } from "../../lib/shell";

const src = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const read = (...path: string[]) => readFileSync(join(src, ...path), "utf8").replace(/\/\*[\s\S]*?\*\//g, "");
const v2 = read("v2", "styles", "v2.css"), people = read("v2", "people", "people.css"), tokens = read("tokens.css");

/** The density rules of a sheet: each selector with its declarations. */
const densityRules = (css: string) => [...css.matchAll(/([^{}]*\[data-density="compact"\][^{}]*)\{([^}]*)\}/g)].map((m) => ({ selector: m[1].trim(), body: m[2].trim() }));
const RULES = [...densityRules(v2), ...densityRules(people)];

/** A token's px, through the tokens it names. */
const px = (value: string): number => {
  const sum = value.trim().replace(/var\((--el-[\w-]+)\)/g, (_, name: string) => {
    const at = new RegExp(`${name}:\\s*([^;]+);`).exec(tokens)?.[1];
    if (!at) throw new Error(`no token ${name}`);
    return String(px(at));
  }).replace(/calc/g, "").replace(/(\d)px/g, "$1");
  if (!/^[\d\s.+*()-]+$/.test(sum)) throw new Error(`not a size: ${value}`);
  return sum.split("+").reduce((all, part) => all + part.replace(/[()]/g, "").split("*").reduce((x, n) => x * Number(n), 1), 0);
};

/** What Compact sets on an element: the last density rule that matches it and says `prop`. */
const compactValue = (el: Element, prop: string): string | null => {
  let found: string | null = null;
  for (const { selector, body } of RULES) {
    if (!el.matches(selector)) continue;
    const said = body.split(";").map((d) => d.split(":").map((x) => x.trim())).find(([name]) => name === prop)?.[1];
    if (said) found = said;
  }
  return found;
};

const root = document.documentElement;
afterEach(() => {
  document.body.innerHTML = "";
  delete root.dataset.design;
  root.lang = "en";
  applyPreferences(DEFAULT_PREFERENCES);
});
const compact = (html: string, { design = true, lang = "en" } = {}) => {
  if (design) root.dataset.design = "v2";
  root.lang = lang;
  applyPreferences({ ...DEFAULT_PREFERENCES, density: "compact" });
  document.body.innerHTML = html;
  return (selector: string) => document.querySelector(selector)!;
};

const ROWS = '<ul><li id="settings" class="el-row el-row--compact"></li><li id="home" class="el-row"></li><li id="library" class="el-row el-row--library"></li><li id="note" class="el-row el-row--compact el-row--note"></li></ul>';
const SIDEBAR = '<div class="el-shell el-shell--nav"><div class="el-panel"><div class="el-panel__body"><button id="place" class="el-nav-item el-nav-item--row"></button><button id="all" class="el-pv2-all"></button><button id="project" class="el-pv2-row__main"></button><button id="recording" class="el-pv2-rec__hit"></button></div></div></div>';
const PEOPLE = '<div class="el-people"><div class="el-people-grid"><div class="el-people-card"></div></div><div class="el-people-rows"><div class="el-people-row"></div><div class="el-people-fact"></div></div></div>';

describe("Compact in the new design", () => {
  it("rows of settings, of Home and of the lists are clearly lower", () => {
    const at = compact(ROWS);
    // As they are in Comfortable: 44, 56 and 72.
    expect(px(compactValue(at("#settings"), "min-block-size")!)).toBe(36);
    expect(px(compactValue(at("#home"), "min-block-size")!)).toBe(44);
    expect(px(compactValue(at("#home"), "padding-block")!)).toBe(4);
    expect(px(compactValue(at("#library"), "min-block-size")!)).toBe(56);
    // A sentence between the rows keeps its room.
    expect(compactValue(at("#note"), "padding-block")).toBeNull();
  });

  it("the sidebar's rows are lower, each kind of them, and its parts closer", () => {
    const at = compact(SIDEBAR);
    for (const id of ["#place", "#all", "#project", "#recording"]) expect(px(compactValue(at(id), "min-block-size")!), id).toBe(28);
    expect(px(compactValue(at(".el-panel__body"), "gap")!)).toBe(4);
  });

  it("People's cards and lines are closer", () => {
    const at = compact(PEOPLE);
    expect(px(compactValue(at(".el-people-grid"), "gap")!)).toBe(12);
    expect(px(compactValue(at(".el-people-card"), "gap")!)).toBe(8);
    expect(px(compactValue(at(".el-people-rows"), "gap")!)).toBe(4);
    expect(px(compactValue(at(".el-people-row"), "padding-block")!)).toBe(8);
    expect(px(compactValue(at(".el-people-fact"), "min-block-size")!)).toBe(56);
  });

  it("nothing pressed is lower than 28 px", () => {
    const heights = RULES.flatMap((r) => [...r.body.matchAll(/min-block-size:\s*([^;]+)/g)].map((m) => [r.selector, px(m[1])] as const));
    expect(heights.length).toBeGreaterThan(5);
    for (const [selector, height] of heights) expect(height, selector).toBeGreaterThanOrEqual(28);
  });

  it("Urdu keeps its line height everywhere, its sidebar, and room over and under a row's words", () => {
    for (const { selector, body } of RULES) expect(body, selector).not.toMatch(/line-height|font/);
    let at = compact(SIDEBAR, { lang: "ur" });
    for (const id of ["#place", "#all", "#project", "#recording"]) expect(compactValue(at(id), "min-block-size"), id).toBeNull();
    expect(compactValue(at(".el-panel__body"), "gap")).toBeNull();
    at = compact(ROWS, { lang: "ur" });
    expect(px(compactValue(at("#settings"), "min-block-size")!)).toBe(40);
    expect(px(compactValue(at("#settings"), "padding-block")!)).toBe(4);
    // Home's rows and the lists': the padding stays Comfortable's, only the least height is lower.
    expect(compactValue(at("#home"), "padding-block")).toBeNull();
    expect(px(compactValue(at("#home"), "min-block-size")!)).toBe(44);
  });
});

describe("what Compact leaves alone", () => {
  it("a window without the new design's mark: Classic, and the small windows of a call", () => {
    const at = compact(ROWS + SIDEBAR + PEOPLE, { design: false });
    for (const el of document.querySelectorAll("body *")) {
      expect(RULES.filter((r) => el.matches(r.selector)).map((r) => r.selector), el.id || el.className).toEqual([]);
    }
    expect(at("#settings")).not.toBeNull();
    for (const { selector } of RULES) expect(selector).toMatch(/^:root\[data-design="v2"\]\[data-density="compact"\] /);
  });

  it("Comfortable: none of the rules apply", () => {
    compact(ROWS + SIDEBAR + PEOPLE);
    applyPreferences(DEFAULT_PREFERENCES);
    for (const el of document.querySelectorAll("body *")) expect(RULES.some((r) => el.matches(r.selector)), el.id || el.className).toBe(false);
  });
});
