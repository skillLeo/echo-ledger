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

/** All that stands under a line, and one thing of it. */
const [UNDER, BELOW] = ["everything under a line", "a thing under a line"];

describe("the values of the captions", () => {
  it("a line and what stands in it keep theirs to themselves", () => {
    const ofLines = rules.filter(({ of, sets }) => sets.length && COMES_AND_GOES.test(of));
    // The size of both rows, the wave under a word, the height of "Listen again".
    expect(ofLines.length).toBeGreaterThanOrEqual(12);
    expect(ofLines.flatMap(({ of, sets }) => sets.filter((name) => !stays.has(name)).map((name) => `${name} in ${of}`))).toEqual([]);
  });

  it("nor does the script set one on them that is handed down", () => {
    const set = [...readFileSync(join(madad, "CaptionLine.tsx"), "utf8").matchAll(/"(--[\w-]+)":/g)].map(([, name]) => name);
    expect(set).toEqual(["--mdw-reach", "--mdw-letters"]);
    expect(set.filter((name) => !stays.has(name))).toEqual([]);
  });

  it("and what is not handed down is read on the thing that sets it", () => {
    /** The things a rule is about, one for each part of its selector: their classes. A row says its face itself (CaptionLine.tsx). */
    const about = (of: string) => of.split(/,(?![^()]*\))/).map((part) => {
      const text = part.trim().replace(/:(?:not|has)\([^)]*\)/g, "");
      if (/\.mdw \*\)\[data-face="\w+"\]$/.test(text)) return ["mdw-big"];
      // Under a line stand "Listen again" and what comes beside it: a rule for "*" there is about each of them, and about what is in them.
      if (/\.mdg-place(?:\[[\w-]+\])? \*$/.test(text)) return [UNDER];
      const last = text.split(/\s*[ >+~]\s*(?![^()]*\))/).pop() ?? "";
      return [...last.matchAll(/\.([\w-]+)/g)].map(([, name]) => name).concat(/\.mdg-(?!place)/.test(text) ? BELOW : []);
    });
    const read = [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].flatMap(([, of, says]) => [...says.matchAll(/var\((--[\w-]+)/g)].filter(([, name]) => stays.has(name)).map(([, name]) => ({ name, on: about(of.trim()) })));
    expect(new Set(read.map(({ name }) => name))).toEqual(stays);
    // Set by the script, on the word and on the big row themselves (CaptionLine.tsx and its test).
    const byScript: Record<string, string[]> = { "--mdw-reach": ["mdw-w"], "--mdw-letters": ["mdw-big"] };
    for (const { name, on } of read) {
      const setOn = [...(byScript[name] ?? []), ...rules.filter(({ sets }) => sets.includes(name)).flatMap(({ of }) => about(of).flat())];
      for (const one of on) expect([name, one, one.some((way) => way !== BELOW && setOn.includes(way)) || (one.includes(BELOW) && setOn.includes(UNDER))]).toEqual([name, one, true]);
    }
  });
});
