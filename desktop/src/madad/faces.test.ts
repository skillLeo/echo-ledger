// The faces of the call window are there before the first word needs one, and no sign of a text sends the browser off to search
// the computer's fonts: a window stands still while it does (24 to 44 ms on a Mac).
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it, vi } from "vitest";

const here = dirname(fileURLToPath(import.meta.url));
const css = readFileSync(join(here, "captions.css"), "utf8") + readFileSync(join(here, "../styles.css"), "utf8");
const inCss = [...css.matchAll(/@font-face \{ font-family: "([^"]+)";[^}]*\}/g)].map(([face, name]) => ({
  name,
  weights: face.match(/font-weight: ([^;]+);/)?.[1] ?? "",
  ranges: (face.match(/unicode-range: ([^;]+);/)?.[1] ?? "U+0-10FFFF").split(", ").map((range) => range.slice(2).split("-").map((n) => parseInt(n, 16))),
}));
const has = (ranges: number[][], sign: number) => ranges.some(([from, to = from]) => sign >= from && sign <= to);

describe("the faces of the call window", () => {
  it("are read when it starts, in every weight that has a file of its own", async () => {
    const load = vi.fn((font: string, _letters: string) => (font.includes("Nastaliq") ? Promise.reject(new Error("no such file")) : Promise.resolve([])));
    Object.defineProperty(document, "fonts", { value: { load }, configurable: true });
    const drawn: string[] = [];
    vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
      const isLeftOut = this.style.visibility === "hidden" || this.style.display === "none";
      if (this.isConnected && !isLeftOut && this.dataset.face === "ar" && /^\p{Script=Arabic}+ \p{Emoji_Presentation}$/u.test(this.textContent ?? "")) drawn.push(this.style.fontWeight);
      return new DOMRect();
    });
    const { faces } = await import("./styles");
    const isRead = ({ name, weights, ranges }: (typeof inCss)[number]) =>
      load.mock.calls.some(([font, letters]) => font === `${weights.includes(" ") ? 400 : weights} 1em "${name}"` && [...letters].every((c) => has(ranges, c.codePointAt(0)!)));
    // The pictures are the computer's own, and the Naskh face belongs to the older windows.
    const ours = inCss.filter((face) => !["Caption Pictures", "Noto Naskh Arabic"].includes(face.name));
    expect(ours.map((face) => `${face.name} ${face.weights}`)).toContain("IBM Plex Sans Arabic 700");
    expect(ours.filter((face) => !isRead(face)).map((face) => `${face.name} ${face.weights}`)).toEqual([]);
    // Whoever has measured letters hears of each one, also when it never comes.
    expect(faces).toHaveLength(load.mock.calls.length);
    await Promise.all(faces);
    // Every weight of the Arabic face has then drawn a picture beside its letters, where nobody sees it, and nothing of it is left.
    expect(drawn).toEqual(["400", "500", "600", "700"]);
    expect(document.body.childElementCount).toBe(0);
  });
});

describe("the face for the signs that nobody sees", () => {
  const face = inCss.find((one) => one.name === "Caption Signs")!;

  it("has every one that a text can carry, and nothing that is seen", () => {
    // They belong to letters nobody uses here (Hangul, Khmer, Mongolian), to the sign before them, or stand in Inter.
    const elsewhere = [[0x34f], [0x115f, 0x1160], [0x17b4, 0x17b5], [0x180b, 0x180f], [0x3164], [0xfe00, 0xfe0f], [0xffa0], [0xfff0, 0xfff8]];
    const wrong: string[] = [];
    for (let sign = 0x20; sign < 0x10000; sign++) {
      const isUnseen = /^\p{Default_Ignorable_Code_Point}$/u.test(String.fromCodePoint(sign)) && !has(elsewhere, sign);
      if (isUnseen !== has(face.ranges, sign)) wrong.push(sign.toString(16));
    }
    expect(wrong).toEqual([]);
  });

  it("draws nothing and takes no room", () => {
    const font = readFileSync(join(here, "../assets/fonts/madad-signs.ttf"));
    const tables = new Map(Array.from({ length: font.readUInt16BE(4) }, (_, k) => 12 + 16 * k).map((at) => [font.toString("latin1", at, at + 4), { at: font.readUInt32BE(at + 8), length: font.readUInt32BE(at + 12) }]));
    const words = (tag: string) => Array.from({ length: tables.get(tag)!.length / 2 }, (_, k) => font.readUInt16BE(tables.get(tag)!.at + 2 * k));
    // Its list of signs (cmap, format 4): the ends of the pieces, the starts, and what is added to a sign to get its glyph.
    const list = words("cmap").slice(6), count = list[3] / 2;
    const [ends, starts, adds] = [list.slice(7, 7 + count), list.slice(8 + count, 8 + 2 * count), list.slice(8 + 2 * count, 8 + 3 * count)];
    const glyphs = ends.flatMap((end, k) => Array.from({ length: end - starts[k] + 1 }, (_, n) => [starts[k] + n, (starts[k] + n + adds[k]) & 0xffff])).filter(([, glyph]) => glyph > 0);
    const named = face.ranges.flatMap(([from, to = from]) => Array.from({ length: to - from + 1 }, (_, n) => from + n));
    expect(glyphs.map(([sign]) => sign)).toEqual(named);
    // No glyph has an outline or a width.
    expect(words("loca").every((place) => place === 0)).toBe(true);
    expect(words("hmtx").every((width) => width === 0)).toBe(true);
  });
});
