// Looks at the caption box in every frame and writes down each movement a reader would call a jump: a row that comes
// down, a row that is suddenly elsewhere, and a word that moves although only words after it changed. And each time the box
// is no longer at the newest words, though nobody touched it. Where only the last line is shown, its first words may leave
// and its letters may get smaller, but who says it and the newest words must be seen whenever nothing moves.
import type { BoxPage } from "./madadBox";

type Seen = BoxPage["seen"];
/** Rounding of the screen. */
const NOTHING = 0.75;

const keyOf = (line: Element) => {
  const keys = Object.keys(line).filter((k) => k.startsWith("__reactFiber"));
  // The line's id is React's key of the component that drew it.
  let fiber = (line as unknown as Record<string, { key: string | null; return: unknown } | null>)[keys[0]];
  while (fiber && !fiber.key) fiber = fiber.return as typeof fiber;
  return fiber?.key ?? "";
};

interface Word {
  word: string;
  x: number;
  y: number;
  end: number;
  /** A name of Latin words in a right-to-left row goes on to its other side: there its first words must move. */
  inRun: boolean;
  /** These words run the other way than the side they are lined up with, so they make room for each new one. */
  isAcross: boolean;
}

/** Where each word of a row stands, from the side that the row is lined up with. */
function wordsOf(row: Element, bigDir?: string): Word[] {
  const box = row.getBoundingClientRect();
  const isRtl = getComputedStyle(row).direction === "rtl";
  const isRight = bigDir ? bigDir === "rtl" : isRtl;
  const out: Word[] = [];
  const texts = document.createTreeWalker(row, NodeFilter.SHOW_TEXT, (node) => (node.parentElement?.closest(".mdw-cut") ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT));
  /** The text before ended in the middle of a word: its last letters look different, because they may still change. */
  let isWithin = false;
  for (let node = texts.nextNode(); node; node = texts.nextNode()) {
    const text = node.textContent ?? "";
    for (const match of text.matchAll(/\S+/g)) {
      const range = document.createRange();
      range.setStart(node, match.index);
      range.setEnd(node, match.index + match[0].length);
      const rect = range.getClientRects()[0];
      if (!rect) continue;
      if (isWithin && !match.index && out.length) {
        const word = out[out.length - 1];
        Object.assign(word, { word: word.word + match[0], end: rect.bottom });
        continue;
      }
      const own = node.parentElement?.closest<HTMLElement>("[dir]");
      out.push({
        word: match[0], x: isRight ? box.right - rect.right : rect.left - box.left, y: rect.top - box.top, end: rect.bottom,
        inRun: isRtl && !!node.parentElement?.closest("bdi:not([dir])"), isAcross: own?.dir !== bigDir,
      });
    }
    if (text) isWithin = /\S$/.test(text);
  }
  return out;
}

/** How many of the first words have left since: the first place from which on the old words are the new ones. All of them when
 *  only new ones are there. */
function gone(old: Word[], here: Word[]): number {
  // The last word may have got more letters.
  const isSame = (from: number) => old.slice(from, from + 6).every(({ word }, i) => word === here[i]?.word || (from + i === old.length - 1 && here[i]?.word.startsWith(word)));
  const from = old.findIndex((_, i) => isSame(i));
  return from < 0 ? old.length : from;
}

/** How far a row still is from its place: what moves it is on the row itself, its line or the page (src/madad/captions/stayPut.ts). */
function wayLeft(row: Element, box: Element): number {
  let px = 0;
  for (let el: Element | null = row; el && el !== box; el = el.parentElement) px += parseFloat((el as HTMLElement).style.transform.replace("translateY(", "")) || 0;
  return px;
}

