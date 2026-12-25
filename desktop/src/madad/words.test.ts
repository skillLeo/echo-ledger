import { readdirSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";
import file from "../../../tokens/words/call.json";
import type { ShareLineKind } from "../lib/ipc";
import { word, type WordKey } from "./words";

const entries = Object.entries(file.words as Record<string, { en: string; ar: string; ur: string; not_this_round?: boolean }>);

describe("the call window's words", () => {
  it("has every word in English, Arabic and Urdu", () => {
    for (const [key, e] of entries) for (const l of ["en", "ar", "ur"] as const) expect(typeof e[l] === "string" && e[l].trim() !== "", `${key}.${l}`).toBe(true);
  });

  it("never says Client file", () => {
    for (const [key, e] of entries) expect(e.en, key).not.toMatch(/client file/i);
  });

  it("has the assistant's name in one place, so it changes in one minute", () => {
    const name = word("brand.assistant", "en");
    expect(entries.filter(([key, { en, ar, ur }]) => key !== "brand.assistant" && [en, ar, ur].some((text) => text.includes(name)))).toEqual([]);
    const madad = dirname(fileURLToPath(import.meta.url));
    const written = [madad, join(madad, "../v2/people")].flatMap((folder) => readdirSync(folder, { recursive: true, encoding: "utf8" })
      .filter((file) => /\.(tsx?|css)$/.test(file) && !file.includes(".test."))
      // What a comment says is on no screen.
      .filter((file) => readFileSync(join(folder, file), "utf8").replace(/\/\*[\s\S]*?\*\/|(^|\s)\/\/.*$/gm, "").match(new RegExp(`(?<![\\w-])${name}(?![\\w-])`))));
    expect(written).toEqual([]);
  });

  it("has a true short sentence and an explanation for every state of hiding, and only one of them says it is private", () => {
    const kinds: Record<ShareLineKind, true> = { private: true, not_checked: true, may_show: true, black_box: true, remote_desktop: true, could_not_hide: true, visible: true };
    const short = Object.keys(kinds).map((kind) => word(`window.privacy.${kind}` as WordKey, "en"));
    expect(new Set(short).size).toBe(7);
    expect(short.filter((s) => /only you/i.test(s))).toEqual(["Only you can see this"]);
    for (const kind of Object.keys(kinds)) {
      for (const l of ["en", "ar", "ur"] as const) {
        expect(word(`window.privacy.${kind}` as WordKey, l).length, `${kind}.${l} fits the top bar`).toBeLessThanOrEqual(30);
        expect(word(`window.privacy.${kind}.more` as WordKey, l).length, `${kind}.${l}`).toBeGreaterThan(40);
      }
    }
  });

  it("fills in a name or a value", () => {
    expect(word("line.clearNow", "en", { value: "9,000" })).toBe("Clear. Now 9,000");
    expect(word("L.hears", "ur", { name: "James" })).toContain("James");
  });

  it("asks for a place that only another language has, and never shows an empty one", () => {
    expect(() => word("bar.1", "en")).toThrow(/needs: name/);
    expect(word("bar.1", "en", { name: "James" })).toBe("Their voice");
    expect(word("bar.1", "ar", { name: "James" })).toBe("صوت James");
  });

  it("refuses the words of what is not built this round: the translated voice, Say it for me, Hear it first", () => {
    const held = entries.filter(([, e]) => e.not_this_round);
    for (const [key] of held) expect(() => word(key as WordKey, "en"), key).toThrow(/not drawn/);
    for (const [key, e] of entries) if (/translated voice$|say it for me|hear it first/i.test(e.en)) expect(e.not_this_round, key).toBe(true);
  });
});
