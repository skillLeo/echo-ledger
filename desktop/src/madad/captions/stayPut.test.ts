import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createLineList, type PageWindow } from "../store/lineList";
import { stayPut, type Fitting, type Look } from "./stayPut";

const GAP = 18;
/** Between the rows of one line. */
const ROWS = 6;
/** Under the newest line, for its note. */
const NOTE = 30;
/** An older line is written in smaller letters. */
const OLDER = 0.7;
/** A row on the screen of a long line that has to fit. */
const SCREEN_ROW = 30;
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
  /** What else hangs under it, by its class. */
  under?: string;
}
/** The height of the words of a line, or of each of its rows, while it is the newest. Nothing: it was taken back. */
type Words = number | number[] | undefined;

interface Setup {
  height?: number;
  width?: number;
  /** The newest line has a note under it, or the button that asks for the line again. */
  notes?: boolean | "button";
  /** The browser moves the box by itself when the first line leaves the page. */
  webkit?: boolean;
  /** The view does not scroll. The lowest row of its one line begins at 0.46 of the height and goes on downward, the other
   *  hangs above it. Without room it is drawn with smaller letters, and then without its first screen rows. */
  fits?: boolean;
  /** The list has a picture of its own, as on Windows (captionBox.css): it goes up as a whole. Without: a Mac. */
  picture?: boolean;
}

/** How the newest line is drawn where it has to fit: the share of its letters, and how much of its lowest row is left out. */
const WHOLE = { letters: 1, out: 0 };

