// The scrolling of one column of captions, outside React. While the reader is at the end, the newest words stand at the
// bottom and everything above goes up together, softly, and only when a new row needs the room. No row that stands comes
// down: one that gets fewer words keeps its height, the rows under one that gets longer stay where they are, and when a
// whole line needs less room than before, the newest one keeps the rest below its words. When the reader has scrolled up,
// the first row they see stays in its place, and only what lies below a row that gets longer makes room for it, once.
import type { LineList, PageWindow } from "../store/lineList";

/** How everything goes to its place: quick to start, soft to stop. */
const MOVE_MS = 180;
const eased = (part: number) => 1 - (1 - part) ** 4;
/** No frame counts longer than this: a computer that stands still for a moment makes the movement later, not a jump of it. */
const FRAME_MS = 25;
/** Less than this is no movement, only rounding. */
const STILL = 0.5;
/** Coming down so near to the end is back at the end. */
const NEAR = 24;
/** Lines kept ready above and below those that are seen, and how many more come at once. */
const READY = 10;
const STEP = 25;
/** So long after the wheel, a finger or a key the box may still begin to move because of it. */
const HAND_MS = 1000;
/** In a view that does not scroll nothing stands nearer to the top than this. */
const EDGE = 12;
/** What hangs under a line (its note, its buttons) reaches less far below it than this. */
const HANGS = 40;

/** Where the reader is. Neither: at the end, and the page goes on with the talk. */
export interface Look {
  /** The first line in the page. */
  start?: string;
  /** The newest line when the reader scrolled up. It stays the big one until they are back. */
  big?: string;
}

/** A view that does not scroll: its one line has to be seen whole. */
export interface Fitting {
  /** The line is too high by so many px: draws it shorter, at once. Says how far the words of its rows have gone up inside
   *  them; none means that every row is drawn anew. Nothing: it cannot get shorter. */
  shorten(line: HTMLElement, over: number): ReadonlyMap<HTMLElement, number> | undefined;
  /** There is another place for it: the line gets its full size again, at once. Says whether it did not have it. */
  whole(): boolean;
}

/** Where something stands when nothing moves: px from the top of the box. */
interface Spot {
  top: number;
  end: number;
}
/** A line that is seen, and its parts from the top down: the rows of words and the note under them. */
interface Place extends Spot {
  id: string;
  parts: Map<HTMLElement, Spot>;
}
/** How far a line and its parts have gone up from where they stood. Less than nothing: down. */
interface Way {
  top: number;
  parts: Map<HTMLElement, number>;
}
/** On its way to its place. `from`: how far below its place it began (above it: less than nothing), `left`: how far it is
 *  now, `inside`: what it stands in, the nearest first. */
interface Going {
  from: number;
  left: number;
  inside: HTMLElement[];
}

const PARTS = ".mdw-line > :not(.mdw-top), .mdw-top > *";
const isRow = (part: HTMLElement) => !part.matches(".mdw-note, .mdg-place");
/** What the row that went up least did. The note is no row: its place under the line is always free. */
function least({ top, parts }: Way): number {
  const rows = Array.from(parts).flatMap(([part, px]) => (isRow(part) ? px : []));
  return rows.length ? Math.min(...rows) : top;
}

/** Keys that move the box up. In a field they do something else. */
const isKeyUp = ({ key, shiftKey, target }: KeyboardEvent) =>
  (["ArrowUp", "PageUp", "Home"].includes(key) || (key === " " && shiftKey)) && !(target instanceof Element && target.closest("input, textarea, select, [contenteditable]"));

export type StayPut = ReturnType<typeof stayPut>;

