// A name's box ends in an ellipsis, so it hides what stands outside of it, and Urdu letters do: a first ک starts up to
// 7.5 px before its box and climbs up to 11 px over it. Without that arm it is a ل: "کیپیٹل" read "لیپیٹل", another word.
// The computer draws an Urdu name in the same tall letters in an English window, on a lower line. So these boxes take
// room and give it back as a margin: the words stay where they are. Every number here was measured without that room in
// WebKit (a Mac's view) and Chromium (a Windows PC's), in an Urdu and an English window.
import { describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const read = (file: string) => readFileSync(join(here, "..", file), "utf8").replace(/\/\*[\s\S]*?\*\//g, "");
const css = read("styles/v2.css");
const tokens = readFileSync(join(here, "..", "..", "tokens.css"), "utf8");
const px = (name: string) => Number(new RegExp(`${name}:\\s*([\\d.]+)px;`).exec(tokens)![1]);

const rulesOf = (styles: string) => [...styles.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map(([, selector, body], at) => ({ at, selector: selector.trim().replace(/\s+/g, " "), body: body.replace(/\s+/g, " ") }));
const rules = rulesOf(css);
/** The one rule with this selector. */
const rule = (selector: string, from = rules) => {
  const found = from.filter((one) => one.selector === selector);
  expect(found, selector).toHaveLength(1);
  return found[0];
};
/** A length in px: "0", "var(--el-space-8)", "calc(-1 * var(--el-space-8))", "calc(var(--el-space-64) * 3 + var(--el-space-16))". */
const length = (value: string): number => value.replace(/^calc\((.*)\)$/, "$1").split(" + ").reduce((sum, part) => sum + part.split(" * ").reduce((all, one) => all * (/^var/.test(one) ? px(one.slice(4, -1)) : Number(one)), 1), 0);
const sides = (value: string) => {
  const [top, end = top, bottom = top, start = end] = value.match(/calc\((?:[^()]|\([^()]*\))*\)|var\([^)]*\)|[^\s]+/g)!.map(length);
  return { above: top, end, below: bottom, start };
};
const value = (body: string, name: string) => new RegExp(`(?:^|;) ?${name}: ([^;]+);`).exec(body)?.[1];
/** The room a rule gives on each side, all of it given back by the margin. */
const room = (selector: string, from = rules) => {
  const { body } = rule(selector, from);
  const inside = sides(value(body, "padding") ?? "none"), outside = sides(value(body, "margin") ?? "none");
  for (const side of ["above", "end", "below", "start"] as const) expect(outside[side] + inside[side], `${selector}: ${side}`).toBe(0);
  return inside;
};
const names = (list: string) => list.split(/,\s*(?![^(]*\))/).map((name) => name.trim());

const URDU = ":is(:lang(ur), :dir(rtl))", OTHER = ".el-root:where(:not(:lang(ur)))";

describe("an Urdu name in a window of another language", () => {
  const lists = rules.filter(({ selector }) => selector.startsWith(`${OTHER} :is(`) && selector.endsWith("):dir(rtl)")).map((one) => ({ ...one, names: names(one.selector.slice(`${OTHER} :is(`.length, -"):dir(rtl)".length)) }));
  const roomy = lists.find(({ body }) => /(^|;) ?padding: /.test(body)), quiet = lists.find(({ body }) => /pointer-events: none;/.test(body));

  it("has room for its letters wherever it is shortened: recordings, projects, tiles, rows, a list's choice", () => {
    const shortened = [...css.matchAll(/^((?:\.el-pv2-|\.el-rec-state|\.el-rec__|\.el-row__|\.el-select__value|\.el-nav-item--row )[^{]*)\{[^}]*text-overflow: ellipsis/gm)].flatMap(([, list]) => names(list));
    expect(shortened).toEqual(expect.arrayContaining([".el-pv2-row__name", ".el-pv2-tile__line", ".el-rec__title", ".el-row__title", ".el-row__meta-text", ".el-select__value", ".el-nav-item--row .el-nav-item__label"]));
    expect(shortened.filter((name) => !roomy?.names.includes(name))).toEqual([]);
    const { above, start, below } = room(roomy!.selector);
    expect(above).toBeGreaterThanOrEqual(7);
    expect(start).toBeGreaterThanOrEqual(5);
    expect(below).toBeGreaterThanOrEqual(2.2);
  });

  it("the second line of a recording's row, which holds them, has the same room", () => {
    expect(room(`${OTHER} .el-rec__meta:has(:dir(rtl))`)).toEqual(room(roomy!.selector));
  });

  it("takes no presses in that room, as in an Urdu window: it lies over the row above", () => {
    const urdu = rules.find(({ selector, body }) => /^:lang\(ur\) :is\(/.test(selector) && body.trim() === "pointer-events: none;")!;
    expect(quiet?.names).toEqual(expect.arrayContaining(names(urdu.selector.slice(":lang(ur) :is(".length, -1))));
    // Ask's choice of a project: 71 px of the field over it opened the list.
    expect(quiet?.names).toContain(".el-select__value");
  });

  it("no room under words of two lines: it would show the heads of a hidden third line", () => {
    const { at, selector, body } = rule(`${OTHER} :is(.el-row.el-row--meta-2 .el-row__meta-text, .el-row.el-row--title-2 .el-row__title):dir(rtl)`);
    expect(body.trim()).toBe("padding-block-end: 0; margin-block-end: 0;");
    // Three classes beat the list's two and an element, and it comes after the list.
    expect(selector).toContain(".el-row.el-row--meta-2 .el-row__meta-text");
    expect(at).toBeGreaterThan(roomy!.at);
    // Every row that takes two lines is in it.
    const two = [...css.matchAll(/^\.el-row--([\w-]+) \.el-row__([\w-]+) \{[^}]*line-clamp: 2/gm)].map(([, row, words]) => `.el-row.el-row--${row} .el-row__${words}`);
    expect(two).toHaveLength(2);
    for (const one of two) expect(selector).toContain(one);
  });

  it("inside a line of that language (\"Into کیپیٹل گروپ · 1 file received\") it has room above", () => {
    const { body } = rule(`${OTHER} .el-row__meta-text`);
    expect(length(value(body, "padding-block-start")!)).toBeGreaterThanOrEqual(5.5);
    expect(length(value(body, "margin-block-start")!)).toBe(-length(value(body, "padding-block-start")!));
  });

  it("the search's place (\"In: کیک اور کافی\") shows its last letter whole", () => {
    expect(room(`${OTHER} .el-titlerow__scope > span`).end).toBeGreaterThanOrEqual(4.4);
  });
});

describe("Urdu names in both windows", () => {
  it("a label on its chip: its first letter whole, the chip still takes the presses", () => {
    expect(room(".el-label-chip__name:dir(rtl)").start).toBeGreaterThanOrEqual(5.5);
    expect(rule(".el-label-chip__name:dir(rtl)").body).toContain("pointer-events: none;");
  });

  it("a project's letters in its square: whole at both sides, and the square keeps them in its middle", () => {
    const { body } = rule(".el-project-icon__letters:dir(rtl)");
    const inside = length(value(body, "padding")!);
    expect(inside).toBeGreaterThanOrEqual(4);
    expect(length(value(body, "margin-inline")!)).toBe(-inside);
  });

  it("the recordings' table: a title is whole, as wide as before, and gives its row no more to scroll", () => {
    const selector = `.el-table__title${URDU}`, { above, start, below } = room(selector), { body } = rule(selector);
    expect(above).toBeGreaterThanOrEqual(10.8);
    expect(start).toBeGreaterThanOrEqual(7.5);
    expect(below).toBeGreaterThanOrEqual(6.5);
    // The cell's own room under the title (its rule is written twice: the last one counts).
    const cell = rules.filter((one) => one.selector === ".el-table th, .el-table td").at(-1)!;
    expect(below).toBeLessThanOrEqual(sides(value(cell.body, "padding")!).below);
    expect(length(value(body, "max-inline-size")!)).toBe(length(value(rule(".el-table__title").body, "max-inline-size")!) + 2 * start);
    expect(body).toContain("pointer-events: none;");
  });

  it("the filters' list: its words are whole, a press chooses the row under the pointer, and the list scrolls no further", () => {
    const { above, start, below } = room(`.el-filter__label${URDU}`);
    expect(above).toBeGreaterThanOrEqual(9.4);
    expect(start).toBeGreaterThanOrEqual(6.5);
    expect(below).toBeGreaterThanOrEqual(4.7);
    expect(rule(`.el-filter__label${URDU}`).body).toContain("pointer-events: none;");
    // The room under the last row stays inside the list's own; in a pill's editor, which has none, the list takes it.
    expect(below).toBeLessThanOrEqual(sides(value(rule(".el-filter__options").body, "padding")!).below);
    expect(sides(value(rule(".el-fpill-editor .el-filter__options").body, "padding")!).below).toBe(0);
    const { body } = rule(`.el-fpill-editor .el-filter__options:has(.el-filter__label${URDU})`);
    expect(length(value(body, "padding-block-end")!)).toBe(below);
    expect(length(value(body, "margin-block-end")!)).toBe(-below);
  });

  it("a filter's pill in Urdu: its words end in the ellipsis in a box of their own, the button cuts nothing", () => {
    expect(rule(":lang(ur) .el-fpill__edit").body.trim()).toBe("overflow: visible;");
    expect(room(":lang(ur) .el-fpill__edit > bdi").above).toBeGreaterThanOrEqual(9.5);
    expect(rule(":lang(ur) .el-fpill__edit > bdi").body).toMatch(/display: block; overflow: hidden; text-overflow: ellipsis;.* pointer-events: none;/);
  });

  it("the import window: a file's name is whole, also at the edge of the list that scrolls it", () => {
    const { above, start, below } = room(`.el-import__file > span${URDU}`);
    expect(above).toBeGreaterThanOrEqual(8);
    expect(below).toBeGreaterThanOrEqual(5.5);
    const list = `.el-import__files:has(> .el-import__file > span${URDU})`;
    expect(room(list)).toEqual({ above, end: start, below, start });
    expect(length(value(rule(list).body, "max-block-size")!)).toBe(length(value(rule(".el-import__files").body, "max-block-size")!) + above + below);
  });

  it("messages people sent in: the sender's and a file's name", () => {
    const { above, start, below } = room(".el-submission__who > *, .el-submission__part-name");
    expect(above).toBeGreaterThanOrEqual(15);
    expect(start).toBeGreaterThanOrEqual(6.5);
    expect(below).toBeGreaterThanOrEqual(4.5);
  });

  it("the People page: a name on a card is whole at its edge, as wide as before, and is still cut only sideways", () => {
    const { body } = rule(".el-people-card__open", rulesOf(read("people/people.css")));
    const { start, end } = sides(value(body, "padding")!);
    expect(start).toBeGreaterThanOrEqual(8);
    expect(end).toBe(start);
    expect(length(value(body, "margin-inline")!)).toBe(-start);
    expect(length(value(body, "max-inline-size")!.replace("100% + ", ""))).toBe(2 * start);
    expect(body).toContain("overflow: clip visible; text-overflow: ellipsis;");
  });

  it("what was typed for the Assistant (\"What did they ask for?\"), four lines of it at most: the first and the last are whole", () => {
    const from = rulesOf(read("assistant/assistant.css"));
    expect(rule(".el-bubble__title", from).body).toContain("-webkit-line-clamp: 4; -webkit-box-orient: vertical; overflow: hidden;");
    const { above, start, below } = room(".el-bubble__title:dir(rtl)", from);
    expect(above).toBeGreaterThanOrEqual(5);
    expect(start).toBeGreaterThanOrEqual(6);
    expect(below).toBeGreaterThanOrEqual(1);
    // In an Urdu window the letters hang lower.
    const { at, body } = rule(".el-bubble__title:lang(ur):dir(rtl)", from);
    expect(at).toBeGreaterThan(rule(".el-bubble__title:dir(rtl)", from).at);
    expect(length(value(body, "padding-block-end")!)).toBeGreaterThanOrEqual(4);
    expect(length(value(body, "margin-block-end")!)).toBe(-length(value(body, "padding-block-end")!));
  });

  it("the account's circle in the rail takes the computer's own letters, as a project's square does", () => {
    const own = "font-family: var(--el-text-body-font);";
    expect(rule(":lang(ur) .el-project-icon__letters").body.trim()).toBe(own);
    // ".el-root" too: the circles' own rule is stronger than two classes.
    expect(rule(".el-root:lang(ur) .el-avatar--rail").body.trim()).toBe(own);
  });
});