/** A column of lines with real heights, which jsdom does not have. `commit` draws what changed, as React does. */
function column({ height = 500, width = 400, notes = false, webkit = false, fits = false, picture = false }: Setup = {}) {
  const words = new Map<string, number[]>();
  const starts = new Map<string, number>();
  const list = createLineList((id) => starts.get(id) ?? Infinity);
  const [box, page] = [document.createElement("div"), document.createElement("div")];
  /** The call window around it, which says in which shape it is (frame/size.ts). */
  const frame = document.createElement("div");
  frame.className = "mdf";
  frame.dataset.strip = "stack";
  box.append(page);
  frame.append(box);
  document.body.append(frame);
  page.style.rowGap = `${GAP}px`;
  if (picture) page.style.willChange = "transform";
  /** What was written into the page: which element got another look or another place. */
  const written = new Set<HTMLElement>();
  const here = new Map<string, Drawn>();
  let room: PageWindow = { start: 0, ids: [], above: 0, below: 0 };
  let scroll = 0;
  let size = 1;
  let at: Look = {};
  let fit = WHOLE;
  /** The height of the box when the line began. */
  let high = height;
  /** How far below its usual place the note stands. */
  let noteDown = 0;
  let resize = () => {};
  /** Goes up with everything that can give a line another place. */
  let version = 0;
  vi.stubGlobal("ResizeObserver", class {
    constructor(run: () => void) { resize = run; }
    observe() {}
    disconnect() {}
  });

  const wordsHeight = (line: Drawn, part: Part) => {
    const { letters, out } = line.isBig && part === rowsOf(line).pop() ? fit : WHOLE;
    return part.words * size * (line.isBig ? 1 : OLDER) * (400 / width) * letters - out;
  };
  const rowHeight = (line: Drawn, part: Part) => Math.max(wordsHeight(line, part), px(part.el.style.minBlockSize));
  const rowsOf = (line: Drawn) => line.parts.filter(({ isNote }) => !isNote);
  /** Those that stand one under the other. */
  const flow = (line: Drawn) => rowsOf(line).slice(fits ? -1 : 0);
  const lineHeight = (line: Drawn) => {
    const rows = flow(line);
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
    const free = fits ? high * 0.46 : 0;
    const content = room.above + free + end + room.below;
    const scrolled = Math.max(0, Math.min(scroll, content - height));
    const pageTop = (fits ? free : Math.max(0, height - content)) + room.above - scrolled + lifted(page);
    const topOf = (line: Drawn) => pageTop + tops.get(line)! + lifted(line.el);
    function partTop(line: Drawn, part: Part) {
      let top = topOf(line) + lifted(part.el);
      if (part.isNote) return top + lineHeight(line) + 2 + noteDown;
      if (!flow(line).includes(part)) return top - ROWS - rowHeight(line, part);
      top += px(line.el.style.paddingBlockStart);
      for (const row of flow(line)) {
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
    let lift = "";
    Object.defineProperty(style, "transform", { get: () => lift, set: (to: string) => { if (to !== lift) written.add(it); lift = to; } });
    for (const name of ["minBlockSize", "paddingBlockStart"] as const) {
      Object.defineProperty(style, name, { get: () => room[name], set: (to: string) => { if (to !== room[name]) written.add(it); room[name] = to; version++; } });
    }
    const mark = (name: string, isOn: boolean) => { if (marks.has(name) !== isOn) written.add(it); if (isOn) marks.add(name); else marks.delete(name); };
    const rest = { setAttribute: (name: string) => mark(name, true), removeAttribute: (name: string) => mark(name, false), hasAttribute: (name: string) => marks.has(name) };
    const it = { style, ...rest, ...more } as unknown as HTMLElement;
    return it;
  };
  function make(id: string): Drawn {
    const el = element({
      querySelectorAll: (which: string) => (which.includes("*") ? line.parts : rowsOf(line)).map((part) => part.el),
      querySelector: (which: string) => line.parts.find((part) => part.el.matches(which))?.el ?? (line.under && which.split(", ").includes(line.under) ? element({}) : null),
      getBoundingClientRect: () => rect(layout().topOf(line), lineHeight(line)),
    });
    const line: Drawn = { el, parts: [], heights: "", isBig: false };
    here.set(id, line);
    [fit, high] = [WHOLE, height || high];
    return line;
  }
  /** The rows keep their elements; a note comes and goes. */
  function draw(line: Drawn, heights: number[], isBig: boolean) {
    const part = (words: number, isNote = false): Part => {
      const it: Part = { words, isNote, el: element({ matches: (which: string) => isNote && which.includes(notes === "button" ? ".mdg-place" : ".mdw-note"), getBoundingClientRect: () => rect(layout().partTop(line, it), isNote ? NOTE - 4 : rowHeight(line, it)) }) };
      return it;
    };
    const rows = rowsOf(line);
    const note = line.parts.find(({ isNote }) => isNote) ?? part(0, true);
    const next = heights.map((words, i) => (rows[i] ? Object.assign(rows[i], { words }) : part(words)));
    Object.assign(line, { isBig, heights: String(heights), parts: notes && isBig ? [...next, note] : next });
  }

  function drawAs(next: typeof fit) {
    const id = room.ids[room.ids.length - 1];
    fit = next;
    version++;
    stay.drawn(id, here.get(id)!.el, true);
  }
  const fitting: Fitting = {
    shorten(_, over) {
      if (fit.letters > 0.75) return drawAs({ ...WHOLE, letters: fit.letters === 1 ? 0.87 : 0.75 }), new Map();
      const line = here.get(room.ids[room.ids.length - 1])!;
      const row = rowsOf(line).pop()!;
      const up = Math.min(Math.ceil(over / SCREEN_ROW), Math.round(wordsHeight(line, row) / SCREEN_ROW) - 1) * SCREEN_ROW;
      if (up <= 0) return undefined;
      drawAs({ ...fit, out: fit.out + up });
      return new Map([[row.el, up]]);
    },
    whole() {
      high = height || high;
      return fit !== WHOLE && (drawAs(WHOLE), true);
    },
  };
  /** Whatever is drawn again in the same moment, before anybody sees it. */
  const drawn = async () => { for (let i = 0; i < 8; i++) await Promise.resolve(); };
  const stay = stayPut(list, (to) => { at = to; commit(); }, fits ? fitting : undefined);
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
  /** The faces of the letters, on their way. */
  const come: (() => void)[] = [];
  const leave = stay.attach(box, page, [0, 1].map((n) => new Promise<void>((there) => (come[n] = there))));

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
      await drawn();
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
      await drawn();
    },
    /** The box moves, and nobody touched anything. */
    async moved(by: number) {
      box.scrollTop += by;
      stay.scrolled();
      await drawn();
    },
    /** What stands under the newest line goes down by so much, and the line is drawn again. */
    async under(by: number) { noteDown = by; version++; commit(); await drawn(); },
    /** An older line gets a note, or a button with words in it, and is drawn again. */
    async hangs(id: string, under?: string) {
      const line = here.get(id)!;
      line.under = under;
      stay.drawn(id, line.el, line.isBig);
      await drawn();
    },
    async letters(by: number) { size = by; version++; stay.resized(); await drawn(); },
    /** This face has come, and every row has another height with it. The browser says nothing. */
    async face(n: number, by: number) { size = by; version++; come[n](); await drawn(); },
    /** The window gets higher or lower, and the box with it. */
    async tall(to: number) { vi.stubGlobal("innerHeight", window.innerHeight + to - height); await this.onlyBox(to); },
    /** What stands under the box got lower or higher. The window is as it was. */
    async onlyBox(to: number) { height = to; version++; resize(); await drawn(); },
    /** The window learns what kind of window it is and shares out its room anew, and a word comes before the browser has said
     *  that the box has another height. */
    async shaped(strip: string, to: number, changes: Record<string, string>) {
      frame.dataset.strip = strip;
      height = to;
      version++;
      await this.say(changes);
      resize();
      await drawn();
    },
    async wide(to: number) { width = to; version++; resize(); await drawn(); },
    look: () => at,
    /** Which lines were written to since the last time somebody asked, by themselves or in one of their rows. */
    changed() {
      const out = room.ids.filter((id) => { const { el, parts } = here.get(id)!; return written.has(el) || parts.some((part) => written.has(part.el)); });
      written.clear();
      return out;
    },
    /** How far the list as a whole is from its place. */
    lifted: () => page.style.transform,
    /** A row under this line that is no line (MissingSound.tsx). Says where it stands. */
    rowUnder(id: string) {
      const row = page.appendChild(document.createElement("div"));
      row.className = "mdb-missing";
      const top = () => { const line = here.get(id)!; return layout().topOf(line) - lifted(line.el) + lineHeight(line) + lifted(row); };
      row.getBoundingClientRect = () => rect(top(), GAP);
      return top;
    },
    fit: () => fit,
    ids: () => room.ids,
    /** The lines in the page that are drawn with all they have, and those above that are plain blocks. */
    near: () => room.ids.filter((id) => !here.get(id)!.el.hasAttribute("data-far")),
    far: () => room.ids.filter((id) => here.get(id)!.el.hasAttribute("data-far")),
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
    /** The height that is written into the page for each row of a line. */
    rowHeights: (id: string) => rowsOf(here.get(id)!).map(({ el }) => el.style.minBlockSize),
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

  it("the faces of the letters come late, one after the other: the newest words are whole each time, and nothing keeps its old height", async () => {
    const it = await filled();
    for (const [n, by] of [1.4, 0.8].entries()) {
      await it.face(n, by);
      const at = rounded(it.seen());
      expect([it.end(), it.height("l8"), it.look()]).toEqual([expect.closeTo(500, 6), expect.closeTo(80 * OLDER * by, 1), {}]);
      it.frames(REST);
      expect(rounded(it.seen())).toEqual(at);
    }
  });

  it("a face comes while the reader looks at older lines: the first row they see stays", async () => {
    const it = await filled();
    await it.scroll(it.box.scrollTop - 200);
    const [first, top] = [...it.seen()].find(([, at]) => at >= 0)!;
    await it.face(0, 1.4);
    expect([it.seen().get(first), it.look().big]).toEqual([expect.closeTo(top, 0), "l9"]);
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

  it("the window opens in another shape than it stays in, and a word comes at that moment: the newest line stands at the bottom, with no free room under it", async () => {
    const it = await filled();
    const stood = it.seen().get("l9")!;
    // The same words once more: the line itself needs as much as before.
    await it.shaped("row", 810, { l9: 80 });
    expect([it.seen().get("l9")! - stood, it.end(), it.height("l9")]).toEqual([310, 810, 80]);
    // It does not go there softly: the whole window has changed at once.
    const before = it.seen();
    it.frames(REST);
    expect(rounded(it.seen())).toEqual(rounded(before));
    // From here on the box is as it always is: a card that goes brings no row down.
    await it.onlyBox(850);
    expect(movedDown(before, it.seen())).toEqual([]);
  });

  it("the window gets another shape while the reader looks at older lines: the first row they see stays", async () => {
    const it = await filled();
    await it.scroll(it.box.scrollTop - 200);
    const [first, top] = [...it.seen()].find(([, at]) => at >= 0)!;
    await it.shaped("row", 560, { l10: 32 });
    expect([it.seen().get(first), it.look().big]).toEqual([expect.closeTo(top, 0), "l9"]);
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

  it.each([true, "button"] as const)("what stands under the newest line goes down a little: it is no row of words, so the line gets no higher and nothing goes up (%s)", async (notes) => {
    const it = await filled({ notes }, [20, 80]);
    const [high, before] = [it.height("l9"), it.seen()];
    await it.under(8);
    it.frames(REST);
    expect(it.height("l9")).toBe(high);
    expect(rounded(it.seen())).toEqual({ ...rounded(before), "l9 note": Math.round(before.get("l9 note")! + 8) });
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

describe("a view that does not scroll: its one line has to fit", () => {
  /** Where the line stands, while nothing moves and nobody touches it. */
  const stands = (it: Column) => {
    const now = rounded(it.seen());
    it.frames(3);
    expect(rounded(it.seen())).toEqual(now);
    return now;
  };

  it("its words go on downward, and only at the bottom everything goes up, softly", async () => {
    const it = column({ fits: true });
    await it.say({ l1: [50, 100] });
    expect(stands(it)).toEqual({ l1: 174, "l1 row 2": 230 });
    await it.say({ l1: [50, 260] });
    expect(stands(it)).toEqual({ l1: 174, "l1 row 2": 230 });
    await it.say({ l1: [50, 300] });
    expect(rounded(it.seen())).toEqual({ l1: 174, "l1 row 2": 230 });
    it.frames(REST);
    expect([stands(it), it.fit()]).toEqual([{ l1: 144, "l1 row 2": 200 }, WHOLE]);
  });

  it("a line without room gets smaller letters, in two steps, each at once", async () => {
    const it = column({ fits: true });
    await it.say({ l1: 480 });
    expect([it.fit().letters, stands(it)]).toEqual([1, { l1: 20 }]);
    // 500 px would fit, but its first row would touch the edge.
    await it.say({ l1: 500 });
    expect([it.fit().letters, stands(it)]).toEqual([0.87, { l1: 65 }]);
    await it.say({ l1: 600 });
    expect([it.fit().letters, stands(it)]).toEqual([0.75, { l1: 50 }]);
  });

  it("then it is drawn without its first rows: the words that stay go up softly by those rows, and by nothing else", async () => {
    const it = column({ fits: true });
    await it.say({ l1: 640 });
    expect([it.fit(), stands(it)]).toEqual([{ letters: 0.75, out: 0 }, { l1: 20 }]);
    await it.say({ l1: 680 });
    expect(it.fit()).toEqual({ letters: 0.75, out: 30 });
    // What is the first word now stood one row further down, and there it still is.
    const way = [it.seen().get("l1")!];
    it.frames(REST, () => way.push(it.seen().get("l1")!));
    expect([way[0], way[way.length - 1], it.end()]).toEqual([50, 20, 500]);
    expect(way.every((top, i) => i === 0 || top <= way[i - 1])).toBe(true);
  });

  it("the end of the line is seen whatever its length, down to its last row", async () => {
    const it = column({ fits: true, height: 60 });
    for (const words of [40, 90, 200, 2000]) {
      await it.say({ l1: words });
      it.frames(REST);
      expect([it.end() < 60.5, it.seen().get("l1")! >= 12], `${words}`).toEqual([true, true]);
    }
  });

  it("the other row needs room: the one that stands loses its first row and not one more, and its other words do not move", async () => {
    const it = column({ fits: true });
    await it.say({ l1: [20, 640] });
    await it.say({ l1: [20, 670] });
    it.frames(REST);
    /** Where the words of the lower row stand, however many have left before them. */
    const words = () => Math.round(it.seen().get("l1 row 2")! - it.fit().out);
    const [before, { out }] = [words(), it.fit()];
    // There is room for less than the 40 px. The lower row could give the rest only by coming down.
    await it.say({ l1: [60, 670] });
    const way = [words()];
    it.frames(REST, () => way.push(words()));
    expect([[...new Set(way)], it.fit().out - out, it.seen().get("l1")! >= 12]).toEqual([[before], SCREEN_ROW, true]);
  });

  it("the lower row loses more than it has to: the upper one does not come down, not even where the line would begin again", async () => {
    const it = column({ fits: true, height: 120 });
    await it.say({ l1: [20, 100] });
    expect([it.fit().letters, stands(it)]).toEqual([0.75, { l1: 19, "l1 row 2": 45 }]);
    await it.say({ l1: [20, 113.4] });
    const tops = [it.seen().get("l1")!];
    it.frames(REST, () => tops.push(it.seen().get("l1")!));
    expect([it.fit().out, [...new Set(tops.map(Math.round))]]).toEqual([30, [19]]);
  });

  it("free room under a row that got shorter does not bring it down, not even when the other one has no room", async () => {
    const it = column({ fits: true });
    await it.say({ l1: [100, 380] });
    expect(stands(it)).toEqual({ l1: 14, "l1 row 2": 120 });
    await it.say({ l1: [130, 330] });
    expect([it.fit().letters, stands(it)]).toEqual([0.87, { l1: 77, "l1 row 2": 213 }]);
  });

  it("the next line has its full size again", async () => {
    const it = column({ fits: true });
    await it.say({ l1: 700 });
    expect(it.fit()).toEqual({ letters: 0.75, out: 60 });
    await it.say({ l2: 80, l1: undefined });
    expect([it.fit(), stands(it)]).toEqual([WHOLE, { l2: 230 }]);
  });

  it("a window that got higher gives the line its size back, and one that got lower takes it, both at once", async () => {
    const it = column({ fits: true });
    await it.say({ l1: 480 });
    await it.tall(440);
    expect([it.fit().letters, stands(it)]).toEqual([0.87, { l1: 22 }]);
    await it.tall(500);
    expect([it.fit().letters, stands(it)]).toEqual([1, { l1: 20 }]);
    await it.letters(1.5);
    expect([it.fit(), stands(it)]).toEqual([{ letters: 0.75, out: 60 }, { l1: 20 }]);
    await it.letters(1);
    expect([it.fit().letters, stands(it)]).toEqual([1, { l1: 20 }]);
  });

  it("a card under the box takes the room it needs, and when it goes the words stay as they are", async () => {
    const it = column({ fits: true });
    await it.say({ l1: 480 });
    await it.onlyBox(440);
    expect([it.fit().letters, stands(it)]).toEqual([0.87, { l1: 22 }]);
    await it.onlyBox(500);
    expect([it.fit().letters, stands(it)]).toEqual([0.87, { l1: 22 }]);
  });

  it("a window that is hidden has no height, and nothing gets smaller because of that", async () => {
    const it = column({ fits: true, height: 0 });
    await it.say({ l1: 300 });
    expect(it.fit()).toEqual(WHOLE);
    await it.tall(500);
    expect([it.fit(), stands(it)]).toEqual([WHOLE, { l1: 200 }]);
  });

  it("nobody can scroll it: after the wheel, or when words are marked down to the edge, the newest ones are back at once", async () => {
    const it = column({ fits: true });
    await it.say({ l1: 480 });
    await it.scroll(100);
    expect([stands(it), it.look()]).toEqual([{ l1: 20 }, {}]);
    it.box.dispatchEvent(new Event("pointerdown"));
    await it.moved(-15);
    expect([stands(it), it.look()]).toEqual([{ l1: 20 }, {}]);
  });
});

describe("opened to read one line", () => {
  async function opened(words: number, padding = "40px") {
    const it = column();
    it.box.style.paddingTop = padding;
    const drawn = it.say({ l1: 80, l2: 80, l3: words });
    it.stay.opens("l3");
    await drawn;
    return it;
  }

  it("one that is higher than the box is read from its beginning, below the edge where the older ones fade, and stays while others come", async () => {
    const it = await opened(900);
    expect([it.seen().get("l3"), it.look().big]).toEqual([40, "l3"]);
    await it.say({ l4: 80 });
    await it.say({ l4: 200, l5: 80 });
    it.frames(REST);
    expect([it.seen().get("l3"), it.look().big]).toEqual([40, "l3"]);
  });

  it("one that has room stands at the bottom as always, and the box goes on with the talk", async () => {
    const it = await opened(200);
    expect([it.seen().get("l3"), it.end(), it.look()]).toEqual([300, 500, {}]);
    await it.say({ l4: 80 });
    it.frames(REST);
    expect(it.end()).toBe(500);
  });

  it("only once: when the reader is back at the end, a long line does not pull them up again", async () => {
    const it = await opened(900);
    it.stay.toNow();
    await Promise.resolve();
    await it.say({ l3: 930 });
    it.frames(REST);
    expect([it.end(), it.look()]).toEqual([500, {}]);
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

describe("a long call costs a new word no more than a short one", () => {
  async function after(lines: number, more: Setup = {}) {
    const it = column(more);
    // What was said long ago stands there at once, the last thirty come one after the other.
    if (lines > 30) await it.say(Object.fromEntries(Array.from({ length: lines - 30 }, (_, i) => [`l${i + 1}`, 80])));
    for (let i = Math.max(0, lines - 30) + 1; i <= lines; i++) await it.say({ [`l${i}`]: 80 });
    it.frames(REST);
    // The next word, when the line that went out at the top is gone.
    await it.say({ [`l${lines}`]: 80 });
    return it;
  }
  const seenLines = (it: Column) => [...it.seen().keys()].filter((id) => !id.includes(" "));

  it("only the lines that are seen are drawn with all they have, after 30 lines and after 3,000", async () => {
    const [short, long] = [await after(30), await after(3000)];
    expect(long.ids().length).toBe(60);
    expect(long.near().length).toBe(short.near().length);
    for (const it of [short, long]) expect(it.near()).toEqual(it.ids().slice(-seenLines(it).length));
    // One more word, and one more line: still as many.
    await long.say({ l3000: 100 });
    await long.say({ l3001: 80 });
    long.frames(REST);
    await long.say({ l3001: 80 });
    expect(long.near().length).toBe(short.near().length);
  });

  it("while the lines go up nothing else is changed: the far ones are told with the next word", async () => {
    const it = await after(40);
    const before = it.far();
    await it.say({ l41: 80 });
    expect(it.far()).toEqual(before);
    it.frames(REST);
    await it.say({ l41: 80 });
    expect(it.far().length).toBe(before.length + 1);
  });

  it.each([".mdw-note", ".mdg-right"])("a line above with something that hangs on its place, or has its name only from its words, stays as it is: %s", async (what) => {
    const it = await after(40);
    const [one, other] = it.far();
    await it.hangs(one, what);
    await it.say({ l40: 100 });
    it.frames(REST);
    await it.say({ l40: 100 });
    expect(it.near()).toContain(one);
    expect(it.far()).toContain(other);
    // It is gone again: a plain block like the others.
    await it.hangs(one);
    await it.say({ l40: 100 });
    expect(it.far()).toContain(one);
  });

  it.each([
    ["the window gets higher", (it: Column) => it.tall(900)],
    ["the letters get smaller", (it: Column) => it.letters(0.5)],
  ])("lines above that come into sight without scrolling have all they have again, also when nobody speaks: %s", async (_, change) => {
    const it = await after(40);
    const before = seenLines(it);
    await change(it);
    it.frames(REST);
    expect(seenLines(it).length).toBeGreaterThan(before.length + 2);
    expect(it.near()).toEqual(it.ids().slice(-seenLines(it).length));
  });

  it("whoever scrolls up has every line with all it has, and back at the end the far ones are told again", async () => {
    const it = await after(200);
    const before = it.seen();
    await it.scroll(it.box.scrollTop - 100);
    expect(it.far()).toEqual([]);
    for (const [id, top] of it.seen()) if (before.has(id)) expect(top - before.get(id)!, id).toBeCloseTo(100, 0);
    await it.scroll(1e9);
    expect([it.look(), it.near().length < 25]).toEqual([{}, true]);
  });

  it("the far ones are told when all lines are in their places: the word after that changes nothing but its own line", async () => {
    const it = await after(40);
    const before = it.far();
    await it.say({ l41: 80 });
    it.frames(REST);
    expect(it.far().length).toBe(before.length + 1);
    it.changed();
    await it.say({ l41: 70 });
    expect(it.changed()).toEqual(["l41"]);
  });

  it("whoever scrolls up while the lines go up keeps every line with all it has", async () => {
    for (const frames of [1, 6, 11]) {
      const it = await after(40);
      await it.say({ l41: 80 });
      it.frames(frames);
      await it.scroll(it.box.scrollTop - 100);
      it.frames(REST);
      expect(it.far()).toEqual([]);
      it.leave();
    }
  });

  it("a view that shows one line has none that is far", async () => {
    const it = column({ fits: true });
    for (let i = 1; i <= 3; i++) await it.say({ [`l${i}`]: 80 });
    expect(it.far()).toEqual([]);
  });

  it("the height of a new row is not written into the page: the browser lays it out once, not twice", async () => {
    const it = await after(30);
    await it.say({ l30: 110 });
    expect(it.rowHeights("l30")).toEqual([""]);
    // Only when its words need less it is, and nothing comes down.
    const before = it.seen();
    await it.say({ l30: 80 });
    expect(it.rowHeights("l30")).toEqual(["110px"]);
    expect(movedDown(before, it.seen())).toEqual([]);
  });
});

describe("a Mac draws the list again with every step: there only what is seen goes up, and it looks as if the whole list did", () => {
  /** A new line begins under so many others: what was written to until all stand in their places. */
  async function begins(lines: number, more: Setup = {}) {
    const it = column(more);
    if (lines > 30) await it.say(Object.fromEntries(Array.from({ length: lines - 30 }, (_, i) => [`l${i + 1}`, 80])));
    for (let i = Math.max(0, lines - 30) + 1; i <= lines; i++) await it.say({ [`l${i}`]: 80 });
    it.frames(REST);
    it.changed();
    const seen = new Set([...it.seen().keys()].map((row) => row.split(" ")[0]));
    const lifts = new Set<string>();
    await it.say({ [`l${lines + 1}`]: 80 });
    // Not until the end: then the one that went out is told that it is far.
    it.frames(8, () => lifts.add(it.lifted()));
    return { it, seen, lifts: [...lifts], changed: it.changed() };
  }

  it("a new line changes as many lines after 3,000 as after 30: those that are seen, and never the list", async () => {
    const [short, long] = [await begins(30), await begins(3000)];
    expect(long.it.ids().length).toBe(60);
    for (const { it, seen, lifts, changed } of [short, long]) {
      expect(lifts).toEqual([""]);
      expect(changed).toEqual(it.ids().slice(-seen.size - 1));
    }
  });

  it("a line just above the box goes along: what hangs under it is still seen", async () => {
    // Line 2 ends 32 px above the box, and not 42.
    const [near, off] = [await begins(9, { height: 510 }), await begins(9)];
    expect([near.seen.has("l2"), near.changed.includes("l2"), off.changed.includes("l2")]).toEqual([false, true, false]);
  });

  it("where it has a picture of its own (Windows) the list goes as a whole", async () => {
    const { lifts } = await begins(3000, { picture: true });
    expect(lifts.length).toBeGreaterThan(4);
    expect(lifts).not.toContain("");
  });

  /** The same talk in both, each from the beginning. */
  async function both<T>(run: (it: Column) => Promise<T>, more: Setup = {}): Promise<[T, T]> {
    const out: T[] = [];
    for (const picture of [true, false]) {
      vi.useFakeTimers();
      const it = column({ ...more, picture });
      out.push(await run(it));
      it.leave();
      document.body.replaceChildren();
      vi.useRealTimers();
      vi.unstubAllGlobals();
    }
    return [out[0], out[1]];
  }
  const places = (it: Column) => [...it.seen()].map(([row, top]) => `${row} ${top.toFixed(2)}`).join(", ");

  it.each([[1, 20261230], [2, 11], [3, 4711]])("every row stands at the same place in every frame of 400 random steps, also when the window changes and the reader scrolls (%i)", async (_, seed) => {
    let moved = 0;
    const [whole, single] = await both(async (it) => {
      const random = dice(seed);
      const some = (to: number) => Math.floor(random() * to);
      const looks: string[] = [];
      const look = (step: string) => void looks.push(`${step}: ${places(it)}`);
      let next = 1;
      for (let step = 1; step <= 400; step++) {
        const ids = it.list.ids();
        const changes: Record<string, Words> = {};
        const rows = () => [20 + 20 * some(3), random() < 0.03 ? 300 : 40 + 40 * some(3)];
        const what = random();
        if (!ids.length || what < 0.35) changes[`l${next++}`] = rows();
        else if (what < 0.85) changes[ids[Math.max(0, ids.length - 1 - some(3))]] = rows();
        if (ids.length > 4 && random() < 0.12) changes[ids[ids.length - 2 - some(3)]] = undefined;
        await it.say(changes);
        look(`step ${step}`);
        it.frames(some(9), () => look(`step ${step}, moving`));
        const other = random();
        if (other < 0.1) await it.tall(380 + 20 * some(14));
        else if (other < 0.15) await it.onlyBox(440 + 20 * some(7));
        else if (other < 0.17) await it.letters(1 + some(3) / 10);
        else if (other < 0.22) await it.scroll(it.box.scrollTop - 20 * some(10));
        else if (other < 0.3) await it.scroll(1e9);
        look(`step ${step}, then`);
        it.frames(some(9), () => { look(`step ${step}, moving on`); if (it.lifted()) moved++; });
      }
      return looks;
    }, { notes: true });
    expect(single.length).toBe(whole.length);
    expect(single.flatMap((look, i) => (look === whole[i] ? [] : [`${look}\n  and as a whole ${whole[i]}`])).slice(0, 2)).toEqual([]);
    expect(moved).toBeGreaterThan(100);
  });

  it("the window gets higher in the middle of the way: the line that comes into sight above goes along with the others", async () => {
    const [whole, single] = await both(async (it) => {
      for (let i = 1; i <= 12; i++) await it.say({ [`l${i}`]: 80 });
      it.frames(REST);
      await it.say({ l13: 80 });
      it.frames(2);
      const before = it.seen().size;
      await it.tall(700);
      const looks = [places(it)];
      it.frames(REST, () => looks.push(places(it)));
      return { looks, more: it.seen().size > before };
    });
    expect([whole.more, single]).toEqual([true, whole]);
  });

  it("a row between two lines goes along, where the computer lost the sound", async () => {
    const [whole, single] = await both(async (it) => {
      for (let i = 1; i <= 9; i++) await it.say({ [`l${i}`]: 80 });
      it.frames(REST);
      const [seen, first] = [it.rowUnder("l7"), it.rowUnder("l1")];
      const begin = seen();
      await it.say({ l10: 80 });
      const looks: number[][] = [];
      it.frames(REST, () => looks.push([seen(), it.seen().get("l7")!]));
      expect(looks[0][0]).toBeGreaterThan(begin - 74);
      expect(looks[REST - 1][0]).toBe(begin - 74);
      return { looks, above: first() < 0 };
    });
    expect(single).toEqual(whole);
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
