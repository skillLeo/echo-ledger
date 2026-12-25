// The scrolling of one column of captions, outside React. While the reader is at the end, the newest words stand at the
// bottom and everything above goes up together, softly, and only when a new row needs the room. Nothing ever comes
// down: a row that gets fewer words keeps its height, and when a whole line needs less room than before, the newest one
// keeps the rest below its words. When the reader has scrolled up, nothing that is seen moves at all.
import type { LineList, PageWindow } from "../store/lineList";

/** How the lines go up: quick to start, soft to stop. */
const RISE_MS = 180;
const eased = (part: number) => 1 - (1 - part) ** 4;
/** Less than this is no movement, only rounding. */
const STILL = 0.5;
/** Coming down so near to the end is back at the end. */
const NEAR = 24;
/** Lines kept ready above and below those that are seen, and how many more come at once. */
const READY = 10;
const STEP = 25;

/** Where the reader is. Neither: at the end, and the page goes on with the talk. */
export interface Look {
  /** The first line in the page. */
  start?: string;
  /** The newest line when the reader scrolled up. It stays the big one until they are back. */
  big?: string;
}

/** A line that is seen, and where it stands when nothing moves: px from the top of the box. */
interface Place {
  id: string;
  top: number;
}

export type StayPut = ReturnType<typeof stayPut>;

