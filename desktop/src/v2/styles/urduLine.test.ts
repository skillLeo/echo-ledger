// Where Urdu words stand in buttons, pills, tabs, menus and rows. A line's words stand where the face of the SPACE has
// its baseline, and the Nastaliq has no space of its own, so the computer's own face set it and the tall letters stood
// 4 px too high, over the upper edge of the button. "EL Urdu Line" (scripts/urduLine.mjs) is a face for the space alone,
// first in every list of Urdu words. The numbers must stand in the font file: a Mac's web view does not read them from
// the css (ascent-override).
import { describe, expect, it } from "vitest";
import { readFileSync, readdirSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { gainsOf, lineOf } from "../../../scripts/urduLine.mjs";

const here = dirname(fileURLToPath(import.meta.url)), src = join(here, "..", "..");
const css = (...path: string[]) => readFileSync(join(src, ...path), "utf8").replace(/\/\*[\s\S]*?\*\//g, "");
const font = (name: string) => readFileSync(join(src, "assets", "fonts", name));
const v2 = css("v2", "styles", "v2.css"), classicForms = css("v2", "styles", "classicForms.css"), tokens = css("tokens.css");
const px = (name: string) => Number(new RegExp(`${name}:\\s*([\\d.]+)px;`).exec(tokens)![1]);

/** How far down its line the words' baseline stands, in px. */
const baseline = (file: string, size: number, line: number) => { const { up, down } = lineOf(font(file)); return line / 2 + ((up[0] - down[0]) / 2) * size; };

// Measured in both engines, in parts of the letter's size above and below the baseline: "کریں" and "سائن اِن".
const TALL = [1.69, 0.35], SHORT = [1.2, 0.35];
/** The middle of a word's ink over its baseline. */
const over = ([above, below]: number[]) => (above - below) / 2;

describe("where Urdu words stand in their line", () => {
  const SIZES = [["body", 16, 30], ["caption", 14, 28], ["title-s", 16, 30], ["title-m", 20, 40], ["title-l", 24, 44]] as const;

  it.each(SIZES)("a word with a tall stroke stands a little over the middle, one without a little under it (%s)", (name, size, line) => {
    expect([px(`--el-text-urdu-${name}-size`), px(`--el-text-urdu-${name}-line`)]).toEqual([size, line]);
    const foot = baseline("urdu-line.ttf", size, line);
    const both = (foot - over(TALL) * size + foot - over(SHORT) * size) / 2;
    // On the computer's own face the two stood 0.14 of the size over it, the tall ones past the button's edge.
    expect(Math.abs(both - line / 2)).toBeLessThanOrEqual(size / 10);
  });

  it("the baseline of a label is a whole pixel, 25 of its 30, so that both engines put the words on the same one", () => {
    expect(baseline("urdu-line.ttf", 16, 30)).toBe(25);
  });

  it("the style sheets that use that face load it, for the space alone", () => {
    for (const sheet of [v2, classicForms, css("styles.css").replaceAll("./assets/", "../../assets/")]) {
      const face = [...sheet.matchAll(/@font-face \{([^}]*)\}/g)].map((m) => m[1]).filter((one) => one.includes('"EL Urdu Line"'));
      expect(face).toHaveLength(1);
      expect(face[0]).toContain('url("../../assets/fonts/urdu-line.ttf")');
      expect(face[0]).toMatch(/unicode-range: U\+0020;/);
      expect(face[0]).not.toContain("-override");
    }
  });

  it("every list of Urdu words starts with a face that says where they stand", () => {
    // The rules that keep the computer's own face first: names in Latin letters, which it draws, counts and keys (the
    // next test), Urdu in an English window, and a pill's problem.
    const LATIN = [/:dir\(ltr\)/, /^\.el-root:lang\(ur\) :is\(\.el-titlerow__keys,/, /^\.el-root:where\(:not\(:lang\(ur\)\)\) \[lang="ur"\]$/, /^\.el-pill-problem \.el-pill-warning__text:lang\(ur\), \.el-pill-problem > \.el-button:lang\(ur\)$/];
    // Urdu words on an English page keep that page's line; the rule after it is the Urdu window's own.
    const BOTH: Record<string, string> = {
      '.el-root .el-people [lang="ur"]': '.el-root .el-people:lang(ur) [lang="ur"]',
      ".el-root .el-doubt-note__heard:lang(ur)": ".el-root:lang(ur) .el-doubt-note__heard:lang(ur)",
    };
    for (const [name, least] of [["v2/styles/v2.css", 4], ["v2/styles/classicForms.css", 4], ["v2/people/people.css", 2], ["v2/components/checkMark.css", 2], ["v2/assist/screenHelp/projectChange.css", 2]] as const) {
      const rules = [...css(name).matchAll(/([^{}]+)\{([^{}]*)\}/g)].map(([, selector, body]) => ({ selector: selector.trim(), body }))
        .filter(({ body }) => /font-family:[^;]*var\(--el-(?:[\w-]*urdu[\w-]*-font|font-family-urdu)\)/.test(body));
      expect(rules.length, name).toBeGreaterThanOrEqual(least);
      rules.forEach(({ selector, body }, at) => {
        if (LATIN.some((one) => one.test(selector))) return;
        if (BOTH[selector]) return expect(rules[at + 1]?.selector).toBe(BOTH[selector]);
        expect(body, `${name} ${selector}`).toMatch(/font-family: "(EL Urdu Line|Noto Nastaliq Urdu Field)", var\(/);
      });
    }
  });

  it("a count, a key, a clock and an address, which take their face from the words around them, leave that line out", () => {
    const list = /\.el-root:lang\(ur\) :is\((\.el-titlerow__keys,[^{]*)\) \{ font-family: var\(--el-text-urdu-body-font\); \}/.exec(v2)?.[1].split(/,\s*(?![^(]*\))/) ?? [];
    for (const one of [".el-lib-tabs__count", ".el-list-section__count", ".el-people-tools .el-chip__count", ".el-screens-mark", ".el-home-strip__time", ".el-profile__email", ".el-menu__step-value"]) expect(list).toContain(one);
    // Every key hint of the app that has no face of its own.
    const screens = readdirSync(join(src, "v2"), { recursive: true, encoding: "utf8" }).filter((name) => name.endsWith(".tsx") && !name.endsWith(".test.tsx"));
    const keys = new Set(screens.flatMap((name) => [...readFileSync(join(src, "v2", name), "utf8").matchAll(/<kbd className="([\w-]+)/g)].map((m) => m[1])));
    expect([...keys]).toEqual(expect.arrayContaining(["el-menu__shortcut", "el-pill-menu__key", "el-titlerow__keys"]));
    for (const key of keys) {
      const own = [...v2.matchAll(new RegExp(`^\\.${key} \\{([^}]*)\\}`, "gm"))].map((m) => m[1]).join(" ");
      if (/font(-family)?: inherit/.test(own)) expect(list.filter((one) => one === `.${key}` || one.startsWith(`.${key}:is(kbd`)), key).toHaveLength(1);
    }
    // At a menu row's end there can be words too: "دستیاب نہیں" (Not available) stands on the line of "30 دن" beside it.
    expect(list).toContain(".el-menu__shortcut:is(kbd, .el-num)");
  });

  it("the Urdu lines of a settings note stand on Urdu's own line, although the box around them says \"auto\" and has no words of its own", () => {
    // The box counts as left to right then, and takes the face of the Latin names (:dir(ltr)).
    expect(v2).toContain('.el-root:lang(ur) .el-group__note > [dir="rtl"] { font-family: "EL Urdu Line", var(--el-text-urdu-body-font); }');
    expect(css("v2", "settings", "pages", "rows.tsx")).toContain('className="el-group__note el-caption el-secondary" dir="auto">{linesInTheirDirection(footer)}');
  });

  it("in an English window a word of Urdu, as the choice \"اردو\", keeps the line of the English words beside it", () => {
    const urdu = v2.indexOf('.el-root [lang="ur"] {'), english = v2.indexOf('.el-root:where(:not(:lang(ur))) [lang="ur"] {');
    // As strong as the Urdu rule, so it must come after it.
    expect(english).toBeGreaterThan(urdu);
    expect(v2.slice(english, v2.indexOf("}", english))).toContain("font-family: var(--el-text-urdu-body-font)");
  });

  it("the classic design keeps its own list: its sheet loads the face, for the call window, and names it nowhere", () => {
    expect(css("styles.css")).toMatch(/:root:lang\(ur\) \{[^}]*"EL Nastaliq"/);
    expect(css("styles.css").replace(/@font-face \{[^}]*\}/g, "")).not.toContain("EL Urdu Line");
  });

  it("a tick box, a radio and a switch stand on the middle of the words beside them", () => {
    const top = (selector: string) => {
      const rule = v2.split("\n").find((line) => line.startsWith(`:lang(ur) .el-check-row > ${selector} {`))!;
      return [...rule.matchAll(/var\((--el-space-\d+)\)/g)].reduce((all, [, name]) => all + px(name), 0);
    };
    const words = baseline("urdu-line.ttf", 16, 30) - ((over(TALL) + over(SHORT)) / 2) * 16;
    const own = px("--el-space-2");
    expect(Math.abs(top(".el-check") + 8 - words)).toBeLessThanOrEqual(1);
    expect(Math.abs(top(":is(.el-check-box, .el-toggle)") + own + 8 - words)).toBeLessThanOrEqual(1);
    expect(Math.abs(top(":is(.el-check-box, .el-toggle)") + 10 - words)).toBeLessThanOrEqual(1);
  });
});

describe("what lies beside Urdu words", () => {
  const rule = (sheet: string, selector: string) => sheet.split("\n").find((line) => line.startsWith(`${selector} {`)) ?? "";
  const space = (body: string) => px(/var\((--el-space-\d+)\)/.exec(body)?.[1] ?? "none");

  it("a field's focus ring stays clear of the label over it", () => {
    // The ring lies 4 px outside the frame; the last letter of "نام" reaches 6 px under its line.
    expect(space(rule(v2, ":lang(ur) .el-field"))).toBeGreaterThan(4 + 6);
    expect(space(rule(classicForms, '[data-design="v2"] :is(.sheet, .sign-in, .pairing) .field:lang(ur)'))).toBeGreaterThan(4 + 6);
  });

  it("the sign-in card stands whole in the smallest window, 620 px high", () => {
    // Its ten parts and the card's own edges are 493 px high in both engines; the page keeps 24 px over and under the card.
    const between = space(rule(classicForms, '[data-design="v2"] .gate :is(.sign-in, .pairing):lang(ur)'));
    expect(493 + 9 * between + 2 * 24).toBeLessThanOrEqual(620);
  });

  it("the tick box of the sign-in page goes down to its words", () => {
    const words = baseline("urdu-line.ttf", 16, 30) - ((over(TALL) + over(SHORT)) / 2) * 16;
    expect(Math.abs(space(rule(classicForms, '[data-design="v2"] .sign-in-accept > input:lang(ur)')) + 8 - words)).toBeLessThanOrEqual(1);
  });

  // How far each of the pill's two words reaches over its foot and under it, measured in both engines, in parts of the letter's size.
  it.each([
    ["نظر آتا ہے", ".share-toggle-label", 1.11, 0.46],
    ["نجی", ".share-toggle--private .share-toggle-label", 1.3, 0.35],
  ])("the pill in the title row has as much room under %s as over it", (_, selector, over, under) => {
    const up = space(rule(v2, `:lang(ur) .main-share-toggle ${selector}`)) / 2;
    const foot = 16 - 14 - up + baseline("urdu-line.ttf", 14, 28);
    expect(Math.abs(foot - over * 14 - (32 - foot - under * 14))).toBeLessThanOrEqual(2);
  });

  it("the line at the window's foot, and the small button in it, hold their words: no tail reaches the window's edge", () => {
    const height = (selector: string) => px(new RegExp(`${selector.replace(/[.()]/g, "\\$&")} \\{[^}]*height: var\\((--el-[\\w-]+)\\)`).exec(v2)?.[1] ?? "none");
    const row = height(":lang(ur) .main-share"), button = height(":lang(ur) .main-share .share-line-action");
    // "سکتے" reaches 1.86 of the letter's size over its foot, "آپ" 0.5 under it; 1 px is the border over the line.
    const foot = 1 + (row - 1 - 28) / 2 + baseline("urdu-line.ttf", 14, 28);
    expect(foot - 1 - 1.86 * 14).toBeGreaterThanOrEqual(2);
    expect(row - foot - 0.5 * 14).toBeGreaterThanOrEqual(2);
    // "شیئر چیک چلائیں", the longest word of its button: 1.46 over, 0.43 under.
    expect(button - (1.46 + 0.43) * 14).toBeGreaterThanOrEqual(4);
    expect(button).toBeLessThan(row);
  });

  it("the panel's rows are 36 px high on both systems, so the chosen one's grey row holds its words", () => {
    const row = rule(v2, ":lang(ur) .el-shell--nav .el-panel .el-nav-item");
    expect([...row.matchAll(/var\((--el-space-\d+)\)/g)].reduce((all, [, name]) => all + px(name), 0)).toBe(36);
    // The height of a button or a field does not say it: the main window sets both to English's 32 px.
    expect(row).not.toMatch(/--el-component-(button|field)-height/);
    expect(px("--el-desktop-panel-item-height")).toBeLessThan(36);
  });

  it("the row over the projects holds \"تمام پروجیکٹس\" with as much room under it as over it", () => {
    const row = px(/min-block-size: var\((--el-[\w-]+)\)/.exec(rule(v2, ":lang(ur) .el-pv2-all"))?.[1] ?? "none");
    const [, up, back] = /margin-block-start: calc\(var\((--el-space-\d+)\) - var\((--el-space-\d+)\)\)/.exec(rule(v2, ":lang(ur) .el-pv2-all .el-pv2-row__name"))!;
    // The name keeps 16 px over its line and 8 under it for its ink, and gives back the 8 under it in its margin.
    const above = px(up) - px(back), box = 16 + 28 + 8;
    const foot = (row - (above + box - 8)) / 2 + above + 16 + baseline("urdu-line.ttf", 14, 28);
    // Measured in bold in both engines: 29.3 px over its foot and 9.3 under it at most.
    expect(foot - 29.3).toBeGreaterThan(0);
    expect(row - foot - 9.3).toBeGreaterThan(0);
    expect(Math.abs(foot - 29.3 - (row - foot - 9.3))).toBeLessThanOrEqual(2);
  });

  // Controls with words of 14/28. How far a word reaches over its foot and under it, in px at 14: the more of both engines.
  const HIGH = px("--el-component-pill-height-urdu"), FOOT = baseline("urdu-line.ttf", 14, 28), CAPTION = "font-size: var(--el-text-urdu-caption-size); line-height: var(--el-text-urdu-caption-line);";
  const SMALL = ":lang(ur) .el-shell--nav :is(.el-button--sm:not(.el-button--icon), .el-recording__actions .el-button)";
  // The one rule that lowers words.
  const LOWERED = v2.split("\n").find((line) => line.startsWith(":lang(ur) :is(") && line.includes("> span:not(.el-icon) { position: relative; inset-block-start:")) ?? "";
  const smallFoot = () => {
    const [, one, two, under] = /padding-block: calc\(var\((--el-space-\d+)\) \+ var\((--el-space-\d+)\)\) var\((--el-space-\d+)\)/.exec(rule(v2, SMALL)) ?? [];
    const above = px(one ?? "none") + px(two ?? "none");
    return { foot: 1 + above + FOOT, height: 1 + above + 28 + px(under ?? "none") + 1 };
  };

  it("a small button is as high as a control, and \"شروع کریں\" has as much room over it as under it", () => {
    const { foot, height } = smallFoot();
    expect(height).toBe(HIGH);
    expect(Math.abs(foot - 24.4 - (height - foot - 5.9))).toBeLessThanOrEqual(2);
  });

  it("a choice and a chosen value hold the tallest words they have", () => {
    const high = v2.split("\n").find((line) => line.startsWith(":lang(ur) .el-shell--nav :is(") && line.includes("min-block-size: var(--el-component-pill-height-urdu)"))!;
    const small = v2.split("\n").find((line) => line.startsWith(":lang(ur) .el-shell--nav :is(") && line.includes(CAPTION))!;
    for (const one of [".el-segmented__item", ".el-select__control"]) expect(high).toContain(one);
    // The choice "اردو" has a language of its own, and with it a size of its own.
    for (const one of [".el-segmented__item,", '.el-segmented__item [lang="ur"]', ".el-select__value"]) expect(small).toContain(one);
    const foot = (HIGH - 28) / 2 + FOOT;
    // "12 گھنٹے" stands in the choice's grey frame, 2 px round it; "کچھ نہیں" in the frame of its field.
    expect(foot + 2 - 30).toBeGreaterThan(0);
    expect(foot - 28).toBeGreaterThan(0);
    expect(HIGH - foot - 4.8).toBeGreaterThan(0);
  });

  it("the recording page's actions hold \"ایکسپورٹ\", the tallest word of a button, and the dots under \"کاپی\"", () => {
    expect(rule(v2, ":lang(ur) .el-recording__actions :is(.el-button, .el-split__main)")).toContain(CAPTION);
    const [, whole, half] = /inset-block-start: calc\(var\((--el-space-\d+)\) - var\((--el-space-\d+)\) \/ 2\);/.exec(LOWERED) ?? [];
    const lower = px(whole ?? "none") - px(half ?? "none") / 2;
    const { foot, height } = smallFoot(), copy = (HIGH - 28) / 2 + FOOT;
    // Clear of the button's border, which is 1 px.
    expect(foot + lower - 30.3).toBeGreaterThan(1);
    expect(height - foot - lower - 3.5).toBeGreaterThan(1);
    // Copy, "WhatsApp پر بھیجیں" and a shared page's Find have no letter so tall: their words are not lowered.
    expect(copy - 16).toBeGreaterThan(1);
    expect(HIGH - copy - 7.8).toBeGreaterThan(2);
    expect(LOWERED).toContain(":is(.el-recording__actions > .el-menu-anchor:not(.el-split) > .el-button,");
    expect(LOWERED.match(/\.el-recording__actions/g)).toHaveLength(1);
    expect(LOWERED).not.toContain(".el-split__main");
  });

  it("only the buttons that say one of the tallest words lower them: \"کاپی\" and \"شروع کریں\" beside them keep their room", () => {
    // Home: "Capture audio playing now" is the second button of its card. Tools: Dictation and Captions are the last two cards.
    expect(LOWERED).toContain(".el-record__actions > .el-button + .el-button,");
    expect(LOWERED).toContain(".el-live-card:nth-last-child(-n + 2) .el-button)");
    expect(LOWERED).not.toMatch(/\.el-record__actions[,)]|\.el-live-card[,) ]/);
    const { foot, height } = smallFoot();
    for (const [up, down] of [[24.8, 7.8], [24.8, 6.3]]) {
      expect(foot - up).toBeGreaterThan(2);
      expect(height - foot - down).toBeGreaterThan(2);
    }
  });

  it("a row of Tools keeps its title \"ڈکٹیشن\" clear of the line over it", () => {
    // Measured in bold in both engines: 37 px over its foot. The line's own foot is where the words stand.
    expect(space(rule(v2, ":lang(ur) .el-live-card")) + baseline("urdu-line.ttf", 16, 30) - 37).toBeGreaterThan(2);
  });

  it("the large buttons of a window, a card and an empty page hold \"اپ گریڈ کریں\" and \"کال نوٹس لکھیں\"", () => {
    const [head, body] = v2.split("\n").map((line, at, all) => [line, all[at + 1]]).find(([line]) => line.startsWith(":lang(ur) .el-shell--nav :is(.el-dialog__actions,"))!;
    for (const one of [".el-dialog__actions", ".el-empty__action", ".el-plan-card__actions", ".el-profile__actions", ".el-help__sent", ".el-prose"]) expect(head).toContain(one);
    expect(head).toContain(".el-button:not(.el-button--sm, .el-button--icon) {");
    const sum = (text: string | undefined) => [...(text ?? "").matchAll(/var\((--el-space-\d+)\)/g)].reduce((all, [, name]) => all + px(name), 0);
    const height = sum(/min-block-size: ([^;]*);/.exec(body)?.[1]), above = sum(/padding-block: (calc\([^;]*?\)\)) /.exec(body)?.[1]), under = sum(/padding-block: calc\([^;]*?\)\) ([^;]*);/.exec(body)?.[1]);
    // The line stands in the middle of what border and padding leave; its foot is where the words stand. At 16 px.
    const foot = 1 + above + (height - 2 - above - under) / 2 - 15 + baseline("urdu-line.ttf", 16, 30);
    for (const [up, down] of [[29, 8.3], [30.8, 5.8], [30.5, 5.8]]) {
      expect(foot - up).toBeGreaterThan(1);
      expect(height - foot - down).toBeGreaterThan(1);
    }
    // "محفوظ کریں" (Save) and "منسوخ کریں" (Cancel): as much room over the words as under them.
    expect(Math.abs(foot - 27.5 - (height - foot - 5.8))).toBeLessThanOrEqual(2);
  });

  it("the payment windows' buttons are as high as a small button, and hold \"ادائیگی کی رسید شامل کریں\"", () => {
    const [above, under] = [...rule(classicForms, '[data-design="v2"] .sheet .flow-go > .btn:lang(ur)').matchAll(/calc\(var\((--el-space-\d+)\) - var\((--el-space-\d+)\) \/ 2\)/g)].map(([, whole, half]) => px(whole) - px(half) / 2);
    const foot = 1 + above + FOOT, height = above + 28 + under + 2;
    expect(height).toBe(HIGH);
    expect(Math.abs(foot - 26.7 - (height - foot - 5.1))).toBeLessThanOrEqual(2);
    expect(foot - 26.7).toBeGreaterThan(2);
  });

  it("a chip holds \"پروجیکٹس\"", () => {
    const body = rule(v2, ":lang(ur) button.el-chip");
    const height = [.../min-block-size: calc\(([^;]*)\);/.exec(body)![1].matchAll(/var\((--el-space-\d+)\)/g)].reduce((sum, [, name]) => sum + px(name), 0);
    // Nothing but its border over and under the line, so "Pro" and "3" stand in the middle as well.
    expect(body).not.toContain("padding");
    expect(rule(v2, ":lang(ur) .el-chip")).toContain("padding-block: 0;");
    const foot = height / 2 - 14 + FOOT;
    expect(foot - 27.3).toBeGreaterThan(0);
    expect(height - foot - 4.8).toBeGreaterThan(2);
  });

  it("a badge holds \"نہ پڑھی گئی\"", () => {
    const all = v2.split("\n").filter((line) => line.startsWith(":lang(ur) .el-badge {")).join(" ");
    const height = [.../min-block-size: calc\(([^;]*)\);/.exec(all)![1].matchAll(/var\((--el-space-\d+)\)/g)].reduce((sum, [, name]) => sum + px(name), 0);
    const above = px(/padding-block-start: var\((--el-space-\d+)\)/.exec(all)?.[1] ?? "none");
    const foot = above + (height - above - 28) / 2 + FOOT;
    expect(foot - 27.5).toBeGreaterThan(0);
    expect(height - foot - 5).toBeGreaterThan(0);
  });

  it("a split button's words stand where a plain button's do: a Mac's own room for a button lies more under them than over them", () => {
    expect(rule(v2, ":lang(ur) .el-split > .el-split__main")).toContain("padding-block: 0;");
  });

  it("\"Pro\", \"3\" and \"1:35\" keep the middle of a badge, a small button and a tab: the room for Nastaliq's strokes would push them down", () => {
    expect(rule(v2, ":lang(ur) .el-badge:dir(ltr)")).toContain("padding-block-start: 0;");
    const latin = rule(v2, `${SMALL}:has(> [dir="ltr"])`);
    const both = [...latin.matchAll(/var\((--el-space-\d+)\)( \/ 2)?/g)].reduce((sum, [, name, half]) => sum + px(name) / (half ? 2 : 1), 0);
    // As much over the words as under them, and the button as high as before: 40 px.
    expect(latin).toMatch(/padding-block: calc\([^;]*\); \}$/);
    expect(1 + both + 28 + both + 1).toBe(smallFoot().height);
    // A count after a tab's name goes up by what the word's foot lies under the sans face's, 25 instead of 21 of 30 px. A name in
    // Latin letters ("Acme") stands on the sans face's line, and its count beside it.
    expect(rule(v2, ':lang(ur) .el-tab:not([dir="ltr"]) .el-tab__count')).toContain("position: relative; inset-block-end: var(--el-space-4);");
    expect(rule(v2, ":lang(ur) .el-tab__count")).not.toContain("position");
    expect(px("--el-space-4")).toBe(baseline("urdu-line.ttf", 16, 30) - 21);
  });

  it("a project icon shows the dots under its letters", () => {
    // "نپ" lost 3 px at the foot of the box that clips the letters.
    expect(space(rule(v2, ".el-project-icon__letters:dir(rtl)"))).toBeGreaterThanOrEqual(3);
  });
});

describe("the Nastaliq's bold", () => {
  it.each(["noto-nastaliq-urdu-arabic.woff2", "noto-nastaliq-urdu-field.woff2"])("tears no word: no letter of %s gets wider by more than half its size", (name) => {
    // The ھ of پڑھی gained 0.834 and left a hole as wide as a word space behind it.
    expect(Math.max(...gainsOf(font(name)))).toBeLessThanOrEqual(0.5);
  });
});
