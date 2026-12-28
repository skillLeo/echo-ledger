// Nothing that comes and goes with the talk hands down a value of its own. WebKit keeps the finished style of all that stands in such a
// thing, and in three hours of a call that was thousands of them (captions.css). Window test 16 sees the memory itself, but only on a Mac.
import { describe, expect, it } from "vitest";
import { readdirSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const madad = join(dirname(fileURLToPath(import.meta.url)), "..");
const css = readdirSync(madad, { recursive: true, encoding: "utf8" }).filter((name) => name.endsWith(".css")).map((name) => readFileSync(join(madad, name), "utf8").replace(/\/\*[\s\S]*?\*\//g, "")).join("\n");
const stays = new Set([...css.matchAll(/@property\s+(--[\w-]+)\s*\{([^}]*)\}/g)].filter(([, , how]) => /inherits:\s*false/.test(how)).map(([, name]) => name));

/** A line and all that stands in it. The box, its two sides and the list of lines stand for the whole call. */
const COMES_AND_GOES = /\.mdw-(?!lines)[\w-]+|\.mdg-[\w-]+|\.mdb-(?:row|face|name|time|last|missing|who)\b|\[data-(?:face|far|gone|look|mark)/;
const rules = [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].filter(([, of]) => !of.includes("@")).map(([, of, says]) => ({ of: of.trim(), sets: [...says.matchAll(/(?:^|[;\s])(--[\w-]+)\s*:/g)].map(([, name]) => name) }));

describe("the values of the captions", () => {
  it("a line and what stands in it keep theirs to themselves", () => {
    const ofLines = rules.filter(({ of, sets }) => sets.length && COMES_AND_GOES.test(of));
    // The size of both rows, the wave under a word, the height of "Listen again".
    expect(ofLines.length).toBeGreaterThanOrEqual(12);
    expect(ofLines.flatMap(({ of, sets }) => sets.filter((name) => !stays.has(name)).map((name) => `${name} in ${of}`))).toEqual([]);
  });

  it("and what is not handed down is read on the thing that sets it", () => {
    /** The classes of the thing a rule is about, for each part of its selector. A row says its face itself (CaptionLine.tsx). */
    const about = (of: string) => of.split(/,(?![^()]*\))/).map((part) => {
      if (/\.mdw \*\)\[data-face="\w+"\]$/.test(part.trim())) return ["mdw-big"];
      const last = part.trim().replace(/:(?:not|has)\([^)]*\)/g, "").split(/\s*[ >+~]\s*(?![^()]*\))/).pop() ?? "";
      return [...last.matchAll(/\.([\w-]+)/g)].map(([, name]) => name);
    });
    const read = [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].flatMap(([, of, says]) => [...says.matchAll(/var\((--[\w-]+)/g)].filter(([, name]) => stays.has(name)).map(([, name]) => ({ name, on: about(of.trim()) })));
    expect(new Set(read.map(({ name }) => name))).toEqual(stays);
    // Set by the script, on the word itself (CaptionLine.tsx, Worn).
    const byScript: Record<string, string[]> = { "--mdw-reach": ["mdw-w"] };
    for (const { name, on } of read) {
      const setOn = [...(byScript[name] ?? []), ...rules.filter(({ sets }) => sets.includes(name)).flatMap(({ of }) => about(of).flat())];
      for (const one of on) expect([name, one, one.some((way) => setOn.includes(way))]).toEqual([name, one, true]);
    }
  });
});
