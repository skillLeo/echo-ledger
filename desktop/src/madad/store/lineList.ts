// The lines of one column of the call window, in the order they were spoken, and which of them stand in the page. A call
// of three hours has over ten thousand lines: the page holds 60 of them, and the others only as the height they take.

/** Lines that stand in the page at once. */
export const PAGE_LINES = 60;

/** The lines to put in the page, and the height of those left out above and below them. */
export interface PageWindow {
  start: number;
  ids: readonly string[];
  above: number;
  below: number;
}

/** What the page may use of a list. */
export interface LineList {
  /** Every line in order. The same array until a line comes or leaves. */
  ids(): readonly string[];
  subscribe(run: () => void): () => void;
  /** The lines from `start` on: a number, or the line that stands first in the page, so that older lines that come
      above it move nothing. Without a start, the newest ones. */
  window(start?: number | string, count?: number): PageWindow;
  /** The height a line took in the page, with its share of the space between lines. Tells nobody. */
  setHeight(id: string, px: number): void;
  /** The letters got bigger or the column wider: no height is right any more. */
  forgetHeights(): void;
}

/** `startOf` says when a line starts, also of one that has left; `Infinity` for a line it never saw. */
export function createLineList(startOf: (id: string) => number) {
  let ids: readonly string[] = [];
  let changed = false;
  const listeners = new Set<() => void>();

  const heights = new Map<string, number>();
  let measured = 0;
  /** What a line counts with that was never in the page. Taken once: if it followed every new height, thousands of
      such lines above would push the page about. */
  let guess: number | undefined;
  /** The average before the heights were forgotten. It stands in until the page is measured again, so that whoever
      reads further up is not thrown to the top. */
  let before = 0;

  /** The first line that starts after `start`, or already with it. The newest line finds its place at once. */
  function place(start: number, withIt = false): number {
    const isBefore = (id: string) => (withIt ? startOf(id) < start : startOf(id) <= start);
    let to = ids.length;
    if (!to || isBefore(ids[to - 1])) return to;
    let from = 0;
    while (from < to) {
      const middle = (from + to) >> 1;
      if (isBefore(ids[middle])) from = middle + 1;
      else to = middle;
    }
    return from;
  }

  /** The number of a line; of one that has left, the number of the line now in its place. */
  function numberOf(id: string): number {
    let at = place(startOf(id), true);
    while (at < ids.length && ids[at] !== id && startOf(ids[at]) === startOf(id)) at++;
    return at;
  }

  /** The measured height of the lines from `from` to `to`, and how many of them were never measured. */
  function sum(from: number, to: number) {
    let px = 0;
    let unknown = 0;
    for (let i = from; i < to; i++) {
      const height = heights.get(ids[i]);
      if (height === undefined) unknown++;
      else px += height;
    }
    return { px, unknown };
  }

  function heightOf({ px, unknown }: { px: number; unknown: number }): number {
    if (unknown && guess === undefined && heights.size) guess = measured / heights.size;
    return Math.max(0, px) + unknown * (guess ?? before);
  }

  return {
    ids: () => ids,
    subscribe(run: () => void) {
      listeners.add(run);
      return () => void listeners.delete(run);
    },
    window(start: number | string = Infinity, count = PAGE_LINES): PageWindow {
      const size = Math.min(count, PAGE_LINES, ids.length);
      const from = Math.max(0, Math.min(typeof start === "string" ? numberOf(start) : start, ids.length - size));
      const to = from + size;
      // Added up on the nearer side only: a new line costs these 60, not all ten thousand.
      const nearEnd = ids.length - to < from;
      const near = nearEnd ? sum(to, ids.length) : sum(0, from);
      const page = sum(from, to);
      const far = { px: measured - near.px - page.px, unknown: ids.length - heights.size - near.unknown - page.unknown };
      const [above, below] = nearEnd ? [far, near] : [near, far];
      return { start: from, ids: ids.slice(from, to), above: heightOf(above), below: heightOf(below) };
    },
    setHeight(id: string, px: number) {
      if (ids[numberOf(id)] !== id) return;
      measured += px - (heights.get(id) ?? 0);
      heights.set(id, px);
    },
    forgetHeights() {
      if (heights.size) before = measured / heights.size;
      heights.clear();
      measured = 0;
      guess = undefined;
    },

    /** Puts new lines, given in the order they start, in their places. Of lines that start together the later one to
        come stands later; `older` lines were there before the ones that are here already. */
    insert(fresh: readonly string[], older = false) {
      if (!fresh.length) return;
      const next: string[] = [];
      let at = 0;
      for (const id of fresh) {
        for (const to = place(startOf(id), older); at < to; at++) next.push(ids[at]);
        next.push(id);
      }
      for (; at < ids.length; at++) next.push(ids[at]);
      ids = next;
      changed = true;
    },
    remove(which: ReadonlySet<string>) {
      const next = ids.filter((id) => !which.has(id));
      if (next.length === ids.length) return;
      ids = next;
      changed = true;
      for (const id of which) {
        measured -= heights.get(id) ?? 0;
        heights.delete(id);
      }
    },
    /** Tells the page when lines came or left since the last time. */
    tell() {
      if (!changed) return;
      changed = false;
      listeners.forEach((run) => run());
    },
  };
}