export function stayPut(list: Pick<LineList, "ids" | "setHeight" | "forgetHeights">, look: (at: Look) => void) {
  let box: HTMLElement | undefined;
  let page: HTMLElement | undefined;
  /** What stands in the page. */
  let shown: PageWindow = { start: 0, ids: [], above: 0, below: 0 };
  const lines = new Map<string, { el: HTMLElement; isBig: boolean }>();
  const fresh = new Set<string>();
  /** The height a row, or a whole line, keeps from now on. */
  const rooms = new WeakMap<HTMLElement, number>();
  /** Lines with free room above them: what is left of the place of a line that was taken back. */
  const holes = new Map<HTMLElement, number>();

  let at: Look | undefined;
  let scrollTop = 0;
  let waiting = false;
  /** The letters or the width changed: every height is another one, and nothing is moved softly. */
  let otherSizes = false;
  /** Only the box has another height. */
  let sudden = false;
  /** The lines that are seen, the lowest first. */
  let places: Place[] = [];
  let gap = 0;

  /** What is on its way up: the page, and a line that goes another way than the rest because one between them got a row
   *  more. `px`: how far below its place it stands now. Moved here and not by the browser's own animations: WebKit now and
   *  then says for one frame that such a one stands at its beginning again. */
  const rising = new Map<HTMLElement, { from: number; since: number; px: number }>();
  let frame = 0;
  const left = (el: HTMLElement) => rising.get(el)?.px ?? 0;

  function put(el: HTMLElement, px: number) {
    if (px) rising.get(el)!.px = px;
    else rising.delete(el);
    el.style.transform = px ? `translateY(${px}px)` : "";
  }
  /** Everything stands in its place at once. */
  const stop = () => Array.from(rising.keys()).forEach((el) => put(el, 0));
  function rise(now: number) {
    for (const [el, { from, since }] of Array.from(rising)) {
      const part = Math.max(0, now - since) / RISE_MS;
      put(el, part < 1 ? from * (1 - eased(part)) : 0);
    }
    frame = rising.size ? requestAnimationFrame(rise) : 0;
  }

  const rowsOf = (line: HTMLElement) => line.querySelectorAll<HTMLElement>(".mdw-small, .mdw-big");
  const heightOf = (el: HTMLElement) => el.getBoundingClientRect().height;
  /** Where its first row stands once nothing moves any more: px from the top of the box. */
  const restOf = (line: HTMLElement) => line.getBoundingClientRect().top + (holes.get(line) ?? 0) - left(line) - left(page!) - box!.getBoundingClientRect().top;
  /** Writes both rooms of a line. The one above its words comes on top of the height it keeps. */
  function dress(el: HTMLElement) {
    const [room, hole] = [rooms.get(el), holes.get(el) ?? 0];
    el.style.minBlockSize = room ? `${room + hole}px` : "";
    el.style.paddingBlockStart = hole ? `${hole}px` : "";
  }
  function keep(el: HTMLElement, height: number) {
    if (height <= (rooms.get(el) ?? 0)) return;
    rooms.set(el, height);
    dress(el);
  }
  function free(line: HTMLElement) {
    for (const el of [line, ...Array.from(rowsOf(line))]) if (rooms.delete(el)) dress(el);
  }
  function dig(el: HTMLElement, px: number) {
    holes.set(el, (holes.get(el) ?? 0) + px);
    dress(el);
  }
  function fill() {
    const filled = Array.from(holes.keys());
    holes.clear();
    filled.forEach(dress);
  }

  const isAbove = (line: HTMLElement, by = 0) => line.getBoundingClientRect().bottom + by <= box!.getBoundingClientRect().top;
  /** The lines that are seen, also those that are only on their way out. */
  function seen(): Place[] {
    const out: Place[] = [];
    for (let i = shown.ids.length - 1; i >= 0; i--) {
      const line = lines.get(shown.ids[i])?.el;
      if (!line) continue;
      if (isAbove(line)) break;
      const top = restOf(line);
      if (top < box!.clientHeight) out.push({ id: shown.ids[i], top });
    }
    return out;
  }

  const toEnd = () => void (box!.scrollTop = box!.scrollHeight);
  const toGo = () => box!.scrollHeight - box!.clientHeight - box!.scrollTop;

  /** How far the reader has scrolled since we last knew: the browser tells it only with the next frame, and words may come
   *  before that. A page that got shorter ends higher up, and other sizes change everything: that was not the reader. */
  function unknownWay(): number {
    const way = box!.scrollTop - scrollTop;
    const isReader = !otherSizes && !sudden && (way < -1 ? toGo() > 1 : way > 1 && !!at);
    return isReader ? way : 0;
  }

  /** Each of these lies this much lower than its place and goes up to it. */
  function goUp(ways: [HTMLElement, number][]) {
    // More than half of what is seen is not a movement any more: the talk has jumped, and everything goes with it.
    const isFar = ways.some(([el, by]) => Math.abs(by + left(el)) > box!.clientHeight / 2);
    if (isFar || window.matchMedia?.("(prefers-reduced-motion: reduce)").matches) return stop();
    // What is on its way already starts anew from where it stands: page and lines go in step, or one would run ahead.
    const since = performance.now();
    rising.forEach(({ px }, el) => rising.set(el, { from: px, since, px }));
    for (const [el, by] of ways) {
      const from = by + left(el);
      if (Math.abs(from) >= STILL) rising.set(el, { from, since, px: from });
      put(el, Math.abs(from) >= STILL ? from : 0);
    }
    if (rising.size && !frame) frame = requestAnimationFrame(rise);
  }

  /** The newest words stand at the bottom, and the rest goes up with them. */
  function goOn() {
    const before = otherSizes || sudden ? [] : places.filter(({ id }) => lines.has(id));
    /** By how much each line that was seen before goes up, the lowest first. */
    let ways: number[] = [];
    const measure = () => {
      toEnd();
      ways = before.map(({ id, top }) => top - restOf(lines.get(id)!.el));
    };
    fill();
    measure();
    const newest = lines.get(list.ids()[list.ids().length - 1])?.el;
    if (ways[0] <= -STILL && newest) {
      keep(newest, heightOf(newest) - ways[0]);
      measure();
    }
    // A line between them was taken back. Its place closes only as far as the rest goes up: what stands above it stays.
    for (let i = 1; i < before.length; i++) {
      const next = ways[i] <= -STILL && lines.get(shown.ids[shown.ids.indexOf(before[i].id) + 1])?.el;
      if (!next) continue;
      dig(next, -ways[i]);
      measure();
    }
    // The page goes as the lowest of them does. A line that goes another way goes the difference by itself, and those
    // above it, which nobody has seen yet, go with it.
    const own = new Map(before.map(({ id }, i) => [id, ways[i] - ways[0]]));
    const moves: [HTMLElement, number][] = ways[0] >= STILL ? [[page!, ways[0]]] : [];
    for (let i = shown.ids.length - 1, by = 0, open = own.size; i >= 0; i--) {
      const line = lines.get(shown.ids[i])?.el;
      if (!line) continue;
      if (own.has(shown.ids[i])) open--;
      else if (!open && isAbove(line, (ways[0] ?? 0) + by)) break;
      by = own.get(shown.ids[i]) ?? by;
      if (Math.abs(by) >= STILL) moves.push([line, by]);
    }
    if (moves.length) goUp(moves);
    places = seen();
  }

  /** Nothing that is read moves, whatever comes above it or below. */
  function stay() {
    // From the first line that is seen on. It may have been pushed out of the box.
    const before = otherSizes ? places.slice(-1) : [...places].reverse();
    for (const [i, { id, top }] of before.filter(({ id }) => lines.has(id)).entries()) {
      const { el } = lines.get(id)!;
      const by = top - restOf(el);
      if (Math.abs(by) < STILL) continue;
      if (!i) box!.scrollTop -= by;
      // A line above it was taken back: its place stays free.
      else if (by > 0) dig(el, by);
    }
    scrollTop = box!.scrollTop;
    places = seen();
  }

  /** Measures what was drawn and puts the page where it belongs, before anybody sees it. */
  function settle() {
    waiting = false;
    if (!box || !page) return;
    const way = unknownWay();
    if (otherSizes) {
      list.forgetHeights();
      lines.forEach(({ el }, id) => {
        free(el);
        fresh.add(id);
      });
    }
    if (otherSizes || !gap) gap = parseFloat(getComputedStyle(page).rowGap) || 0;
    // First everything is read, then written: the page is laid out once.
    const rows: [HTMLElement, number][] = [];
    for (const id of fresh) {
      const line = lines.get(id)?.el;
      if (!line) continue;
      rowsOf(line).forEach((row) => rows.push([row, heightOf(row)]));
      list.setHeight(id, heightOf(line) + gap);
    }
    fresh.clear();
    for (const [row, height] of rows) keep(row, height);
    if (way) {
      // Their way counts, not the talk's: every line goes as far as they have scrolled, and not one more.
      places = places.map(({ id, top }) => ({ id, top: top - way }));
      stay();
      scrollTop -= way;
      scrolled();
    } else if (at) stay();
    else {
      goOn();
      scrollTop = box.scrollTop;
    }
    otherSizes = sudden = false;
    // A long call was opened, and its first page was drawn before any height was known: the lines above it get their room.
    if (!at && shown.start && !shown.above && rows.some(([, height]) => height > 0)) look({});
  }

  /** Once for everything that was drawn in this moment. */
  function later() {
    if (waiting) return;
    waiting = true;
    queueMicrotask(settle);
  }

  function resized() {
    otherSizes = true;
    later();
  }

  /** Back to the newest words. The page is put in its place when they are drawn. */
  function toNow() {
    at = undefined;
    places = [];
    // Whatever they scrolled before does not count any more.
    scrollTop = 0;
    look({});
  }

  /** Somebody has scrolled: the reader, or this code. */
  function scrolled() {
    if (!box || !page) return;
    const way = box.scrollTop - scrollTop;
    scrollTop = box.scrollTop;
    if (!at && (way >= 0 || toGo() <= 1)) return;
    if (at && toGo() <= (way > 0 ? NEAR : 1)) return toNow();
    const all = list.ids();
    const now: Look = at ?? { big: all[all.length - 1] };
    if (!at) stop();
    places = seen();
    const first = places.length ? shown.ids.indexOf(places[places.length - 1].id) : -1;
    let { start } = shown;
    // Dragged so far that no line of the page is seen: the share of the way says which ones are.
    if (first < 0) start = Math.round((scrollTop / Math.max(1, scrollTop + toGo())) * all.length) - READY;
    else if (first < READY) start -= STEP;
    else if (shown.ids.length - first - places.length < READY) start += STEP;
    const id = all[Math.min(all.length - 1, Math.max(0, start))];
    if (at && now.start === id) return;
    at = { ...now, start: id };
    look(at);
  }

  return {
    /** The box that scrolls and the part of it that holds the lines. Call the answer when they leave. */
    attach(theBox: HTMLElement, thePage: HTMLElement): () => void {
      [box, page] = [theBox, thePage];
      let width = theBox.clientWidth;
      const watch = typeof ResizeObserver === "undefined" ? undefined : new ResizeObserver(() => {
        if (theBox.clientWidth !== width) resized();
        width = theBox.clientWidth;
        sudden = true;
        // Now, not later: the browser paints right after this.
        settle();
      });
      watch?.observe(theBox);
      document.fonts?.addEventListener("loadingdone", resized);
      return () => {
        watch?.disconnect();
        document.fonts?.removeEventListener("loadingdone", resized);
        cancelAnimationFrame(frame);
        stop();
        frame = 0;
        box = page = undefined;
      };
    },
    /** The page was drawn with these lines. */
    holds(page: PageWindow) {
      shown = page;
      later();
    },
    /** A line was drawn, or with nothing: it has left the page. */
    drawn(id: string, el: HTMLElement | null, isBig = false) {
      if (el) {
        const before = lines.get(id);
        // A line of another size takes only the room it needs.
        if (before && before.isBig !== isBig) free(el);
        lines.set(id, { el, isBig });
        fresh.add(id);
      } else {
        const before = lines.get(id)?.el as HTMLElement;
        rising.delete(before);
        holes.delete(before);
        lines.delete(id);
      }
      later();
    },
    scrolled,
    resized,
    toNow,
  };
}
