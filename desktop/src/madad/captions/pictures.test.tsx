// A picture (👍) in a row with Arabic letters stands in a piece of its own. In one piece with the letters the Mac's engine gets ready
// for it anew for every size, language and weight, 10 ms on a quick Mac and up to 157 ms on a slow one, in the middle of a call.
import { cleanup, render } from "@testing-library/react";
import { afterEach, describe, expect, it } from "vitest";
import { CaptionLine } from "../CaptionLine";

afterEach(cleanup);
const LETTER = /\p{Script=Arabic}/u;
const ASTRAL = /[\u{1F000}-\u{1FAFF}]/u;
/** The pieces of text of the big row, as the engine gets them. */
function piecesOf(text: string, lang = "ar", look?: "moving") {
  const { container } = render(<CaptionLine line={{ side: "me", uiLang: "en", big: { lang, segments: [{ text, look }] } }} />);
  const row = container.querySelector(".mdw-big")!;
  const walk = document.createTreeWalker(row, NodeFilter.SHOW_TEXT);
  const pieces: string[] = [];
  while (walk.nextNode()) pieces.push(walk.currentNode.textContent!);
  return { pieces, text: row.textContent! };
}

describe("a picture in a row", () => {
  it.each([["ar", "ممتاز 👍 إذن"], ["ur", "اچھا 👍 ٹھیک ہے"], ["ar", "👍 إذن"], ["ar", "شكرا🙏"]])("never shares a piece with Arabic letters (%s: %s)", (lang, said) => {
    for (const look of [undefined, "moving"] as const) {
      const { pieces, text } = piecesOf(said, lang, look);
      expect(pieces.filter((piece) => LETTER.test(piece) && ASTRAL.test(piece))).toEqual([]);
      expect(text, "the words stay as they were").toBe(said);
      cleanup();
    }
  });

  it.each(["❤️‍🔥", "👩‍👧‍👦", "👩🏽‍⚕️", "🇸🇦", "🏴󠁧󠁢󠁳󠁣󠁴󠁿", "🙂‍↔️", "🐈‍⬛", "👍🏽", "👍👍"])("is never cut in two (%s)", (picture) => {
    expect(piecesOf(`نعم ${picture} شكرا`).pieces).toContain(picture);
  });

  it("changes nothing in a row without one, and in an English one", () => {
    expect(piecesOf("نعم هذا يناسبنا").pieces).toEqual(["نعم هذا يناسبنا"]);
    expect(piecesOf("Good 👍 then", "en").pieces).toEqual(["Good 👍 then"]);
  });
});
