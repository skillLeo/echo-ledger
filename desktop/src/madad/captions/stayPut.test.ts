import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createLineList, type PageWindow } from "../store/lineList";
import { stayPut, type Look } from "./stayPut";

const GAP = 18;
/** Between the rows of one line. */
const ROWS = 6;
/** Under the newest line, for its note. */
const NOTE = 30;
/** An older line is written in smaller letters. */
const OLDER = 0.7;
const px = (value: string) => parseFloat(value) || 0;

interface Part {
  el: HTMLElement;
  words: number;
  isNote?: boolean;
}
interface Drawn {
  el: HTMLElement;
  /** Its rows from the top down, and its note. */
  parts: Part[];
  /** The heights that its rows were drawn with. */
  heights: string;
  isBig: boolean;
}
/** The height of the words of a line, or of each of its rows, while it is the newest. Nothing: it was taken back. */
type Words = number | number[] | undefined;

interface Setup {
  height?: number;
  width?: number;
  /** The newest line has a note under it. */
  notes?: boolean;
  /** The browser moves the box by itself when the first line leaves the page. */
  webkit?: boolean;
}

/** A column of lines with real heights, which jsdom does not have. `commit` draws what changed, as React does. */
function column({ height = 500, width = 400, notes = false, webkit = false }: Setup = {}) {
  const words = new Map<string, number[]>();
  const starts = new Map<string, number>();
  const list = createLineList((id) => starts.get(id) ?? Infinity);
  const [box, page] = [document.createElement("div"), document.createElement("div")];
  box.append(page);
  document.body.append(box);
  page.style.rowGap = `${GAP}px`;
  const here = new Map<string, Drawn>();
  let room: PageWindow = { start: 0, ids: [], above: 0, below: 0 };
  let scroll = 0;
  let size = 1;
  let at: Look = {};
  let resize = () => {};
  /** Goes up with everything that can give a line another place. */
  let version = 0;
  vi.stubGlobal("ResizeObserver", class {
    constructor(run: () => void) { resize = run; }
    observe() {}
    disconnect() {}
  });

  const rowHeight = (line: Drawn, { el, words }: Part) => Math.max(words * size * (line.isBig ? 1 : OLDER) * (400 / width), px(el.style.minBlockSize));
  const rowsOf = (line: Drawn) => line.parts.filter(({ isNote }) => !isNote);
  const lineHeight = (line: Drawn) => {
    const rows = rowsOf(line);
    return Math.max(px(line.el.style.minBlockSize), px(line.el.style.paddingBlockStart) + rows.reduce((sum, row) => sum + rowHeight(line, row), 0) + (rows.length - 1) * ROWS);
  };
  const lifted = (el: HTMLElement) => px(el.style.transform.replace("translateY(", ""));
  /** The lines one under the other. Measured again only when something changed, as a browser does. */
  let stack = { of: -1, tops: new Map<Drawn, number>(), end: 0 };
  function stacked() {
    if (stack.of === version) return stack;
    const tops = new Map<Drawn, number>();
    let end = 0;
    for (const id of room.ids) {
      const line = here.get(id);
      if (!line) continue;
      if (tops.size) end += GAP;
      tops.set(line, end);
      end += lineHeight(line);
    }
    return (stack = { of: version, tops, end: end + (notes ? NOTE : 0) });
  }
  /** Where everything stands now, from the top of the box. */
  function layout() {
    const { tops, end } = stacked();
    const content = room.above + end + room.below;
    const scrolled = Math.max(0, Math.min(scroll, content - height));
    const pageTop = Math.max(0, height - content) + room.above - scrolled + lifted(page);
    const topOf = (line: Drawn) => pageTop + tops.get(line)! + lifted(line.el);
    function partTop(line: Drawn, part: Part) {
      let top = topOf(line) + lifted(part.el);
      if (part.isNote) return top + lineHeight(line) + 2;
      top += px(line.el.style.paddingBlockStart);
      for (const row of rowsOf(line)) {
        if (row === part) break;
        top += rowHeight(line, row) + ROWS;
      }
      return top;
    }
    return { content, scrolled, pageTop, topOf, partTop };
  }
  const rect = (top: number, tall: number) => ({ top, bottom: top + tall, height: tall }) as DOMRect;

  Object.defineProperties(box, {
    clientHeight: { get: () => height },
    clientWidth: { get: () => width },
    scrollHeight: { get: () => Math.max(height, layout().content) },
    scrollTop: { get: () => layout().scrolled, set: (to: number) => { scroll = to; scroll = layout().scrolled; } },
  });
  box.getBoundingClientRect = () => rect(0, height);
  page.getBoundingClientRect = () => rect(layout().pageTop, 0);

  /** Only what the code under test asks of an element. jsdom's own ones are far too slow to be measured this often. */
  const element = (more: object) => {
    const marks = new Set<string>();
    const room = { minBlockSize: "", paddingBlockStart: "" };
    const style = { transform: "" };
    for (const name of ["minBlockSize", "paddingBlockStart"] as const) {
      Object.defineProperty(style, name, { get: () => room[name], set: (to: string) => { room[name] = to; version++; } });
    }
    const rest = { setAttribute: (name: string) => marks.add(name), removeAttribute: (name: string) => marks.delete(name), hasAttribute: (name: string) => marks.has(name) };
    return { style, ...rest, ...more } as unknown as HTMLElement;
  };
  function make(id: string): Drawn {
    const el = element({
      querySelectorAll: (which: string) => (which.includes("*") ? line.parts : rowsOf(line)).map((part) => part.el),
      getBoundingClientRect: () => rect(layout().topOf(line), lineHeight(line)),
    });
    const line: Drawn = { el, parts: [], heights: "", isBig: false };
    here.set(id, line);
    return line;
  }
  /** The rows keep their elements; a note comes and goes. */
  function draw(line: Drawn, heights: number[], isBig: boolean) {
    const part = (words: number, isNote = false): Part => {
      const it: Part = { words, isNote, el: element({ matches: () => !isNote, getBoundingClientRect: () => rect(layout().partTop(line, it), isNote ? NOTE - 4 : rowHeight(line, it)) }) };
      return it;
    };
    const rows = rowsOf(line);
    const note = line.parts.find(({ isNote }) => isNote) ?? part(0, true);
    const next = heights.map((words, i) => (rows[i] ? Object.assign(rows[i], { words }) : part(words)));
    Object.assign(line, { isBig, heights: String(heights), parts: notes && isBig ? [...next, note] : next });
  }

  const stay = stayPut(list, (to) => { at = to; commit(); });
  function commit() {
    stay.before();
    version++;
    const next = list.window(at.start);
    const [first] = room.ids;
    const moves = webkit && first !== undefined && !next.ids.includes(first) && here.has(first) ? lineHeight(here.get(first)!) + GAP : 0;
    const was = box.scrollTop;
    for (const id of [...here.keys()]) if (!next.ids.includes(id)) { here.delete(id); stay.drawn(id, null); }
    const all = list.ids();
    const newest = at.big ?? all[all.length - 1];
    for (const id of next.ids) {
      const line = here.get(id) ?? make(id);
      const isBig = id === newest;
      if (line.heights === String(words.get(id)) && line.isBig === isBig) continue;
      draw(line, words.get(id)!, isBig);
      stay.drawn(id, line.el, isBig);
    }
    room = next;
    version++;
    if (moves) box.scrollTop = was - moves;
    stay.holds(next);
  }
  const leave = stay.attach(box, page);

  return {
    stay, list, box, leave,
    /** The lines of this moment. */
    async say(changes: Record<string, Words>, order = Object.keys(changes)) {
      const fresh = order.filter((id) => changes[id] !== undefined && !words.has(id));
      for (const id of fresh) starts.set(id, Number(id.replace(/\D/g, "")));
      for (const id of order) {
        const now = changes[id];
        if (now === undefined) words.delete(id);
        else words.set(id, [now].flat());
      }
      list.insert(fresh);
      list.remove(new Set(order.filter((id) => changes[id] === undefined)));
      commit();
      await Promise.resolve();
    },
    /** The next frames of the screen. */
    frames(count: number, after = () => {}) {
      for (let i = 0; i < count; i++) { vi.advanceTimersToNextFrame(); after(); }
    },
    /** The reader turns the wheel. The browser says that the box has moved with the next frame. */
    wheel(by: number) {
      box.dispatchEvent(new WheelEvent("wheel", { deltaY: by }));
      box.scrollTop += by;
    },
    async scroll(to: number) {
      this.wheel(to - box.scrollTop);
      stay.scrolled();
      await Promise.resolve();
    },
    /** The box moves, and nobody touched anything. */
    async moved(by: number) {
      box.scrollTop += by;
      stay.scrolled();
      await Promise.resolve();
    },
    async letters(by: number) { size = by; version++; stay.resized(); await Promise.resolve(); },
    /** The window gets higher or lower, and the box with it. */
    async tall(to: number) { vi.stubGlobal("innerHeight", window.innerHeight + to - height); await this.onlyBox(to); },
    /** What stands under the box got lower or higher. The window is as it was. */
    async onlyBox(to: number) { height = to; version++; resize(); await Promise.resolve(); },
    async wide(to: number) { width = to; version++; resize(); await Promise.resolve(); },
    look: () => at,
    ids: () => room.ids,
    /** Where each row that is seen begins, from the top of the box: `l9` for the first one of a line, `l9 row 2`, `l9 note`. */
    seen() {
      const out = new Map<string, number>();
      const { partTop } = layout();
      for (const id of room.ids) {
        const line = here.get(id)!;
        line.parts.forEach((part, i) => {
          const top = partTop(line, part);
          const tall = part.isNote ? NOTE - 4 : rowHeight(line, part);
          if (top + tall > 0 && top < height) out.set(part.isNote ? `${id} note` : i ? `${id} row ${i + 1}` : id, top);
        });
      }
      return out;
    },
    /** Where the newest line ends. */
    end: () => { const line = here.get(room.ids[room.ids.length - 1])!; return line.el.getBoundingClientRect().top + lineHeight(line); },
    height: (id: string) => lineHeight(here.get(id)!),
    /** A row of this line comes out from behind the next one. */
    covers: (id: string) => here.get(id)!.el.hasAttribute("data-covers"),
  };
}
type Column = ReturnType<typeof column>;

