// The frame's styles take every colour, size and time from the tokens, and every token they name exists.
import { readdirSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";

const here = dirname(fileURLToPath(import.meta.url));
const [adjust, pages, strip, side] = [join(here, "../adjust"), join(here, "../pages"), join(here, "../strip"), join(here, "../side")];
const css = [join(here, "frame.css"), join(adjust, "adjust.css"), join(pages, "pages.css"), join(strip, "strip.css"), join(side, "side.css")].map((f) => readFileSync(f, "utf8")).join("\n").replace(/\/\*[\s\S]*?\*\//g, "");

describe("the frame's styles", () => {
  it("have no raw colour and no raw size or time", () => {
    // "0s" is a size of nothing, as 0 is.
    const raw = css.match(/#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(|(?<![\w.-])(?!0s\b)\d*\.?\d+(?:px|r?em|ch|d?v[hw]|vmin|vmax|pt|m?s)\b/gi) ?? [];
    expect(raw).toEqual([]);
    for (const name of css.match(/:\s*(?:white|black|red|green|gr[ae]y|orange|yellow)\b/gi) ?? []) expect.fail(`a raw colour: ${name}`);
  });

  it("name only tokens that exist", () => {
    const known = readFileSync(join(here, "../../tokens.css"), "utf8") + readFileSync(join(here, "../captions.css"), "utf8") + readFileSync(join(here, "../cards/cards.css"), "utf8") + css;
    const used = new Set([...css.matchAll(/var\((--[\w-]+)/g)].map((m) => m[1]));
    expect(used.size).toBeGreaterThan(40);
    expect([...used].filter((name) => !new RegExp(`${name}\\s*:`).test(known))).toEqual([]);
  });

  it("never cut off the reason of a button in a low window's strip", () => {
    expect(css).toMatch(/\.mdf\[data-strip="row"\] \.mdf-strip-cards \{[^}]*overflow: visible/);
  });

  it("bring a card after a call whole into sight, above the fade at the end of the page", () => {
    expect(css).toMatch(/^\.mdp-learned \{ scroll-margin-block: var\(--el-space-16\); \}/m);
  });

  it("give a card after a call the room it needs while it is corrected and when that was not saved: its buttons were cut off", () => {
    expect(css).toMatch(/\.mdf\[data-moment="after"\]\[data-strip="cards"\] \.mdf-strip-cards:has\(\.mdp-learned :is\(form, \.mdp-help\)\) \{ block-size: auto; min-block-size: var\(--el-call-window-strip-after\); \}/);
  });

  it("give the open side panel its own place in a call: it never lies over the newest caption and the two cards", () => {
    const [, says] = /\.mdf:is\(\[data-moment="live"\], \[data-moment="paused"\]\)[^{}]*:has\(> \.mdf-panel--over\) > \.mdf-main \{([^}]*)\}/.exec(css) ?? [];
    expect(says).toMatch(/margin-inline-end: calc\(var\(--el-call-window-side-panel\) \+/);
  });

  it("leave the width of a low window to the two cards, and their opened card leaves the newest sentence free", () => {
    expect(css).toMatch(/\.mdf:is\(\[data-panel="over"\], \[data-strip="row"\]\) \.mda-strip-switches,[^{}]*\{ display: none; \}/);
    const [, over] = /^\.mds-over \{([^}]*)\}/m.exec(css) ?? [];
    expect(over).toMatch(/inset-block-start:/);
    expect(over).not.toMatch(/inset-block-end:|bottom-bar/);
    // The strip is as high in a pause as in the call before it, and the cards in it are two lines.
    expect(css).toMatch(/\.mdf\[data-strip="row"\] \.mdf-strip \{[^}]*block-size: var\(--mdf-row\)/);
    expect(css).toMatch(/\.mdf:not\(\[data-stacked\]\) \.mds-row \.mdc-line \{ flex: 1 0 100%/);
  });

  // On a low laptop a long card, such as the one with the week, still lies on the newest sentence until it is closed.
  it("let an opened place of the strip in a narrow window lie over the captions from the top, never over the strip", () => {
    const [, opened] = /\.mdf:is\(\[data-side\], \[data-stacked\]\) \.mdf-over\.mds-over \{([^}]*)\}/.exec(css) ?? [];
    expect(opened).toMatch(/inset: [^;]* auto; max-block-size: calc\(54%/);
  });

  it("let what a button of the bar opens in a call end under the newest sentence: as high as the strip, and at the top where the strip is low or closed", () => {
    const inCall = ':is([data-moment="live"], [data-moment="paused"]):not([data-stacked], [data-side])';
    const saysOf = (which: string) => css.split("}").map((rule) => rule.split("{")).find(([to]) => to.trim() === `.mdf${inCall}${which} > .mdf-tool`)?.[1];
    // The strip's own two heights, and less over them than the room under the newest sentence.
    expect(saysOf("")).toMatch(/max-block-size: calc\(var\(--el-call-window-strip-head\) \+ var\(--el-call-window-strip\) \+ var\(--el-space-24\)\)/);
    expect(saysOf(':is([data-strip="row"], :not(:has(.mdf-strip-cards)))')).toMatch(/inset-block: calc\(var\(--el-call-window-top-bar\) \+ var\(--el-space-8\)\) auto/);
    const tokens = readFileSync(join(here, "../../tokens.css"), "utf8");
    const px = (name: string) => Number(new RegExp(`${name}: (\\d+)px`).exec(tokens)![1]);
    const under = /\.mdw-lines \{[^}]*padding-block-end: calc\(var\((--[\w-]+)\) \+ var\((--[\w-]+)\)\)/.exec(readFileSync(join(here, "../captions.css"), "utf8"))!;
    // It stands a little over the bar, and that much higher than its own height.
    expect(px("--el-space-8") + px("--el-space-24")).toBeLessThan(px(under[1]) + px(under[2]));
  });

  it("make the sign's pop-up wider, not higher, where it also says where the check is: it hangs over the old lines and ends above the newest sentence", () => {
    expect(css).toContain(".mdf:not([data-stacked], [data-side]) .mdf-about:has(.mdf-where) { inline-size: calc(var(--el-space-64) * 9.5); }");
  });

  it("hide no source of a warning in the narrow window, whatever stands under it, on the web page too: the strip there scrolls", () => {
    const all = css + ["../cards/cards.css", "../agreed/agreed.css", "../web/web.css"].map((f) => readFileSync(join(here, f), "utf8")).join("\n").replace(/\/\*[\s\S]*?\*\//g, "");
    const hidden = [...all.matchAll(/([^{}]*)\{[^{}]*display: none[^{}]*\}/g)].flatMap(([, which]) => which.split(",")).map((which) => which.trim());
    expect(hidden.length).toBeGreaterThan(20);
    expect(hidden.filter((which) => which.endsWith(".mdc-proofs"))).toEqual([]);
    expect(css).toMatch(/\.mdf\[data-side\] \.mdf-strip-cards \{[^}]*overflow: hidden auto/);
  });

  it("show the deal beside an open panel as the narrow window does, one line for each point: four tiles there cut their own words", () => {
    const rules = [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map(([, which, what]) => [which.trim().replace(/\s+/g, " "), what.trim()]);
    const narrow = '.mdf[data-strip="stack"] .mds-good';
    const beside = '.mdf:is([data-moment="live"], [data-moment="paused"]):not([data-stacked], [data-side]) .mdf-page:has(> .mdf-panel--over)';
    // The card gets this narrow exactly where the panel takes its room from the page.
    expect(rules.some(([which, what]) => which === `${beside} > .mdf-main` && what.startsWith("margin-inline-end:"))).toBe(true);
    for (const part of [" > .mds-tiles", " .mds-tile", " .mds-tile > *", " .mds-tile-value"]) {
      const how = (start: string) => rules.filter(([which]) => which.split(/, (?=\.mdf)/).includes(start + part)).map(([, what]) => what);
      expect(how(narrow).length, part).toBeGreaterThan(0);
      expect(how(`${beside} .mds-good`), part).toEqual(how(narrow));
    }
  });

  it("never cut a number of the deal's short list, in the window and on the web page: it has its room, and the words beside it give way", () => {
    const web = readFileSync(join(here, "../web/web.css"), "utf8");
    const lists = [...`${css}\n${web}`.matchAll(/\{([^{}]*--mds-line: nowrap[^{}]*)\}/g)].map(([, what]) => what.trim());
    expect(lists).toHaveLength(2);
    expect(lists[1], "the web page's list is the window's").toBe(lists[0]);
    expect(lists[0]).toMatch(/--mds-pieces: flex; --mds-room: min-content; --mds-state: [^;]+; --mds-words: -webkit-box; --mds-words-over: hidden; --mds-words-line: normal; --mds-words-break: anywhere;/);
    expect(css).toMatch(/:is\(\.mds-tile-value, \.mds-asks > span:last-child\) \{ display: var\(--mds-pieces, inline\);[^}]*min-inline-size: var\(--mds-room, 0\); \}/);
    expect(css).toMatch(/\.mds-number \{ flex: none; \}/);
    expect(css).toMatch(/\.mds-tile > \.mds-tile-state:has\(> \.mds-asks\) \{ min-inline-size: var\(--mds-room, 0\); \}/);
    // Two values in one line leave no room for who asks. Four of them have eight lines where seven have room under the heading.
    expect(css).toMatch(/\.mdf-panel--over\) \.mds-good > \.mds-quiet:has\(\+ \.mds-tiles\[data-asks="4"\]\) \{ display: none; \}/);
    expect(css).toMatch(/\.mds-tile:has\(\.mds-asks\) > :is\(\.mds-tile-value, \.mds-tile-state\) \{ grid-column: 2 \/ -1; \}/);
  });

  it("give a doubt the room of the calm button beside it in a narrow window, where its last words were cut off", () => {
    expect(css).toMatch(/\.mdf\[data-strip="row"\]\[data-stacked\] \.mds-row:has\(\.mds-line\[data-doubt\]\) \+ \.mds-row:not\(\[data-full\]\) \.mds-line > span \{ position: absolute;/);
  });

  it("write a doubt there as large as in every window: a long one goes on in a second line", () => {
    const rules = [...css.matchAll(/([^{}]*\.mds-line\[data-doubt\] > span) \{([^}]*)\}/g)].map(([, , says]) => says);
    expect(rules.join()).toMatch(/white-space: normal/);
    expect(rules.join()).not.toMatch(/font-size/);
  });

  it("draw what can be done with a card as one kind of small button, and no frame around one that does nothing now", () => {
    expect(css).toMatch(/:is\(\.mds-in \.mdc-end, \.mds-ask-head\) \.mdp-act:not\(\[aria-disabled="true"\], \[aria-busy="true"\]\) \{ border-color: var\(--el-role-border-strong\); color: var\(--el-role-text-primary\); \}/);
  });

  it("say what is wrong with the captions in a box at their top: at the foot, and without one, it lay on the words that were just said", () => {
    const [, notice] = /^\.mdf-notice \{([^}]*)\}/m.exec(css) ?? [];
    expect(notice).toMatch(/inset-block-start: [^;]*; z-index: 3;/);
    expect(notice).toMatch(/background: var\(--el-role-bg-call-raised\)/);
    expect(notice).not.toMatch(/inset-block-end/);
  });

  it("draw no ring around all of a proof: it cannot be pressed, it is only read from there", () => {
    expect(css).toMatch(/\.mdf-proof:focus \{ outline: none; \}/);
    expect(css).not.toMatch(/\.mdf-proof:focus-visible/);
  });

  it("are the only styles: no part of the frame sets one itself", () => {
    const parts = [here, adjust, pages, strip, side].flatMap((dir) => readdirSync(dir).filter((f) => f.endsWith(".tsx") && !f.includes(".test.")).map((f) => join(dir, f)));
    expect(parts.length).toBeGreaterThan(8);
    for (const f of parts) expect(readFileSync(f, "utf8"), f).not.toMatch(/style=\{|\btitle=/);
  });
});
