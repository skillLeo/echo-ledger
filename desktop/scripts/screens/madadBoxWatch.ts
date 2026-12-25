// Looks at the caption box in every frame and writes down each movement a reader would call a jump: a line that comes
// down, a line that is suddenly elsewhere, and a word that moves although only words after it changed.
import type { BoxPage } from "./madadBox";

type Seen = BoxPage["seen"];
interface Row {
  top: number;
  small: Element | null;
}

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
  /** A name of Latin words in a right-to-left row goes on to its other side: there its first words must move. */
  inRun: boolean;
  /** These words run the other way than the side they are lined up with, so they make room for each new one. */
  isAcross: boolean;
}

/** Where each word of a row stands, from the row's own beginning. */
function wordsOf(row: Element, bigDir?: string): Word[] {
  const box = row.getBoundingClientRect();
  const isRtl = getComputedStyle(row).direction === "rtl";
  const out: Word[] = [];
  const texts = document.createTreeWalker(row, NodeFilter.SHOW_TEXT);
  for (let node = texts.nextNode(); node; node = texts.nextNode()) {
    for (const match of (node.textContent ?? "").matchAll(/\S+/g)) {
      const range = document.createRange();
      range.setStart(node, match.index);
      range.setEnd(node, match.index + match[0].length);
      const rect = range.getClientRects()[0];
      if (!rect) continue;
      const own = node.parentElement?.closest<HTMLElement>("[dir]");
      out.push({
        word: match[0], x: isRtl ? box.right - rect.right : rect.left - box.left, y: rect.top - box.top,
        inRun: isRtl && !!node.parentElement?.closest("bdi:not([dir])"), isAcross: own?.dir !== bigDir,
      });
    }
  }
  return out;
}

export function watchBox(seen: Seen): () => void {
  let isOn = true;
  let before = 0;
  const columns = new Map<Element, Map<string, Row>>();
  const words = new Map<string, ReturnType<typeof wordsOf>>();
  const step = (now: number) => {
    if (!isOn) return;
    if (before) seen.frames.push(now - before);
    before = now;
    seen.lines = Math.max(seen.lines, document.querySelectorAll(".mdw-line").length);
    for (const box of document.querySelectorAll(".mdb-box")) {
      const { top: boxTop, bottom: boxBottom } = box.getBoundingClientRect();
      const page = box.querySelector(".mdw-lines, .mdb-last")!;
      const isMoving = [page, ...page.querySelectorAll(".mdw-line")].some((el) => (el as HTMLElement).style.transform || el.parentElement?.style.transform);
      const rows = new Map<string, Row>();
      const last = columns.get(box);
      let gone = false;
      for (const line of box.querySelectorAll(".mdw-line")) {
        const rect = line.getBoundingClientRect();
        if (rect.bottom < boxTop || rect.top > boxBottom) continue;
        const id = keyOf(line);
        // Its first words, not its box: there may be free room above them.
        const first = line.querySelector(".mdw-small, .mdw-big")!.getBoundingClientRect();
        rows.set(id, { top: first.top - boxTop, small: line.querySelector(".mdw-small") });
        const was = last?.get(id);
        if (!was) continue;
        const by = rows.get(id)!.top - was.top;
        if (by > NOTHING) seen.down.push(`${Math.round(now)} ${id} ${by.toFixed(1)} px`);
        if (by < -NOTHING) gone = true;
        if (by < -3 && !isMoving) seen.jumps.push(`${Math.round(now)} ${id} ${by.toFixed(1)} px`);
        for (const row of line.querySelectorAll(".mdw-big, .mdw-small")) {
          const key = `${id} ${row.className}`;
          const here = wordsOf(row, (line as HTMLElement).dataset.bigDir);
          const old = words.get(key) ?? [];
          const same = old.findIndex(({ word }, i) => word !== here[i]?.word);
          const kept = same < 0 ? old.length : same;
          const isOlder = line.classList.contains("mdw-line--old");
          for (let i = 0; i < kept && !isOlder; i++) {
            const [dx, dy] = [here[i].x - old[i].x, here[i].y - old[i].y];
            if (here[i].inRun || (Math.abs(dx) <= NOTHING && Math.abs(dy) <= NOTHING)) continue;
            if (here[i].isAcross && Math.abs(dy) <= NOTHING) seen.across++;
            else seen.words.push(`${Math.round(now)} ${key.split(" mdw-")[1]} of ${id}: word ${i + 1} of ${here.length} by ${dx.toFixed(1)}, ${dy.toFixed(1)}`);
          }
          words.set(key, here);
        }
      }
      if (gone) seen.moves++;
      columns.set(box, rows);
    }
    requestAnimationFrame(step);
  };
  requestAnimationFrame(step);
  return () => { isOn = false; };
}