/** What a reader would call a jump between two looks at the box. */
function movedDown(before: Map<string, number>, after: Map<string, number>, rounding = 0.1): string[] {
  return [...after].flatMap(([id, top]) => (before.has(id) && top > before.get(id)! + rounding ? [`${id} came down by ${(top - before.get(id)!).toFixed(1)}`] : []));
}
const rounded = (places: Map<string, number>) => Object.fromEntries([...places].map(([id, top]) => [id, Math.round(top)]));
const REST = 14;

/** Five lines that fill the box, and nothing moves. */
async function filled(more: Setup = {}, words: Words = 80) {
  const it = column(more);
  for (let i = 1; i <= 9; i++) await it.say({ [`l${i}`]: words });
  it.frames(REST);
  return it;
}

/** The same numbers in every run. (mulberry32) */
function dice(seed: number) {
  return () => {
    seed = (seed + 0x6d2b79f5) | 0;
    let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

beforeEach(() => void vi.useFakeTimers());
afterEach(() => {
  document.body.replaceChildren();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe("the captions go on with the talk", () => {
  it("starts at the bottom: the first line stands under free room", async () => {
    const it = column();
    await it.say({ l1: 80 });
    expect([rounded(it.seen()), it.end()]).toEqual([{ l1: 420 }, 500]);
  });

  it("a new line begins below, and the others go up to make room: softly, all together, done in 0.2 s", async () => {
    const it = await filled();
    const before = it.seen();
    await it.say({ l10: 80 });
    // The moment it is drawn nothing has moved yet.
    expect(rounded(new Map([...it.seen()].filter(([id]) => before.has(id))))).toEqual(rounded(before));
    const way: number[] = [];
    it.frames(12, () => way.push(before.get("l8")! - it.seen().get("l8")!));
    expect(way.every((by, i) => i === 0 || by >= way[i - 1])).toBe(true);
    // Line 9 needs 24 px less than before, now that it is an older one.
    expect([way[2] > 10, Math.round(way[11]), it.end()]).toEqual([true, 74, 500]);
  });

  it("the computer stands still in the middle of the way: the rows go on from where they were, and none jumps", async () => {
    const it = await filled();
    let draw = (_: number) => {};
    vi.stubGlobal("requestAnimationFrame", (run: typeof draw) => { draw = run; return 1; });
    let [now, top] = [performance.now(), it.seen().get("l8")!];
    await it.say({ l10: 80 });
    const steps = [500, 16, 900, 16, 300, 16, 16, 16, 16, 16].map((ms) => {
      draw((now += ms));
      const was = top;
      top = it.seen().get("l8")!;
      return was - top;
    });
    expect(steps.reduce((sum, by) => sum + by)).toBeCloseTo(74, 0);
    expect(Math.max(...steps)).toBeLessThan(74 / 2);
  });

  it("the frames come slowly: the movement still ends in small steps, and nothing comes down on the way", async () => {
    // How far line 8 goes up: from 90 to 131 px, also a part of a px.
    for (let words = 96; words <= 137; words += 0.7) {
      const it = await filled();
      let draw = (_: number) => {};
      vi.stubGlobal("requestAnimationFrame", (run: typeof draw) => { draw = run; return 1; });
      let [now, last] = [performance.now(), 0];
      let before = it.seen();
      await it.say({ l10: words });
      for (const ms of [0, 0.1, 25, 25, 25, 25, 25, 25, 25, 25]) {
        draw((now += ms));
        const after = it.seen();
        expect(movedDown(before, after), `${words}`).toEqual([]);
        last = before.get("l8")! - after.get("l8")! || last;
        before = after;
      }
      expect(last, `the last step of ${words}`).toBeLessThanOrEqual(3);
      it.leave();
      vi.unstubAllGlobals();
    }
  });

  it("words without a new row move nothing", async () => {
    const it = await filled();
    const before = rounded(it.seen());
    await it.say({ l9: 80 });
    expect(rounded(it.seen())).toEqual(before);
    it.frames(3);
    expect(rounded(it.seen())).toEqual(before);
  });

  it("a row that gets fewer words keeps its height, so nothing comes down and nothing goes up again", async () => {
    const it = await filled();
    await it.say({ l9: 120 });
    it.frames(REST);
    const before = rounded(it.seen());
    await it.say({ l9: 80 });
    it.frames(REST);
    expect([rounded(it.seen()), it.height("l9")]).toEqual([before, 120]);
    await it.say({ l9: 118 });
    it.frames(REST);
    expect(rounded(it.seen())).toEqual(before);
  });

  it("the place of a line that was taken back stays free, and new words use it up before anything moves", async () => {
    const it = await filled();
    const before = it.seen();
    // The line leaves when the next one of its side comes: a small one.
    await it.say({ l8: undefined, l10: 40 });
    it.frames(REST);
    expect(movedDown(before, it.seen())).toEqual([]);
    const after = it.seen();
    await it.say({ l10: 60 });
    it.frames(REST);
    expect(movedDown(after, it.seen())).toEqual([]);
    expect(it.end()).toBe(500);
  });

  it("the newest line is taken back: the lines above it stay where they are", async () => {
    const it = await filled();
    const before = it.seen();
    await it.say({ l9: undefined });
    it.frames(REST);
    expect(movedDown(before, it.seen())).toEqual([]);
  });

  it("a second movement in the middle of the first one: a line that goes its own way does not come down for a moment", async () => {
    const it = await filled();
    const wrong: string[] = [];
    let before = it.seen();
    const check = () => {
      wrong.push(...movedDown(before, it.seen(), 0.05));
      before = it.seen();
    };
    await it.say({ l8: undefined, l10: 80 });
    check();
    for (const words of [82, 84, 90, 120]) {
      it.frames(3, check);
      await it.say({ l10: words });
      check();
    }
    it.frames(REST, check);
    expect(wrong).toEqual([]);
  });

  it.each([[1, 20261225], [2, 7], [3, 99]])("never lets any row come down in 400 random steps, and always ends with the newest words at the bottom (%i)", async (_, seed) => {
    const random = dice(seed);
    const it = column({ notes: true });
    const wrong: string[] = [];
    let before = it.seen();
    const check = (step: string) => {
      const now = it.seen();
      // The note of a line goes with the end of the line, and free room may come between the two.
      wrong.push(...movedDown(before, now).filter((what) => !what.includes("note")).map((what) => `${step}: ${what}`));
      before = now;
    };
    let next = 1;
    for (let step = 1; step <= 400; step++) {
      const ids = it.list.ids();
      const changes: Record<string, Words> = {};
      const what = random();
      // Now and then one that is higher than half the box.
      const rows = () => [20 + 20 * Math.floor(random() * 3), random() < 0.03 ? 300 : 40 + 40 * Math.floor(random() * 3)];
      if (!ids.length || what < 0.3) changes[`l${next++}`] = rows();
      else if (what < 0.85) changes[ids[Math.max(0, ids.length - 1 - Math.floor(random() * 2))]] = rows();
      if (ids.length > 4 && random() < 0.12) changes[ids[ids.length - 2 - Math.floor(random() * 2)]] = undefined;
      if (random() < 0.06) await it.onlyBox(440 + 20 * Math.floor(random() * 7));
      check(`step ${step}, before`);
      await it.say(changes);
      check(`step ${step}`);
      it.frames(Math.floor(random() * 16), () => check(`step ${step}, moving`));
    }
    it.frames(REST);
    expect(wrong).toEqual([]);
    expect(it.end()).toBeCloseTo(it.box.clientHeight - NOTE, 0);
    expect(it.look()).toEqual({});
  });

  it("moves at once when the talk has jumped by more than half the box, and when the user wants no movement", async () => {
    const far = await filled();
    await far.say({ l10: 300 });
    expect(far.end()).toBe(500);
    vi.stubGlobal("matchMedia", () => ({ matches: true }));
    const still = await filled();
    await still.say({ l10: 80 });
    expect(still.end()).toBe(500);
  });

  it("another size of the letters or of the window puts every line in its new place at once", async () => {
    for (const change of [(it: Column) => it.letters(1.4), (it: Column) => it.wide(300), (it: Column) => it.tall(350)]) {
      const it = await filled();
      await it.say({ l9: 120 });
      it.frames(REST);
      await change(it);
      const at = rounded(it.seen());
      it.frames(REST);
      expect(rounded(it.seen())).toEqual(at);
      expect(it.end()).toBeCloseTo(it.box.clientHeight, 0);
      expect(it.look()).toEqual({});
    }
  });

  it("what stands under the box gets lower, as when a call ends: no row comes down, and the next words use the free room first", async () => {
    const it = await filled();
    const before = it.seen();
    await it.onlyBox(540);
    const stands = () => movedDown(before, it.seen()).length === 0 && it.seen().get("l9") === before.get("l9");
    expect([stands(), it.end()]).toEqual([true, 540]);
    it.frames(REST, () => expect(stands()).toBe(true));
    // Line 9 gives back 24 px, now that it is an older one. With the 40 that are free, 98 px need only 34 more.
    await it.say({ l10: 80 });
    it.frames(REST);
    expect([before.get("l8")! - it.seen().get("l8")!, it.end()]).toEqual([34, 540]);
  });

  it("what stands under the box gets higher: everything goes up softly, and the newest words stay in sight", async () => {
    const it = await filled();
    const before = it.seen();
    await it.onlyBox(440);
    expect(it.seen().get("l9")).toBe(before.get("l9"));
    const way: number[] = [];
    it.frames(REST, () => way.push(before.get("l9")! - it.seen().get("l9")!));
    expect(way.every((by, i) => by >= (way[i - 1] ?? 0))).toBe(true);
    expect([way[0] < 30, way[REST - 1], it.end()]).toEqual([true, 60, 440]);
  });

  it.each([false, true])("a long call that is opened late has room for all its lines at once: one drag, and its first line is there (WebKit: %s)", async (webkit) => {
    const it = column({ webkit });
    await it.say(Object.fromEntries(Array.from({ length: 1500 }, (_, i) => [`l${i + 1}`, 80])));
    expect([it.box.scrollHeight > 1400 * (80 * OLDER + GAP), it.end(), it.look()]).toEqual([true, 500, {}]);
    await it.scroll(0);
    await it.scroll(it.box.scrollTop);
    expect([it.ids()[0], it.seen().has("l1")]).toEqual(["l1", true]);
  });

  it("tells the list how high each line is, with its share of the space between lines", async () => {
    const it = column();
    const told = vi.spyOn(it.list, "setHeight");
    await it.say({ l1: 80 });
    await it.say({ l1: 120 });
    expect(told.mock.calls).toEqual([["l1", 80 + GAP], ["l1", 120 + GAP]]);
  });
});

describe("a line with two rows", () => {
  /** What happens to each row until everything stands again: the ways of all frames. */
  async function watch(it: Column, changes: Record<string, Words>) {
    const before = it.seen();
    const ways = new Map<string, number[]>([...before.keys()].map((id) => [id, []]));
    const look = () => it.seen().forEach((top, id) => ways.get(id)?.push(Math.round((before.get(id)! - top) * 10) / 10));
    await it.say(changes);
    look();
    it.frames(REST, look);
    const last = (id: string) => ways.get(id)![ways.get(id)!.length - 1];
    // A row that went out of the box at the top is not one that stands.
    return { ways, last, still: [...ways].filter(([id, way]) => it.seen().has(id) && way.every((by) => by === 0)).map(([id]) => id) };
  }
  const isUp = (way: number[]) => way.every((by, i) => by >= (way[i - 1] ?? 0));

  it("the upper row gets longer: it goes up with everything above it, and the lower row and the note do not move at all", async () => {
    const it = await filled({ notes: true }, [20, 80]);
    const { ways, last, still } = await watch(it, { l9: [40, 80] });
    expect(still).toEqual(["l9 row 2", "l9 note"]);
    expect([last("l9"), last("l8"), last("l8 row 2")]).toEqual([20, 20, 20]);
    expect([...ways.values()].every(isUp)).toBe(true);
  });

  it("its new words come out from behind the row that stands, and only until they are there", async () => {
    const it = await filled({ notes: true }, [20, 80]);
    await it.say({ l9: [40, 80] });
    expect([it.covers("l9"), it.covers("l8")]).toEqual([true, false]);
    it.frames(REST);
    expect(it.covers("l9")).toBe(false);
    // Nothing stands under the lower row but the note.
    await it.say({ l9: [40, 120] });
    expect(it.covers("l9")).toBe(true);
    it.frames(REST);
    await it.say({ l10: [20, 40] });
    expect([it.covers("l9"), it.covers("l10")]).toEqual([false, false]);
  });

  it("the lower row gets longer: everything goes up, and only the note stands", async () => {
    const it = await filled({ notes: true }, [20, 80]);
    const { ways, last, still } = await watch(it, { l9: [20, 120] });
    expect(still).toEqual(["l9 note"]);
    expect([last("l9"), last("l9 row 2"), last("l8")]).toEqual([40, 40, 40]);
    expect([...ways.values()].every(isUp)).toBe(true);
  });

  it("free room under the newest line: the lower row keeps its place when the upper one gets longer, and uses the room when it gets longer itself", async () => {
    const it = await filled({}, [20, 360]);
    // Line 9 gets much smaller, and the new one is short: free room under it.
    await it.say({ l10: [20, 40] });
    it.frames(REST);
    const room = 500 - (it.seen().get("l10 row 2")! + 40);
    expect(room).toBeGreaterThan(0);
    const upper = await watch(it, { l10: [40, 40] });
    expect([upper.still, upper.last("l10")]).toEqual([["l10 row 2"], 20]);
    const lower = await watch(it, { l10: [40, 40 + room] });
    expect(lower.still).toEqual([...lower.ways.keys()]);
  });

  it("a late translation makes an older line longer: what stands below its new row does not move", async () => {
    const it = await filled({}, [20, 80]);
    const { ways, last, still } = await watch(it, { l8: [60, 80] });
    expect(still).toEqual(["l8 row 2", "l9", "l9 row 2"]);
    expect(last("l7 row 2")).toBeCloseTo(40 * OLDER, 0);
    expect([...ways.values()].every(isUp)).toBe(true);
  });

  it("a new line comes while the upper row still goes up: nothing comes down for a moment", async () => {
    const it = await filled({}, [20, 80]);
    const wrong: string[] = [];
    let before = it.seen();
    const check = () => {
      wrong.push(...movedDown(before, it.seen(), 0.05));
      before = it.seen();
    };
    for (const changes of [{ l9: [40, 80] }, { l9: [40, 120] }, { l9: [60, 120], l10: [20, 40] }, { l10: [40, 40] }, { l10: [40, 80] }, { l9: [80, 120] }]) {
      await it.say(changes);
      check();
      it.frames(3, check);
    }
    it.frames(REST, check);
    expect(wrong).toEqual([]);
  });
});

describe("only the reader's hand leaves the newest words", () => {
  it("in WebKit, which moves the box by itself when a line leaves the page: 150 lines, and never off the end", async () => {
    const it = column({ webkit: true });
    const off: number[] = [];
    for (let i = 1; i <= 150; i++) {
      await it.say({ [`l${i}`]: [20, 80] });
      it.frames(2);
      it.stay.scrolled();
      await Promise.resolve();
      if (it.look().big || Math.abs(it.box.scrollHeight - 500 - it.box.scrollTop) > 1) off.push(i);
    }
    expect(off).toEqual([]);
  });

  it("a box that moved although nobody touched it goes back to the newest words at once", async () => {
    const it = await filled();
    await it.moved(-200);
    expect([it.look(), it.end()]).toEqual([{}, 500]);
    // Also when the browser has not told it yet and a word comes.
    it.box.scrollTop -= 200;
    await it.say({ l9: 80 });
    expect([it.look(), it.end()]).toEqual([{}, 500]);
  });

  const key = (key: string, more: KeyboardEventInit = {}) => (it: Column) => void it.box.dispatchEvent(new KeyboardEvent("keydown", { key, bubbles: true, ...more }));
  const pointer = (type: string, buttons = 0) => (it: Column) => void it.box.dispatchEvent(new PointerEvent(type, { bubbles: true, buttons }));
  const after = (ms: number, first: (it: Column) => void) => (it: Column) => {
    first(it);
    vi.advanceTimersByTime(ms);
  };
  it.each<[string, (it: Column) => void, boolean]>([
    ["the wheel, up", (it) => void it.box.dispatchEvent(new WheelEvent("wheel", { deltaY: -3 })), true],
    ["the wheel, down", (it) => void it.box.dispatchEvent(new WheelEvent("wheel", { deltaY: 3 })), false],
    ["a finger", (it) => void it.box.dispatchEvent(new Event("touchmove")), true],
    ["Page Up", key("PageUp"), true],
    ["the space bar", key(" "), false],
    ["the space bar with Shift", key(" ", { shiftKey: true }), true],
    ["a letter", key("a"), false],
    ["the bar held for a long time", after(5000, pointer("pointerdown", 1)), true],
    ["the bar let go", after(1500, (it) => ["pointerdown", "pointerup"].forEach((type) => pointer(type)(it))), false],
    ["the bar let go, which Chromium does not tell", after(1500, (it) => { pointer("pointerdown", 1)(it); pointer("pointermove")(it); }), false],
    ["the wheel, a while ago", after(1500, (it) => void it.box.dispatchEvent(new WheelEvent("wheel", { deltaY: -3 }))), false],
    ["Page Up in a field of the window", () => {
      const field = document.body.appendChild(document.createElement("textarea"));
      field.dispatchEvent(new KeyboardEvent("keydown", { key: "PageUp", bubbles: true }));
    }, false],
  ])("%s", async (_, hand, leaves) => {
    const it = await filled();
    hand(it);
    await it.moved(-200);
    expect([it.look().big, it.end() > 600]).toEqual(leaves ? ["l9", true] : [undefined, false]);
    it.leave();
  });
});

describe("the reader has scrolled up", () => {
  /** 200 lines were said. */
  async function long(more: Setup = {}, words: Words = 80) {
    const it = column(more);
    for (let i = 1; i <= 200; i++) await it.say({ [`l${i}`]: words });
    it.frames(REST);
    return it;
  }
  /** The reader looks at some that are not the newest. */
  async function reading(more: Setup = {}, words: Words = 80) {
    const it = await long(more, words);
    await it.scroll(it.box.scrollTop - 900);
    return it;
  }

  it.each([false, true])("nothing that is seen moves while the talk goes on, and the newest line of that moment stays the big one (WebKit: %s)", async (webkit) => {
    const it = await reading({ webkit });
    expect(it.look().big).toBe("l200");
    const before = rounded(it.seen());
    for (let i = 201; i <= 230; i++) {
      await it.say({ [`l${i}`]: 80 });
      it.frames(2);
    }
    expect(rounded(it.seen())).toEqual(before);
    expect(it.look().big).toBe("l200");
  });

  it("nothing moves when a line above, a line between or a line below is taken back or gets a row more", async () => {
    const it = await reading();
    const [first, second] = [...it.seen().keys()];
    const n = Number(first.slice(1));
    for (const changes of [{ [`l${n - 3}`]: undefined }, { [`l${n - 2}`]: 200 }, { [`l${n + 9}`]: undefined }]) {
      const before = rounded(it.seen());
      await it.say(changes);
      expect(rounded(it.seen())).toEqual(before);
    }
    // One that is seen itself: the others stay where they are.
    const before = rounded(it.seen());
    delete before[second];
    await it.say({ [second]: undefined });
    expect(rounded(it.seen())).toEqual(before);
  });

  it("a row that is seen gets longer: only what lies below it makes room, once and softly, and nothing goes up", async () => {
    const it = await reading({}, [20, 80]);
    const ids = [...it.seen().keys()].filter((id) => !id.includes("row"));
    const [line] = ids.slice(-2);
    const before = it.seen();
    const ways: number[] = [];
    const wrong: string[] = [];
    let last = before;
    const look = () => {
      const now = it.seen();
      for (const [id, top] of now) if (last.has(id) && top < last.get(id)! - 0.1) wrong.push(`${id} went up`);
      ways.push(now.get(`${line} row 2`)! - before.get(`${line} row 2`)!);
      last = now;
    };
    await it.say({ [line]: [40, 80] });
    look();
    it.frames(REST, look);
    expect(wrong).toEqual([]);
    expect([ways[0], ways[2] > 3 && ways[2] < 14, Math.round(ways[ways.length - 1])]).toEqual([0, true, 20 * OLDER]);
    const above = [...before.keys()].slice(0, [...before.keys()].indexOf(line) + 1);
    expect(above.map((id) => it.seen().get(id))).toEqual(above.map((id) => before.get(id)));
  });

  it("the first line is seen only from its lower row on: that row stays when the one above it gets longer", async () => {
    const it = await reading({}, [20, 80]);
    const line = [...it.seen().keys()][0].split(" ")[0];
    // Only its lower row is seen now.
    const row = `${line} row 2`;
    await it.scroll(it.box.scrollTop + it.seen().get(row)! + 10);
    const before = it.seen();
    expect([[...before.keys()][0], before.get(row)! < 0]).toEqual([row, true]);
    await it.say({ [line]: [60, 80] });
    it.frames(REST);
    expect(rounded(it.seen())).toEqual(rounded(before));
  });

  it("older lines come above without moving anything, down to the first one", async () => {
    const it = await reading();
    for (let i = 0; i < 60 && it.box.scrollTop > 0; i++) {
      const before = it.seen();
      const from = it.box.scrollTop;
      const step = Math.min(from, 300);
      await it.scroll(from - step);
      for (const [id, top] of it.seen()) if (before.has(id)) expect(top - before.get(id)!, id).toBeCloseTo(step, 0);
    }
    expect(it.ids()[0]).toBe("l1");
    expect(it.seen().get("l1")).toBeCloseTo(0, 0);
  });

  // The browser tells of a scroll only with the next frame.
  it.each([
    ["up from the end", long, -300], ["up from the end by a few pixels", long, -10],
    ["further up", reading, -150], ["down, but not to the end", reading, 150],
  ])("%s: a word that comes before the browser tells of the scroll does not undo it", async (_, start, way) => {
    const it = await start();
    const before = it.seen();
    const gone = () => [...new Set([...it.seen()].filter(([id]) => before.has(id)).map(([id, top]) => Math.round(top - before.get(id)!)))];
    it.wheel(way);
    await it.say({ l201: 80 });
    expect(gone()).toEqual([-way]);
    it.stay.scrolled();
    await Promise.resolve();
    it.frames(REST);
    expect(gone()).toEqual([-way]);
    await it.say({ l201: 120, l202: 80 });
    expect(gone()).toEqual([-way]);
  });

  it("goes on with the talk when a word comes before the browser tells that the reader is back at the end", async () => {
    const it = await reading();
    it.wheel(1e9);
    await it.say({ l200: 80 });
    expect([it.look(), it.end()]).toEqual([{}, 500]);
    await it.say({ l201: 80 });
    it.frames(REST);
    expect(it.end()).toBe(500);
  });

  it("goes on with the talk when the reader is back at the end, when they press the button, and with the End key", async () => {
    const press = (init: KeyboardEventInit) => (it: Column) => {
      const event = new KeyboardEvent("keydown", { bubbles: true, cancelable: true, ...init });
      it.box.dispatchEvent(event);
      expect(event.defaultPrevented).toBe(true);
    };
    for (const go of [(it: Column) => it.scroll(1e9), (it: Column) => it.stay.toNow(), press({ key: "End" }), press({ key: "ArrowDown", metaKey: true })]) {
      const it = await reading();
      await go(it);
      await Promise.resolve();
      expect([it.look(), it.end()]).toEqual([{}, 500]);
      await it.say({ l201: 80 });
      it.frames(REST);
      expect(it.end()).toBe(500);
    }
  });
});
