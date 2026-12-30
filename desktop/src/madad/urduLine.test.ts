// Where Urdu words stand in their line in the call window (captions.css, --mdw-face-ur-line).
import { readdirSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";

const here = dirname(fileURLToPath(import.meta.url));
const read = (file: string) => readFileSync(join(here, file), "utf8").replace(/\/\*[\s\S]*?\*\//g, "");
const captions = read("captions.css");
const [, lined = "", more = ""] = /:is\(([^()]+)\)\[data-face="ur"\],\s*([^{}]+) \{ font-family: var\(--mdw-face-ur-line\); \}/.exec(captions) ?? [];
const onTheirLine = lined.split(",").map((one) => one.trim());

/** They keep the line of Inter: the rows of a caption, whose heights and places are counted from it, and what stands in one row with digits or
 *  words of another face, or already has its room from a margin. */
const KEEP = [".mdw-big", ".mdw-small", ".mdw-note", ".mdw-was", ".mdb-missing", ".mdc-line", ".mdg-sentence", ".mdg-proof", ".mdp-card-side"];

describe("Urdu sentences in the call window", () => {
  it("stand in the middle of their line: the face of the space says where, and the letters stay the window's own", () => {
    expect(captions).toContain('.mdw { --mdw-face-ur-line: "EL Urdu Line", var(--mdw-face-ur); }');
    expect(onTheirLine).toEqual(expect.arrayContaining([".mdc-quote", ".mdc-say", ".mdc-meaning", ".mdp-say", ".mdp-meaning", ".mdy-say", ".mdy-meaning"]));
    expect(more).toBe('.mdp-card-side[data-face="ur"] > :is(h3, .mdp-quiet)');
    // As strong as the rule for all words of a language, so it has to come after it.
    expect(captions.indexOf("var(--mdw-face-ur-line);")).toBeGreaterThan(captions.indexOf(':is(.mdw, .mdw *)[data-face="ur"] {'));
  });

  it("every Urdu line with a height of its own is named there, or here with the reason why not", () => {
    const sheets = readdirSync(here, { recursive: true, encoding: "utf8" }).filter((name) => name.endsWith(".css"));
    const high = sheets.flatMap((name) => [...read(name).matchAll(/([^{}]+)\{([^{}]*)\}/g)].filter(([, , body]) => /line-height:/.test(body)).flatMap(([, selector]) =>
      [...selector.matchAll(/(?::is\(([^()]*)\)|(\.[\w-]+))\[data-face="ur"\]/g)].flatMap(([, group, one]) => (group ?? one).split(",").map((part) => part.trim()))));
    expect(high.length).toBeGreaterThan(15);
    expect([...new Set(high)].filter((one) => !onTheirLine.includes(one) && !KEEP.includes(one))).toEqual([]);
    expect(onTheirLine.filter((one) => KEEP.includes(one))).toEqual([]);
  });

  // The box of this face is 2.5 times the letter's size, more than the line. Chromium counts what the last line of a card reaches out as
  // words without a place: a narrow card then took its smallest size and a scroll bar for nothing (CallStrip.tsx, fit).
  it("at the end of a card reach out of their line without making the card look too small for its words", () => {
    const [, free = ""] = /:is\(([^()]+)\)\[data-face="ur"\] \{ contain: layout; \}/.exec(read("cards/cards.css")) ?? [];
    expect(free.split(",").map((one) => one.trim())).toEqual([".mdc-say", ".mdc-meaning", ".mdc-point-says"]);
  });
});