export function stayPut(list: Pick<LineList, "ids" | "setHeight" | "forgetHeights">, look: (at: Look) => void, fitting?: Fitting) {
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
  /** Lines above those that are seen, while the page goes on with the talk. They are plain blocks as high as before
   *  (captionBox.css), so they add little to what a new word costs. Their words stay where they are: whoever copies them or
   *  listens to the screen has them all. */
  const far = new Set<HTMLElement>();

  let at: Look | undefined;
  /** Where the box was scrolled to when we last knew, and how far the reader has scrolled since, before the page changed. */
  let scrollTop = 0;
  let ahead = 0;
  let waiting = false;
  /** The letters or the width changed: every height is another one, and nothing is moved softly. */
  let otherSizes = false;
  /** The window has another height or shape, and everything goes along with its edge. Or the newest line is drawn anew. */
  let sudden = false;
  /** The height of the window, and how it shares out its room (frame/size.ts). A window that opens takes the shape its width
   *  says, until it knows what kind of window it is: then the strip under the box can get much lower. */
  let shape = "";
  const shapeNow = () => `${window.innerHeight} ${box!.closest<HTMLElement>(".mdf")?.dataset.strip}`;
  /** There is another place for the line that has to fit. */
  let anew = false;
  /** The line that the view opens at. */
  let opensAt: string | undefined;
  /** The lines that are seen, the lowest first. */
  let places: Place[] = [];
  let gap = 0;

  /** The pointer is down: on the bar, or it marks words. */
  let isHeld = false;
  let handUntil = -Infinity;
  const touched = () => void (handUntil = performance.now() + HAND_MS);
  const letGo = () => {
    isHeld = false;
    touched();
  };

  /** What is on its way to its place: the page, a line that goes another way than the page, and a part that goes another
   *  way than its line. Moved here and not by the browser's own animations: WebKit now and then says for one frame that such
   *  a one stands at its beginning again. */
  const moving = new Map<HTMLElement, Going>();
  /** The way of the page where its lines go one by one (see oneByOne). */
  let whole: Going | undefined;
  /** Lines in which a row comes out from behind the next one. */
  const covered = new Set<HTMLElement>();
  /** How long they are on their way, and when the last frame was. */
  let passed = 0;
  let drawnAt = 0;
  let frame = 0;
  /** How far the first of them is from its place. What does not go by itself goes with what it stands in. */
  const left = (...els: HTMLElement[]) => els.map((el) => moving.get(el)?.left).find((px) => px !== undefined) ?? 0;

  /** In whole dots of the screen: words stay sharp on their way, and a row that stands in a moving line really stands. The
   *  nearest dot, or slow frames would end the movement with a jump; but none further than where it began. */
  function draw(rest: number) {
    const dots = window.devicePixelRatio || 1;
    for (const it of moving.values()) {
      const far = Math.abs(it.from) * dots;
      it.left = (Math.sign(it.from) * Math.min(Math.floor(far), Math.round(far * rest))) / dots;
    }
    for (const [el, { left: px, inside }] of moving) {
      const by = px - left(...inside);
      el.style.transform = by ? `translateY(${by}px)` : "";
    }
  }
  /** Everything stands in its place at once. */
  function stop() {
    for (const el of moving.keys()) el.style.transform = "";
    for (const line of covered) line.removeAttribute("data-covers");
    moving.clear();
    covered.clear();
    whole = undefined;
  }
  function step(now: number) {
    passed += Math.min(FRAME_MS, Math.max(0, now - drawnAt));
    drawnAt = now;
    if (passed < MOVE_MS) draw(1 - eased(passed / MOVE_MS));
    else {
      stop();
      // Now, while no word waits for it: the next one would come later to the screen.
      if (!at && !fitting) {
        places = seen();
        markFar();
      }
    }
    frame = moving.size ? requestAnimationFrame(step) : 0;
  }

  const rowsOf = (line: HTMLElement) => line.querySelectorAll<HTMLElement>(".mdw-small, .mdw-big");
  const heightOf = (el: Element) => el.getBoundingClientRect().height;
  /** The height of a line with the places without sound under it (MissingSound.tsx): they come and go with it. */
  function withMissing(line: HTMLElement): number {
    let px = heightOf(line);
    for (let next = line.nextElementSibling; next?.matches(".mdb-missing"); next = next.nextElementSibling) px += heightOf(next) + gap;
    return px;
  }
  function spotOf(el: HTMLElement, away: number): Spot {
    const { top, bottom } = el.getBoundingClientRect();
    return { top: top - away, end: bottom - away };
  }
  /** Where a line and its parts stand once nothing moves any more. */
  function placeOf(id: string): Place {
    const { el } = lines.get(id)!;
    const zero = box!.getBoundingClientRect().top;
    const { top, end } = spotOf(el, zero + left(el, page!));
    const parts = new Map<HTMLElement, Spot>();
    el.querySelectorAll<HTMLElement>(PARTS).forEach((part) => {
      const spot = spotOf(part, zero + left(part, el, page!));
      // One that is not drawn stands nowhere.
      if (spot.end > spot.top) parts.set(part, spot);
    });
    return { id, top: top + (holes.get(el) ?? 0), end, parts };
  }
  function wayOf({ id, top, parts }: Place): Way {
    const now = placeOf(id);
    const ways = new Map<HTMLElement, number>();
    for (const [part, was] of parts) {
      const is = now.parts.get(part);
      if (is) ways.set(part, was.top - is.top);
    }
    return { top: top - now.top, parts: ways };
  }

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
  /** A row keeps the height it was drawn with. That is written into the page only once its words need less: writing it for every new
   *  row would make the browser lay out the page once more for each of them. Says whether it was written. */
  function keepRow(row: HTMLElement, height: number): boolean {
    if (height >= (rooms.get(row) ?? 0)) return void rooms.set(row, height), false;
    dress(row);
    return true;
  }
  const release = (el: HTMLElement) => void (rooms.delete(el) && dress(el));
  const free = (line: HTMLElement) => [line, ...Array.from(rowsOf(line))].forEach(release);
  function dig(el: HTMLElement, px: number) {
    holes.set(el, (holes.get(el) ?? 0) + px);
    dress(el);
  }
  function fill() {
    const filled = Array.from(holes.keys());
    holes.clear();
    filled.forEach(dress);
  }

  /** At the end, and nothing moves: says which lines stand above those that are seen. A note hangs on the place of its line, "Corrected"
   *  has a row of its own, and "Right: 15%" has its name only from what is drawn in it, so a line with one of them stays as it is. */
  function markFar() {
    const upTo = shown.ids.indexOf(places[places.length - 1]?.id);
    for (let i = 0; i < upTo; i++) {
      const line = lines.get(shown.ids[i])?.el;
      if (!line || far.has(line) || line.querySelector(".mdw-note, .mdw-was, .mdg-right")) continue;
      far.add(line);
      line.setAttribute("data-far", "");
    }
  }
  function isNear(line: HTMLElement) {
    if (far.delete(line)) line.removeAttribute("data-far");
  }
  /** The window got higher or the letters smaller: lines come into sight again without anybody scrolling. */
  function seenAreNear() {
    for (const { id } of places) isNear(lines.get(id)!.el);
  }
  const noneIsFar = () => far.forEach(isNear);

  /** The lines that are seen, also those that are only on their way out. */
  function seen(): Place[] {
    const out: Place[] = [];
    for (let i = shown.ids.length - 1; i >= 0; i--) {
      const line = lines.get(shown.ids[i])?.el;
      if (!line) continue;
      if (line.getBoundingClientRect().bottom <= box!.getBoundingClientRect().top) break;
      const place = placeOf(shown.ids[i]);
      if (place.top < box!.clientHeight) out.push(place);
    }
    return out;
  }

  const toEnd = () => void (box!.scrollTop = box!.scrollHeight);
  const toGo = () => box!.scrollHeight - box!.clientHeight - box!.scrollTop;

  /** Whether the reader has left the newest words. Only a hand does that. Any other way up was the browser's own: WebKit
   *  moves the box when a line leaves the page, and a page that got shorter ends higher up. */
  const hasLeft = (way: number) => way < 0 && toGo() > 1 && (isHeld || performance.now() < handUntil);

  /** The page goes as a whole where it has a picture of its own: nothing is drawn again for that. On a Mac it has none
   *  (captionBox.css), and with each step the browser would draw all its lines again, also the many above that nobody sees.
   *  There what is seen on the way goes by itself, and just as far: the lines, and the rows between them (MissingSound.tsx). */
  function oneByOne(all: Going, next: typeof moving) {
    const zero = box!.getBoundingClientRect().top;
    const isAbove = (el: HTMLElement) => {
      const { top, end } = spotOf(el, zero + left(el, page!));
      if (Math.max(end, end + all.from) + HANGS <= 0) return true;
      if (Math.min(top, top + all.from) < box!.clientHeight && !next.has(el)) next.set(el, { ...all });
      return false;
    };
    page!.querySelectorAll<HTMLElement>(":scope > .mdb-missing").forEach(isAbove);
    for (let i = shown.ids.length - 1; i >= 0; i--) {
      const line = lines.get(shown.ids[i])?.el;
      if (line && isAbove(line)) return;
    }
  }

  /** What was seen starts from where it stood and goes to its new place. What is new comes along with its neighbour. */
  function move(before: readonly Place[], ways: readonly Way[]) {
    const isWay = (px: number) => Math.abs(px) >= STILL;
    if (!ways.some(({ top, parts }) => isWay(top) || Array.from(parts.values()).some(isWay))) {
      // Nothing begins. But what came into sight in the middle of the way goes along: the window got higher, or a line was
      // taken back and those above it came down.
      if (whole) {
        oneByOne(whole, moving);
        draw(1 - eased(passed / MOVE_MS));
      }
      return;
    }
    const next: typeof moving = new Map();
    const start = (from: number, el: HTMLElement, ...inside: HTMLElement[]) => {
      const along = inside.map((it) => next.get(it)?.from).find((px) => px !== undefined) ?? 0;
      if (isWay(from - along)) next.set(el, { from, left: 0, inside });
    };
    const known = new Map(before.map(({ id }, i) => [id, ways[i]]));
    const lowest = lines.get(before[0].id)!.el;
    start(ways[0].top + left(lowest, page!), page!);
    // A new line under them comes with the last row that was there.
    const [row, by] = Array.from(ways[0].parts).filter(([part]) => isRow(part)).pop() ?? [lowest, ways[0].top];
    let from = by + left(row, lowest, page!);
    const under: HTMLElement[] = [];
    for (let i = shown.ids.length - 1, open = known.size; i >= 0; i--) {
      const line = lines.get(shown.ids[i])?.el;
      if (!line) continue;
      const way = known.get(shown.ids[i]);
      if (way) {
        open--;
        from = way.top + left(line, page!);
      } else if (!open && spotOf(line, box!.getBoundingClientRect().top + left(line, page!)).end + from <= 0) break;
      start(from, line, page!);
      let above = from;
      way?.parts.forEach((px, part) => {
        const own = px + left(part, line, page!);
        start(own, part, line, page!);
        if (above - own >= STILL) under.push(line);
        above = own;
      });
    }
    const all = at || fitting || getComputedStyle(page!).willChange === "transform" ? undefined : next.get(page!);
    if (all && next.delete(page!)) oneByOne(all, next);
    stop();
    // More than half of what is seen is not a movement any more: the talk has jumped, and everything goes with it.
    const isFar = Array.from(next.values()).some(({ from }) => Math.abs(from) > box!.clientHeight / 2);
    if (isFar || window.matchMedia?.("(prefers-reduced-motion: reduce)").matches) return;
    // What was on its way already starts anew from where it stands: all go in step, or one would run ahead.
    next.forEach((it, el) => moving.set(el, it));
    whole = all;
    for (const line of under) covered.add(line).forEach((it) => it.setAttribute("data-covers", ""));
    passed = 0;
    drawnAt = performance.now();
    draw(1);
    if (moving.size && !frame) frame = requestAnimationFrame(step);
  }

  /** How much room there is above the highest part of a line. Less than nothing: it is too high. */
  function above(id: string): number {
    const { top, parts } = placeOf(id);
    return Math.min(top, ...Array.from(parts.values(), (part) => part.top)) - EDGE;
  }

  /** The newest line has no room and was drawn shorter: everything goes to its place when that is done. */
  function isDrawnShorter(id: string): boolean {
    const { el } = lines.get(id)!;
    const over = -above(id);
    if (over < STILL) return false;
    const up = fitting!.shorten(el, over);
    if (!up?.size) {
      // Every row is drawn anew, or it is as short as it gets: what they only keep goes.
      free(el);
      sudden ||= up !== undefined;
      return up !== undefined;
    }
    const parts = places.find((place) => place.id === id)?.parts;
    release(el);
    up.forEach((px, row) => {
      release(row);
      const stood = parts?.get(row);
      // What is its first word now stood so far below the first one.
      if (stood) parts!.set(row, { ...stood, top: stood.top + px });
    });
    return true;
  }

  /** The newest words stand at the bottom, and the rest goes up with them. Says when there is more to draw first. */
  function goOn(): boolean {
    const before = otherSizes || sudden ? [] : places.filter(({ id }) => lines.has(id));
    let ways: Way[] = [];
    const measure = () => {
      toEnd();
      ways = before.map(wayOf);
    };
    fill();
    measure();
    const last = list.ids()[list.ids().length - 1];
    const newest = lines.get(last)?.el;
    // A window that is hidden has no height, and then nothing fits.
    if (fitting && newest && box!.clientHeight) {
      if (isDrawnShorter(last)) return false;
      measure();
    }
    // Twice at most: under a line that stands where it began, the first px only fill the free room.
    for (let i = 0; i < 2 && newest && before.length && least(ways[0]) <= -STILL; i++) {
      keep(newest, heightOf(newest) - least(ways[0]));
      measure();
    }
    // A line between them was taken back. Its place closes only as far as the rest goes up: what stands above it stays.
    for (let i = 1; i < before.length; i++) {
      const next = least(ways[i]) <= -STILL && lines.get(shown.ids[shown.ids.indexOf(before[i].id) + 1])?.el;
      if (!next) continue;
      dig(next, -least(ways[i]));
      measure();
    }
    move(before, ways);
    places = seen();
    return true;
  }

  /** The first row that is seen stays where it is, whatever comes above it or below. */
  function stay() {
    const before = places.filter(({ id }) => lines.has(id));
    const first = before[before.length - 1];
    if (first) {
      const way = wayOf(first);
      const [row] = Array.from(first.parts).find(([part, { end }]) => isRow(part) && end > 0) ?? [];
      const by = (row && way.parts.get(row)) ?? way.top;
      if (Math.abs(by) >= STILL) box!.scrollTop -= by;
    }
    if (!otherSizes && first) {
      // A line above one of them was taken back: its place stays free.
      for (let i = before.length - 2; i >= 0; i--) {
        const up = wayOf(before[i]).top;
        if (up >= STILL) dig(lines.get(before[i].id)!.el, up);
      }
      move(before, before.map(wayOf));
    }
    scrollTop = box!.scrollTop;
    places = seen();
  }

  /** Measures what was drawn and puts the page where it belongs, before anybody sees it. */
  function settle() {
    waiting = false;
    if (!box || !page) return;
    // Asked here and not when the browser says that the box has another height: a word can come before that. When only the box
    // has another one, what stands under it got lower or higher: that brings no row down.
    const now = shapeNow();
    if (now !== shape) {
      shape = now;
      sudden = anew = true;
    }
    if (anew) {
      anew = false;
      // Then it is drawn again, and this runs once more.
      if (fitting?.whole()) return;
    }
    const way = otherSizes || sudden ? 0 : ahead;
    ahead = 0;
    if (otherSizes) {
      stop();
      list.forgetHeights();
      lines.forEach(({ el }, id) => {
        free(el);
        fresh.add(id);
      });
    }
    if (otherSizes || !gap) gap = parseFloat(getComputedStyle(page).rowGap) || 0;
    // First everything is read, then written: the page is laid out once.
    const drawn = Array.from(fresh).flatMap((id) => {
      const el = lines.get(id)?.el;
      return el ? [{ id, el, high: withMissing(el), rows: Array.from(rowsOf(el), (row) => [row, heightOf(row)] as const) }] : [];
    });
    fresh.clear();
    const kept = drawn.filter(({ rows }) => rows.filter(([row, height]) => keepRow(row, height)).length > 0);
    for (const { id, high } of drawn) list.setHeight(id, high + gap);
    for (const { id, el } of kept) list.setHeight(id, withMissing(el) + gap);
    if (way) {
      // Their way counts, not the talk's: every line goes as far as they have scrolled, and not one more.
      const shifted = ({ top, end }: Spot): Spot => ({ top: top - way, end: end - way });
      places = places.map((place) => ({ ...place, ...shifted(place), parts: new Map(Array.from(place.parts, ([part, spot]) => [part, shifted(spot)])) }));
      stay();
      went(way);
    } else if (at) stay();
    else {
      if (!goOn()) return;
      scrollTop = box.scrollTop;
      seenAreNear();
      // While they go up the browser has enough to do: then when they are there (step).
      if (!fitting && !moving.size) markFar();
    }
    otherSizes = sudden = false;
    // The older lines fade out at the top: it begins below that.
    const opens = opensAt !== undefined && lines.has(opensAt) ? placeOf(opensAt).top - (parseFloat(getComputedStyle(box).paddingTop) || 0) : 0;
    opensAt = undefined;
    if (opens < 0) {
      // It is higher than the box: they read it from its beginning.
      box.scrollTop += opens;
      const up = box.scrollTop - scrollTop;
      scrollTop = box.scrollTop;
      went(up);
    }
    // A long call was opened, and its first page was drawn before any height was known: the lines above it get their room.
    if (!at && shown.start && !shown.above && drawn.some(({ high }) => high > 0)) look({});
  }

  /** Once for everything that was drawn in this moment. */
  function later() {
    if (waiting) return;
    waiting = true;
    queueMicrotask(settle);
  }

  function resized() {
    otherSizes = anew = true;
    later();
  }

  /** Back to the newest words. The page is put in its place when they are drawn. */
  function toNow() {
    at = undefined;
    places = [];
    // Whatever they scrolled before does not count any more.
    scrollTop = handUntil = 0;
    look({});
  }

  /** The reader has scrolled so far. */
  function went(way: number) {
    if (at && toGo() <= (way > 0 ? NEAR : 1)) return toNow();
    const all = list.ids();
    const now: Look = at ?? { big: all[all.length - 1] };
    if (!at) {
      stop();
      noneIsFar();
    }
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

  /** The box was scrolled: by the reader, by this code, or by the browser itself. */
  function scrolled() {
    if (!box || !page) return;
    const way = box.scrollTop - scrollTop;
    scrollTop = box.scrollTop;
    ahead = 0;
    if (!fitting && (at || hasLeft(way))) went(way);
    // Nobody has, or the view does not scroll: back to the newest words.
    else if (toGo() > 1) later();
  }

  return {
    /** The box that scrolls, the part of it that holds the lines, and the faces of the letters, each when it is there. Call the
     *  answer when they leave. */
    attach(theBox: HTMLElement, thePage: HTMLElement, faces: readonly Promise<unknown>[]): () => void {
      [box, page] = [theBox, thePage];
      let width = theBox.clientWidth;
      shape = shapeNow();
      const watch = typeof ResizeObserver === "undefined" ? undefined : new ResizeObserver(() => {
        if (theBox.clientWidth !== width) resized();
        width = theBox.clientWidth;
        // Now, not later: the browser paints right after this.
        settle();
      });
      watch?.observe(theBox);
      const gone = new AbortController();
      const { signal } = gone;
      for (const face of faces) void face.then(resized);
      theBox.addEventListener("wheel", ({ deltaY }) => deltaY < 0 && touched(), { signal, passive: true });
      for (const type of ["touchstart", "touchmove", "touchend"] as const) theBox.addEventListener(type, touched, { signal, passive: true });
      theBox.addEventListener("pointerdown", () => void (isHeld = true), { signal });
      for (const type of ["pointerup", "pointercancel"] as const) window.addEventListener(type, () => isHeld && letGo(), { signal });
      // After the bar was dragged, Chromium does not say that the pointer is up.
      window.addEventListener("pointermove", ({ buttons }) => isHeld && !buttons && letGo(), { signal });
      window.addEventListener("keydown", (event) => isKeyUp(event) && touched(), { signal });
      // The browser would go to the last line of the page, and that is not always the newest one.
      theBox.addEventListener("keydown", (event) => {
        if (event.key !== "End" && !(event.key === "ArrowDown" && event.metaKey)) return;
        event.preventDefault();
        if (at) toNow();
      }, { signal });
      return () => {
        watch?.disconnect();
        gone.abort();
        cancelAnimationFrame(frame);
        stop();
        frame = 0;
        box = page = undefined;
      };
    },
    /** The page is about to change. What the reader scrolled until now is theirs; what the box does from here on is not. */
    before() {
      if (!box || waiting) return;
      const way = box.scrollTop - scrollTop;
      ahead = Math.abs(way) > 1 && (at || hasLeft(way)) ? way : 0;
    },
    /** The page was drawn with these lines. */
    holds(page: PageWindow) {
      shown = page;
      later();
    },
    /** A line was drawn, or with nothing: it has left the page. */
    drawn(id: string, el: HTMLElement | null, isBig = false) {
      const before = lines.get(id);
      if (el) {
        // A line of another size takes only the room it needs.
        if (before && before.isBig !== isBig) free(el);
        // It may have a note now, or be of another height.
        isNear(el);
        lines.set(id, { el, isBig });
        fresh.add(id);
      } else {
        if (before) {
          holes.delete(before.el);
          far.delete(before.el);
        }
        lines.delete(id);
      }
      later();
    },
    scrolled,
    resized,
    toNow,
    /** The view was opened to read this line. */
    opens(id: string) {
      opensAt = id;
      later();
    },
  };
}
