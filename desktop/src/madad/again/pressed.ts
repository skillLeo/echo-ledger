// Which words of a caption were pressed. The rows are cut into pieces (looks, numbers with their own direction), so the
// place is found by where the words stand on the screen, not by the pieces.
import type { TextRange } from "../store/events";

/** The row's own words. Under your newest line "{name} hears:" stands before them. */
const wordsIn = (row: Element) => row.querySelector(".mdw-hears + bdi") ?? row;

/** A place in the row's text as a range of the page. Nothing when the row has no such place. */
function rangeOf(row: Element, [from, to]: TextRange): Range | undefined {
  const walk = document.createTreeWalker(wordsIn(row), NodeFilter.SHOW_TEXT);
  const range = document.createRange();
  let at = 0;
  let begun = false;
  for (let node = walk.nextNode(); node; node = walk.nextNode()) {
    const { length } = node.textContent!;
    if (!begun && from < at + length) {
      range.setStart(node, from - at);
      begun = true;
    }
    if (begun && to <= at + length) {
      range.setEnd(node, to - at);
      return range;
    }
    at += length;
  }
  return undefined;
}

/** The first of the places that lies under the point. A press beside the words is none of them. */
export function placeAt(row: Element, places: readonly TextRange[], x: number, y: number): TextRange | undefined {
  return places.find((place) => [...(rangeOf(row, place)?.getClientRects() ?? [])].some(({ left, right, top, bottom }) => x >= left && x <= right && y >= top && y <= bottom));
}
