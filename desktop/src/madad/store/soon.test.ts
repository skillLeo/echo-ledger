import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { CallEvent } from "./events";
import { browserClock, createLineStore, PAINTS } from "./lineStore";
import { HAND_MS } from "./soon";
import { CALL } from "./testCall";

/** The frames of the screen, one when the test says so. */
let frames: ((now: number) => void)[] = [];
const frame = () => frames.splice(0).forEach((run) => run(performance.now()));
/** What the code asked for as soon as it is done. */
const done = () => vi.advanceTimersByTime(0);

beforeEach(() => {
  vi.useFakeTimers();
  frames = [];
  vi.stubGlobal("requestAnimationFrame", (run: (now: number) => void) => frames.push(run));
  Object.defineProperty(document, "visibilityState", { configurable: true, get: () => "visible" });
});
afterEach(() => {
  // The next test begins with a page nobody has touched, and with a new frame.
  vi.advanceTimersByTime(HAND_MS + 1);
  frame();
  Reflect.deleteProperty(document, "visibilityState");
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

function call() {
  const store = createLineStore({ clock: browserClock });
  const drawn: string[] = [];
  let seq = 0;
  store.subscribeLines((ids) => void drawn.push(ids.map((id) => store.line(id)!.record.shown.text).join(" + ")));
  const say = (n: number, text: string) => store.push({ v: 1, seq: ++seq, type: "line.words", call: CALL, at_ms: seq, data: { line: { id: `them-${n}`, side: "them", n, rev: seq, state: "moving", start_ms: n, lang: "en", ears: 1, shown: { text, from: "ear1", stable: text.length }, facts: [] } } } as CallEvent);
  return { store, drawn, say };
}

describe("a word is made ready as soon as it comes", () => {
  it("not only when the next frame begins", () => {
    const { drawn, say } = call();
    say(1, "We");
    done();
    expect(drawn).toEqual(["We"]);
    // Nothing is left for the frame.
    frame();
    expect(drawn).toEqual(["We"]);
  });

  it("the frame comes first: then with the frame, and only once", () => {
    const { drawn, say } = call();
    say(1, "We");
    frame();
    expect(drawn).toEqual(["We"]);
    done();
    expect(drawn).toEqual(["We"]);
  });

  it("all that comes in one moment together", () => {
    const { drawn, say } = call();
    say(1, "We");
    say(2, "Yes");
    expect(drawn).toEqual([]);
    done();
    expect(drawn).toEqual(["We + Yes"]);
  });

  it("once for a frame: what comes behind it is drawn with the frame, as nobody could see it before", () => {
    const { drawn, say } = call();
    say(1, "We");
    done();
    say(1, "We can");
    done();
    expect(drawn).toEqual(["We"]);
    frame();
    expect(drawn).toEqual(["We", "We can"]);
    // With the next frame begins another one.
    frame();
    vi.advanceTimersByTime(200);
    say(1, "We can do");
    done();
    expect(drawn).toEqual(["We", "We can", "We can do"]);
  });

  it("not in a window that nobody sees: all of it is drawn when it is shown again", () => {
    Object.defineProperty(document, "visibilityState", { configurable: true, get: () => "hidden" });
    const { drawn, say } = call();
    say(1, "We");
    say(1, "We can");
    done();
    expect(drawn).toEqual([]);
    frame();
    expect(drawn).toEqual(["We can"]);
  });

  it.each([
    ["the wheel", new WheelEvent("wheel", { deltaY: -3 })],
    ["a finger", new Event("touchmove")],
    ["a key", new KeyboardEvent("keydown", { key: "PageUp" })],
    ["the pointer goes down", new MouseEvent("pointerdown", { buttons: 1 })],
    ["the pointer marks words", new MouseEvent("pointermove", { buttons: 1 })],
  ])("not while a hand moves the page, for only the frame knows how far: %s", (_, event) => {
    const { drawn, say } = call();
    say(1, "We");
    done();
    frame();
    window.dispatchEvent(event);
    vi.advanceTimersByTime(HAND_MS - 1);
    say(1, "We can");
    done();
    expect(drawn).toEqual(["We"]);
    frame();
    expect(drawn).toEqual(["We", "We can"]);
    vi.advanceTimersByTime(200);
    say(1, "We can do");
    done();
    expect(drawn).toEqual(["We", "We can", "We can do"]);
  });

  it("a pointer that only goes over the page is no hand", () => {
    const { drawn, say } = call();
    say(1, "We");
    done();
    frame();
    window.dispatchEvent(new MouseEvent("pointermove", { buttons: 0 }));
    vi.advanceTimersByTime(200);
    say(1, "We can");
    done();
    expect(drawn).toEqual(["We", "We can"]);
  });

  it("and never more often in a second than before", () => {
    const { drawn, say } = call();
    const at: number[] = [];
    for (let ms = 0; ms < 3000; ms += 5) {
      const before = drawn.length;
      say(1, `word ${ms}`);
      done();
      if (ms % 15 === 0) frame();
      if (drawn.length > before) at.push(performance.now());
      vi.advanceTimersByTime(5);
    }
    const most = Math.max(...at.map((from) => at.filter((one) => one >= from && one < from + 1000).length));
    expect(most).toBeLessThanOrEqual(PAINTS);
    expect(at.length).toBeGreaterThan(PAINTS * 2);
  });

  it("a call that is over draws nothing any more", () => {
    const { store, drawn, say } = call();
    say(1, "We");
    store.stop();
    done();
    frame();
    expect(drawn).toEqual([]);
  });
});