export function watchBox(seen: Seen): () => void {
  /** WebKit says only in whole pixels where a part of a text stands. (Painted and compared, the same words stand still.) */
  const rounding = document.documentElement.dataset.platform === "macos" ? 1.01 : NOTHING;
  let isOn = true;
  let before = 0;
  /** Where the rows of each box stood, by line and row. */
  const columns = new Map<Element, Map<string, { top: number; left: number }>>();
  const off = new Set<Element>();
  const words = new Map<string, { here: Word[]; size: string }>();
  const step = (now: number) => {
    if (!isOn) return;
    if (before) seen.frames.push(now - before);
    before = now;
    seen.lines = Math.max(seen.lines, document.querySelectorAll(".mdw-line").length);
    for (const box of document.querySelectorAll(".mdb-box")) {
      const { top: boxTop, bottom: boxBottom } = box.getBoundingClientRect();
      const page = box.querySelector(".mdw-lines, .mdb-last")!;
      const isMoving = [page, ...page.querySelectorAll("*")].some((el) => (el as HTMLElement).style.transform);
      const isOff = box.scrollHeight - box.clientHeight - box.scrollTop > 1.5 || box.parentElement!.querySelector(".mdb-newest") !== null;
      if (isOff && !off.has(box)) seen.off.push(`${Math.round(now)} ${(box.closest("[data-list]") as HTMLElement).dataset.list}, ${Math.round(box.scrollHeight - box.clientHeight - box.scrollTop)} px from the end`);
      if (isOff) off.add(box);
      else off.delete(box);
      const rows = new Map<string, { top: number; left: number }>();
      const last = columns.get(box);
      const isLast = box.classList.contains("mdb-box--last");
      let isUp = false;
      for (const line of box.querySelectorAll<HTMLElement>(".mdw-line")) {
        const rect = line.getBoundingClientRect();
        if (rect.bottom < boxTop || rect.top > boxBottom) continue;
        const id = keyOf(line);
        const isOlder = line.classList.contains("mdw-line--old");
        /** How far the first words of a row stand from where they stood in it: others before them have left. */
        const moved = new Map<string, number>();
        let isSized = false;
        for (const row of last?.has(`${id} mdw-big`) ? line.querySelectorAll<HTMLElement>(".mdw-big, .mdw-small") : []) {
          const key = `${id} ${row.className}`;
          const here = wordsOf(row, line.dataset.bigDir);
          const size = getComputedStyle(row).fontSize;
          const before = words.get(key);
          words.set(key, { here, size });
          if (!before || isOlder) continue;
          const isSmaller = parseFloat(size) < parseFloat(before.size);
          if (isLast && isSmaller) {
            seen.sizes++;
            isSized = true;
            continue;
          }
          const left = isLast && row.querySelector(".mdw-cut") ? gone(before.here, here) : 0;
          const old = before.here.slice(left);
          const same = old.findIndex(({ word }, i) => word !== here[i]?.word);
          const kept = same < 0 ? old.length : same;
          const by = !left ? 0 : kept ? here[0].y - old[0].y : NaN;
          if (left) seen.cuts++;
          moved.set(row.className, by);
          for (let i = 0; i < kept; i++) {
            const [dx, dy] = [here[i].x - old[i].x, here[i].y - old[i].y - by];
            if (here[i].inRun || (Math.abs(dx) <= rounding && Math.abs(dy) <= rounding)) continue;
            if (here[i].isAcross && Math.abs(dy) <= rounding) seen.across++;
            else seen.words.push(`${Math.round(now)} ${key.split(" mdw-")[1]} of ${id}: word ${i + 1} of ${here.length} by ${dx.toFixed(1)}, ${dy.toFixed(1)}`);
          }
        }
        // Every row by itself, also the note: one may stand while the other goes.
        for (const row of line.querySelectorAll(".mdw-small, .mdw-big, .mdw-note")) {
          const key = `${id} ${row.className.split(" ")[0]}`;
          const top = row.getBoundingClientRect().top - boxTop;
          rows.set(key, { top, left: wayLeft(row, box) });
          const was = last?.get(key);
          if (was === undefined) continue;
          const by = top + (moved.get(row.className) ?? 0) - was.top;
          // With letters of another size everything stands elsewhere, once.
          if (Number.isNaN(by) || isSized) continue;
          if (by > NOTHING) seen.down.push(`${Math.round(now)} ${key} ${by.toFixed(1)} px`);
          if (by < -NOTHING) isUp = true;
          // The last step of a move takes what was left of it; that is more than 3 px when a slow computer draws few frames.
          if (by < -3 && !isMoving && -by > was.left + NOTHING) seen.jumps.push(`${Math.round(now)} ${key} ${by.toFixed(1)} px`);
        }
        if (!isLast || isMoving) continue;
        const who = line.querySelector(".mdb-who")!.getBoundingClientRect();
        if (who.top < boxTop - NOTHING) seen.hidden.push(`${Math.round(now)} who says ${id} by ${(boxTop - who.top).toFixed(1)}`);
        for (const row of line.querySelectorAll<HTMLElement>(".mdw-small, .mdw-big")) {
          const [first, newest] = [wordsOf(row)[0], wordsOf(row).pop()];
          if (!first || !newest) continue;
          const over = Math.max(newest.end - boxBottom, -(first.y + row.getBoundingClientRect().top - boxTop));
          if (over > NOTHING) seen.hidden.push(`${Math.round(now)} ${row.className} of ${id} by ${over.toFixed(1)}`);
        }
      }
      if (isUp) seen.moves++;
      columns.set(box, rows);
    }
    requestAnimationFrame(step);
  };
  requestAnimationFrame(step);
  return () => { isOn = false; };
}
