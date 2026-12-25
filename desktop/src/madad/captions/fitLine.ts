// A long sentence in the view that shows only the last line. Nothing scrolls there, so it has to fit: first its letters get
// smaller, in two steps, and when that is not enough only its end is shown, from the beginning of a row on. The newest words
// are always seen, and who said them. The next line has its full size again.
import type { PaintedLine, Row } from "../CaptionLine";

/** The big letters of a long line, as a share of the size the user has chosen. */
export type Letters = 1 | 0.87 | 0.75;
const SMALLER: Partial<Record<Letters, Letters>> = { 1: 0.87, 0.87: 0.75 };

/** The words of a row that are not shown: always the first ones. */
export interface Fit {
  letters: Letters;
  small: string;
  big: string;
}
export const WHOLE: Fit = { letters: 1, small: "", big: "" };

const textOf = (row?: Row) => row?.segments.map(({ text }) => text).join("") ?? "";
/** So many letters of the row are left out. None when other words stand there now: then it is fitted anew. */
const leftOut = (row: Row | undefined, words: string) => (words && textOf(row).startsWith(words) ? words.length : 0);

function without(row: Row, letters: number): Row {
  let at = 0;
  const segments = row.segments.flatMap((segment) => {
    const text = segment.text.slice(Math.max(0, letters - at));
    at += segment.text.length;
    return text ? [{ ...segment, text }] : [];
  });
  return { ...row, segments };
}

/** The line as it is drawn: without who hears it, and without the words that have no room. */
export function fitted(line: PaintedLine, { letters, small, big }: Fit): PaintedLine {
  if (letters === 1) return line;
  const [fromSmall, fromBig] = [leftOut(line.small, small), leftOut(line.big, big)];
  return {
    ...line,
    hearsName: undefined,
    letters,
    small: fromSmall ? { ...without(line.small!, fromSmall), isEnd: true } : line.small,
    big: fromBig ? { ...without(line.big, fromBig), isEnd: true } : line.big,
  };
}

/** A row on the screen: where its first letter stands in the text, and how high its middle is. */
interface ScreenRow {
  at: number;
  y: number;
}

const middle = ({ top, bottom }: DOMRect) => (top + bottom) / 2;

/** The rows on the screen that the words of a row stand in. A word longer than one begins the next inside itself. */
export function screenRows(row: HTMLElement, rowHeight: number): ScreenRow[] {
  const rows: ScreenRow[] = [];
  const range = document.createRange();
  // Not the "…" before them.
  const texts = document.createTreeWalker(row, NodeFilter.SHOW_TEXT, (node) => (node.parentElement?.closest(".mdw-cut") ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT));
  let before = 0;
  for (let node = texts.nextNode() as Text | null; node; node = texts.nextNode() as Text | null) {
    const { data } = node;
    const look = (from: number, to: number) => {
      range.setStart(node!, from);
      range.setEnd(node!, to);
      const rects = Array.from(range.getClientRects()).filter(({ width }) => width > 0);
      if (rects.length && (!rows.length || middle(rects[0]) > rows[rows.length - 1].y + rowHeight / 2)) rows.push({ at: before + from, y: middle(rects[0]) });
      return rects.length;
    };
    for (const { index, 0: word } of data.matchAll(/\S+/g)) {
      if (look(index, index + word.length) < 2) continue;
      let at = index;
      for (const letter of word) look(at, (at += letter.length));
    }
    before += data.length;
  }
  return rows;
}

/** The first row to show, so that no more than `most` px of rows stand there. The last one is always shown. */
export function firstRow(rows: readonly ScreenRow[], rowHeight: number, most: number): ScreenRow | undefined {
  const last = rows[rows.length - 1];
  return rows.find(({ y }) => last && last.y - y + rowHeight <= most + 0.5) ?? last;
}

/** So many rows of the small words stay when there is no room: who reads them still sees the row before the newest one. Only
 *  one stays when the big words would have less than so many. */
const SMALL_ROWS = 2;
const BIG_ROWS = 2;

const px = (el: Element, name: "lineHeight" | "paddingTop") => parseFloat(getComputedStyle(el)[name]) || 0;

export interface Shorter {
  fit: Fit;
  /** By how much the words of a row have gone up inside it. */
  up: Map<HTMLElement, number>;
}

/** The next smaller way to draw this line, which is too high by `over` px. `pushed`: how far its big words have pushed it up
 *  from where they began. Nothing: it cannot get smaller. */
export function shorter(el: HTMLElement, line: PaintedLine, fit: Fit, over: number, pushed: number): Shorter | undefined {
  const letters = SMALLER[fit.letters];
  if (letters) return { fit: { ...WHOLE, letters }, up: new Map() };

  const up = new Map<HTMLElement, number>();
  const next = { ...fit };
  /** Leaves out the first rows, so that no more than `most` px of the others stay. */
  function cut(name: "small" | "big", most: number) {
    const row = el.querySelector<HTMLElement>(`.mdw-${name}`)!;
    const rowHeight = px(row, "lineHeight");
    const rows = screenRows(row, rowHeight);
    if (!rows.length) return;
    const gone = leftOut(line[name], fit[name]);
    // The row that was the first one until now: another one after a correction. What stood above it does not come back.
    const was = rows.filter(({ at }) => at + gone <= fit[name].length).pop() ?? rows[0];
    const fits = firstRow(rows, rowHeight, most)!;
    const first = fits.y > was.y ? fits : was;
    if (first === rows[0]) return;
    next[name] = textOf(line[name]).slice(0, gone + first.at);
    up.set(row, first.y - was.y);
  }

  const [small, big] = [el.querySelector(".mdw-small"), el.querySelector(".mdw-big")!];
  const high = (row: Element) => row.getBoundingClientRect().height;
  const smallRow = small ? px(small, "lineHeight") : 0;
  /** What the big words have to give up when the small ones take so many rows. One that they may still get is theirs already. */
  const toGive = (rows: number) => over - (small ? high(small) - rows * smallRow : 0);
  const bigRoom = high(big) - px(big, "paddingTop");
  // More than they have pushed the line up helps nobody: then the small ones stand too high by themselves.
  const canGive = Math.min(pushed, bigRoom - BIG_ROWS * px(big, "lineHeight"));
  const rows = toGive(SMALL_ROWS) <= canGive ? SMALL_ROWS : 1;
  if (small) cut("small", rows * smallRow);
  if (pushed > 0) cut("big", bigRoom - toGive(rows));
  return up.size ? { fit: next, up } : undefined;
}
