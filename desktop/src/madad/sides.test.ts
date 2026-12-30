// A sentence in one line stands where the window's reading starts. One that takes more lines begins each of them on the side of its own
// language: who reads Arabic looks for the next line at the right, and found a hole there.
import { readdirSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";

const madad = dirname(fileURLToPath(import.meta.url));
const css = readdirSync(madad, { recursive: true, encoding: "utf8" }).filter((name) => name.endsWith(".css")).map((name) => readFileSync(join(madad, name), "utf8").replace(/\/\*[\s\S]*?\*\//g, "")).join("\n");
const rules = [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map(([, of, says]) => ({ of: of.trim(), says }));

/** What somebody said, or is to say, and what it means: each of them can be longer than a line. */
const SENTENCES = [
  "mdc-say", "mdc-meaning", "mdc-note", "mdc-point-says", "mdw-small", "mdg-sentence", "mdg-meaning", "mdg-their-words",
  "mdp-say", "mdp-meaning", "mdp-message", "mdy-say", "mdy-meaning", "mdy-why", "mdx-line", "mdx-say", "mdx-hint",
];

describe("the side a sentence begins on", () => {
  it("is never held at the left or at the right for one that can be longer than a line", () => {
    const held = rules.filter(({ says }) => /text-align:\s*(?:left|right)|text-align:\s*var\([^;]*\b(?:left|right)\b/.test(says)).map(({ of }) => of);
    // A row that is cut with "…", a value of a card, and code.
    expect(held.filter((of) => !/\.mdc-quote, \.mdc-name|\.mdc-tile :is\(dt, dd\)|bdi\.mdt-quiet|\.mdx-code > pre/.test(of))).toEqual([]);
  });

  it.each(SENTENCES)("%s is as wide as its words, and at most as wide as its place", (name) => {
    const own = rules.filter(({ of, says }) => new RegExp(`\\.${name}(?![\\w-])`).test(of) && says.includes("inline-size: fit-content"));
    expect(own.length).toBeGreaterThan(0);
    for (const { says } of own) expect(says).toContain("max-inline-size: 100%");
  });
});
