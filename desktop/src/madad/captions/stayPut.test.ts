import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createLineList, type PageWindow } from "../store/lineList";
import { stayPut, type Look } from "./stayPut";

const GAP = 18;
/** An older line is written in smaller letters. */
const OLDER = 0.7;
const px = (value: string) => parseFloat(value) || 0;

interface Drawn {
  el: HTMLElement;
  row: HTMLElement;
  words: number;
  isBig: boolean;
}

/** A column of lines with real heights, which jsdom does not have. `commit` draws what changed, as React does. */
function column({ height = 500, width = 400 } = {}) {
  const words = new Map<string, number>();
  const starts = new Map<string, number>();
  const list = createLineList((id) => starts.get(id) ?? Infinity);
  const [box, page] = [document.createElement("div"), document.createElement("div")];
  box.append(page);
  page.style.rowGap = `${GAP}px`;
  const here = new Map<string, Drawn>();
  let room: PageWindow = { start: 0, ids: [], above: 0, below: 0 };
  let scroll = 0;
  let size = 1;
  let at: Look = {};
  let resize = () => {};
  vi.stubGlobal("ResizeObserver", class {
    constructor(run: () => void) { resize = run; }
    observe() {}
    disconnect() {}
  });

  const natural = ({ words, isBig }: Drawn) => words * size * (isBig ? 1 : OLDER) * (400 / width);
  const rowHeight = (line: Drawn) => Math.max(natural(line), px(line.row.style.minBlockSize));
  const lineHeight = (line: Drawn) => Math.max(px(line.el.style.minBlockSize), px(line.el.style.paddingBlockStart) + rowHeight(line));
  const lifted = (el: HTMLElement) => px(el.style.transform.replace("translateY(", ""));
  /** Where everything stands now, from the top of the box. */
  function layout() {
    const tops = new Map<Drawn, number>();
    let end = 0;
    for (const id of room.ids) {
      const line = here.get(id);
      if (!line) continue;
      if (tops.size) end += GAP;
      tops.set(line, end);
      end += lineHeight(line);
    }
    const content = room.above + end + room.below;
    const scrolled = Math.max(0, Math.min(scroll, content - height));
    const pageTop = Math.max(0, height - content) + room.above - scrolled + lifted(page);
    const topOf = (line: Drawn) => pageTop + tops.get(line)! + lifted(line.el);
    return { content, scrolled, pageTop, topOf };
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

  /** Only what the code under test asks a line for. jsdom's own elements are far too slow to be measured this often. */
  function make(id: string): Drawn {
    const part = (more: object) => ({ style: { minBlockSize: "", paddingBlockStart: "", transform: "" }, ...more }) as unknown as HTMLElement;
    const row = part({ getBoundingClientRect: () => rect(0, rowHeight(line)) });
    const el = part({ querySelectorAll: () => [row], getBoundingClientRect: () => rect(layout().topOf(line), lineHeight(line)) });
    const line: Drawn = { el, row, words: 0, isBig: false };
    here.set(id, line);
    return line;
  }

  const stay = stayPut(list, (to) => { at = to; commit(); });
  function commit() {
    const next = list.window(at.start);
    for (const id of [...here.keys()]) if (!next.ids.includes(id)) { here.delete(id); stay.drawn(id, null); }
    const all = list.ids();
    const newest = at.big ?? all[all.length - 1];
    for (const id of next.ids) {
      const line = here.get(id) ?? make(id);
      const isBig = id === newest;
      if (line.words === words.get(id) && line.isBig === isBig) continue;
      Object.assign(line, { words: words.get(id), isBig });
      stay.drawn(id, line.el, isBig);
    }
    room = next;
    stay.holds(next);
  }
  stay.attach(box, page);

  return {
    stay, list, box,
    /** The lines of this moment, each with the height its words need while it is the newest. Nothing: it was taken back. */
    async say(changes: Record<string, number | undefined>, order = Object.keys(changes)) {
      const fresh = order.filter((id) => changes[id] !== undefined && !words.has(id));
      for (const id of fresh) starts.set(id, Number(id.replace(/\D/g, "")));
      for (const id of order) if (changes[id] === undefined) words.delete(id); else words.set(id, changes[id]!);
      list.insert(fresh);
      list.remove(new Set(order.filter((id) => changes[id] === undefined)));
      commit();
      await Promise.resolve();
    },
    /** The next frames of the screen. */
    frames(count: number, after = () => {}) {
      for (let i = 0; i < count; i++) { vi.advanceTimersToNextFrame(); after(); }
    },
    async scroll(to: number) {
      box.scrollTop = to;
      stay.scrolled();
      await Promise.resolve();
    },
    async letters(by: number) { size = by; stay.resized(); await Promise.resolve(); },
    async tall(to: number) { height = to; resize(); await Promise.resolve(); },
    async wide(to: number) { width = to; resize(); await Promise.resolve(); },
    look: () => at,
    ids: () => room.ids,
    /** Where the words of each line that is seen begin, from the top of the box. */
    seen() {
      const out = new Map<string, number>();
      const { topOf } = layout();
      for (const id of room.ids) {
        const line = here.get(id)!;
        const top = topOf(line) + px(line.el.style.paddingBlockStart);
        if (top + rowHeight(line) > 0 && top < height) out.set(id, top);
      }
      return out;
    },
    /** Where the newest line ends. */
    end: () => { const line = here.get(room.ids[room.ids.length - 1])!; return line.el.getBoundingClientRect().top + lineHeight(line); },
    height: (id: string) => lineHeight(here.get(id)!),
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
async function filled(more: Parameters<typeof column>[0] = {}) {
  const it = column(more);
  for (let i = 1; i <= 9; i++) await it.say({ [`l${i}`]: 80 });
  it.frames(REST);
  return it;
}

beforeEach(() => void vi.useFakeTimers());
afterEach(() => {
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

  it("never lets anything come down in 400 random steps, and always ends with the newest words at the bottom", async () => {
    // The same steps every run. (mulberry32)
    let seed = 20261225;
    const random = () => {
      seed = (seed + 0x6d2b79f5) | 0;
      let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
      t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
    const it = column();
    const wrong: string[] = [];
    let before = it.seen();
    const check = (step: string) => {
      const now = it.seen();
      wrong.push(...movedDown(before, now).map((what) => `${step}: ${what}`));
      before = now;
    };
    let next = 1;
    for (let step = 1; step <= 400; step++) {
      const ids = it.list.ids();
      const changes: Record<string, number | undefined> = {};
      const what = random();
      // Now and then one that is higher than half the box.
      const rows = () => (random() < 0.03 ? 300 : 40 + 40 * Math.floor(random() * 3));
      if (!ids.length || what < 0.3) changes[`l${next++}`] = rows();
      else if (what < 0.85) changes[ids[Math.max(0, ids.length - 1 - Math.floor(random() * 2))]] = rows();
      if (ids.length > 4 && random() < 0.12) changes[ids[ids.length - 2 - Math.floor(random() * 2)]] = undefined;
      await it.say(changes);
      check(`step ${step}`);
      it.frames(Math.floor(random() * 16), () => check(`step ${step}, moving`));
    }
    it.frames(REST);
    expect(wrong).toEqual([]);
    expect(it.end()).toBeCloseTo(500, 0);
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

  it("a long call that is opened late has room for all its lines at once: one drag, and its first line is there", async () => {
    const it = column();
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

describe("the reader has scrolled up", () => {
  /** 200 lines were said. */
  async function long() {
    const it = column();
    for (let i = 1; i <= 200; i++) await it.say({ [`l${i}`]: 80 });
    it.frames(REST);
    return it;
  }
  /** The reader looks at some that are not the newest. */
  async function reading() {
    const it = await long();
    await it.scroll(it.box.scrollTop - 900);
    return it;
  }

  it("nothing that is seen moves while the talk goes on, and the newest line of that moment stays the big one", async () => {
    const it = await reading();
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
    it.box.scrollTop += way;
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
    it.box.scrollTop = 1e9;
    await it.say({ l200: 80 });
    expect([it.look(), it.end()]).toEqual([{}, 500]);
    await it.say({ l201: 80 });
    it.frames(REST);
    expect(it.end()).toBe(500);
  });

  it("goes on with the talk when the reader is back at the end, and when they press the button", async () => {
    const back = await reading();
    await back.scroll(1e9);
    expect(back.look()).toEqual({});
    expect(back.end()).toBe(500);
    const pressed = await reading();
    pressed.stay.toNow();
    await Promise.resolve();
    expect([pressed.look(), pressed.end()]).toEqual([{}, 500]);
    await pressed.say({ l201: 80 });
    pressed.frames(REST);
    expect(pressed.end()).toBe(500);
  });
});
