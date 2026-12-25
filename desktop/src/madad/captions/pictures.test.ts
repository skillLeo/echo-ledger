// The pictures in a sentence (👍 ✅ 🙏) come from a face the styles name. Without it the browser searches every font of the computer
// in the middle of a line, and the window stands still.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";

const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../captions.css"), "utf8");
const face = css.match(/@font-face \{ font-family: "Caption Pictures";[^}]*\}/)?.[0] ?? "";
const ranges = (face.match(/unicode-range: ([^;]+);/)?.[1] ?? "").split(", ").map((r) => r.slice(2).split("-").map((n) => parseInt(n, 16)));
const isIn = (sign: number) => ranges.some(([from, to = from]) => sign >= from && sign <= to);

describe("the face for pictures", () => {
  it("stands in each face of a row, before the browser starts to search", () => {
    const rows = [...css.matchAll(/--mdw-face-(\w+): ([^;]+);/g)];
    expect(rows.map(([, name]) => name)).toEqual(["latin", "ar", "ur"]);
    for (const [, name, fonts] of rows) expect(fonts, name).toMatch(/^Inter, "[^"]+", "Caption Pictures", "Caption Signs", (system-ui|serif)/);
  });

  it("is the computer's own on a Mac, on Windows and on Linux, and is never made bold", () => {
    expect([...face.matchAll(/local\("([^"]+)"\)/g)].map((m) => m[1])).toEqual(["Apple Color Emoji", "Segoe UI Emoji", "Noto Color Emoji"]);
    expect(face).toContain("font-weight: 100 900;");
  });

  it("has every sign that is a picture by itself, and no letter, digit or sign that is text", () => {
    const missing: string[] = [], tooMany: string[] = [];
    for (let sign = 0x20; sign < 0x1f000; sign++) {
      const isPicture = /^\p{Emoji_Presentation}$/u.test(String.fromCodePoint(sign));
      // What joins two pictures, makes a sign a picture, or draws a key around a digit.
      if ([0x200d, 0x20e3, 0xfe0f].includes(sign)) expect(isIn(sign), sign.toString(16)).toBe(true);
      else if (isPicture && !isIn(sign)) missing.push(sign.toString(16));
      else if (!isPicture && isIn(sign)) tooMany.push(sign.toString(16));
    }
    for (let sign = 0x1f000; sign <= 0x1faff; sign++) if (!isIn(sign)) missing.push(sign.toString(16));
    expect({ missing, tooMany }).toEqual({ missing: [], tooMany: [] });
    for (const sign of "0123456789#*♥✔☎©®™نعمہاں") expect(isIn(sign.codePointAt(0)!), sign).toBe(false);
  });
});
