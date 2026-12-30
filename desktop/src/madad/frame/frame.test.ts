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

  it("give the open side panel its own place in a call: it never lies over the newest caption and the two cards", () => {
    const [, says] = /\.mdf:is\(\[data-moment="live"\], \[data-moment="paused"\]\)[^{}]*:has\(> \.mdf-panel--over\) > \.mdf-main \{([^}]*)\}/.exec(css) ?? [];
    expect(says).toMatch(/margin-inline-end: calc\(var\(--el-call-window-side-panel\) \+/);
  });

  it("are the only styles: no part of the frame sets one itself", () => {
    const parts = [here, adjust, pages, strip, side].flatMap((dir) => readdirSync(dir).filter((f) => f.endsWith(".tsx") && !f.includes(".test.")).map((f) => join(dir, f)));
    expect(parts.length).toBeGreaterThan(8);
    for (const f of parts) expect(readFileSync(f, "utf8"), f).not.toMatch(/style=\{|\btitle=/);
  });
});
