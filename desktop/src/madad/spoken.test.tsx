// What people who listen to the screen hear during a whole call: the saved ten minutes run through the window as it is, message by message.
// Each finished line once, each card and each sentence when it comes, and never a word that still moves.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { Profiler } from "react";
import { act, render } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { NORMAL } from "./adjust";
import { CaptionBox } from "./captions/CaptionBox";
import { sentenceOf, titleOf } from "./cards";
import { FrameView, type Layout, type Moment } from "./frame";
import type { CallEvent, CallState, LineRecord } from "./store/events";
import { LineStoreProvider, useCall } from "./store/hooks";
import { createLineStore, type LineStore } from "./store/lineStore";
import { CallStrip, NO_ACTIONS } from "./strip";
import { answersOf, toldOf } from "./strip/shown";
import type { WindowLang } from "./words";

const SAVED = join(dirname(fileURLToPath(import.meta.url)), "../../../tools/madad-pretend-call/calls");
/** On GitHub all three calls to their end and in every layout; on a busy computer that takes minutes, so there one call's first 200 messages. */
const WHOLE = !!process.env.CI;
const NAMES = ["story-en", "story-ar", "story-ur"] as const;
const CALLS = WHOLE ? NAMES : NAMES.slice(0, 1);
const read = (name: string) => readFileSync(join(SAVED, `${name}.jsonl`), "utf8").split("\n").filter(Boolean).slice(1).map((row) => JSON.parse(row) as CallEvent).slice(0, WHOLE ? undefined : 200);
const momentOf = (state: CallState | undefined): Moment => (state?.state === "before" || state?.state === "paused" || state?.state === "after" ? state.state : state ? "live" : "before");

function CallWindow({ store, lang, layout }: { store: LineStore; lang: WindowLang; layout: Layout }) {
  const call = useCall();
  const { card } = call;
  const fact = store.line(card?.why?.line_id ?? "")?.record.facts.find((one) => one.id === card?.why?.fact_id);
  return (
    <FrameView lang={lang} moment={momentOf(call.state)} time={{ ms: 0, running: false }} assistant="Madad" file={null} them={call.state?.sides.them.name ?? ""} privacy="private" layout={layout} onLayout={() => {}} onAction={() => {}} captionsOn ownButtons={false} panel={() => null}
      strip={(as) => <CallStrip lang={lang} as={as} call={call} fact={fact as never} choices={NORMAL} privacy="private" actions={NO_ACTIONS} />}>
      <CaptionBox layout={layout} uiLang={lang} />
    </FrameView>
  );
}

/** As a screen reader takes it: a new row of a log, and a status or an alert whenever its words are other ones than before. */
function listenTo(page: HTMLElement) {
  const rows = new WeakSet<Element>();
  const last = new WeakMap<Element, string>();
  return () => {
    const heard = { lines: [] as string[], news: [] as string[] };
    for (const row of page.querySelectorAll("[role=log] > *")) {
      if (rows.has(row)) continue;
      rows.add(row);
      heard.lines.push(row.textContent!);
    }
    for (const place of page.querySelectorAll("[role=status], [role=alert], [aria-live]")) {
      const words = place.textContent!.trim();
      if (last.get(place) === words) continue;
      last.set(place, words);
      if (words) heard.news.push(words);
    }
    return heard;
  };
}

function play(name: (typeof NAMES)[number], layout: Layout = "split") {
  const events = read(name);
  const lang = events.find((event): event is Extract<CallEvent, { type: "call.state" }> => event.type === "call.state")!.data.sides.me.lang as WindowLang;
  const store = createLineStore();
  const page = render(<LineStoreProvider value={store}><CallWindow store={store} lang={lang} layout={layout} /></LineStoreProvider>).container;
  const listen = listenTo(page);
  listen();
  const heard = events.map((event) => {
    act(() => { store.push(event); vi.advanceTimersByTime(200); });
    return { event, ...listen() };
  });
  expect(store.skipped()).toBe(0);
  return { heard, store, lang };
}
type Heard = ReturnType<typeof play>["heard"][number];
/** The first look at a call plays it, message by message. That is all a busy computer needs longer for. */
const PLAYS_MS = 120_000;
/** Ten minutes are some hundred drawings, so each call is played once in each layout, and every check looks at the same ten minutes. */
const played = new Map<string, ReturnType<typeof play>>();
function call(name: (typeof NAMES)[number], layout: Layout = "split") {
  const key = `${name} ${layout}`;
  if (!played.has(key)) played.set(key, play(name, layout));
  return played.get(key)!;
}
/** "Correction, James: " in the window's language; without a name before a line of our user. */
const CORRECTION = /^(Correction|تصحيح|تصحیح)([,،] [^:]+)?: ?$/;
/** The line itself, or the whole of it once more as a correction. Another line may end with the same words. */
const isTold = (one: string, text: string) => one === text || (one.endsWith(text) && CORRECTION.test(one.slice(0, -text.length)));
/** What our user reads in big letters: the line itself, or its translation where the other side spoke. */
const inTheirWords = ({ shown, translation, lang: spoken }: LineRecord, lang: string) => (spoken === lang ? shown.text : translation!.text);

beforeEach(() => {
  vi.useFakeTimers();
  Object.defineProperty(window, "innerWidth", { value: 1440, configurable: true });
  Object.defineProperty(window, "innerHeight", { value: 900, configurable: true });
});
afterEach(() => {
  vi.useRealTimers();
  vi.restoreAllMocks();
});

describe.each(CALLS)("somebody who listens to the ten minutes of %s", (name) => {
  it("hears every line once, in its last words, and one more time only where a price was corrected", () => {
    const { heard, store, lang } = call(name);
    const lines = store.lists.all.ids().map((id) => store.line(id)!).filter((line) => !line.gone && line.record.state !== "moving").map(({ record }) => ({ text: inTheirWords(record, lang), corrected: record.state !== "moving" && record.shown.corrected }));
    const told = heard.flatMap((one) => one.lines);
    expect(lines.length).toBeGreaterThan(WHOLE ? 20 : 10);
    for (const { text, corrected } of lines) {
      const [words, ...again] = told.filter((one) => isTold(one, text));
      expect(again, text).toEqual([]);
      // After a corrected number the whole sentence comes once more, and says first that it is a correction.
      if (corrected) expect(words?.slice(0, -text.length), text).toMatch(CORRECTION);
      else expect(words).toBe(text);
    }
    expect(told).toHaveLength(lines.length + lines.filter((line) => line.corrected).length);
  }, PLAYS_MS);

  it("hears nothing while words still move", () => {
    const moving = call(name).heard.filter(({ event }) => event.type === "line.words");
    expect(moving.length).toBeGreaterThan(100);
    expect(moving.filter(({ lines, news }) => lines.length + news.length > 0).map(({ event, lines, news }) => [event.at_ms, lines, news])).toEqual([]);
  });

  it("hears what each card says and each sentence once, when it comes, and nothing when it goes", () => {
    const { heard, store, lang } = call(name);
    const them = store.call().state?.sides.them.name;
    const at = (type: CallEvent["type"]) => heard.filter(({ event }) => event.type === type);
    const saying = ({ event }: Heard) => {
      if (event.type === "say.text") return toldOf(event.data)!;
      if (event.type !== "check.card") return "";
      const { card } = event.data;
      const fact = store.line(card.why?.line_id ?? "")?.record.facts.find((one) => one.id === card.why?.fact_id);
      return [titleOf(card, lang, them), sentenceOf(card, lang, { name: them, readings: answersOf(fact as never, lang).map(({ text }) => text) })].filter(Boolean)[0]!;
    };
    if (WHOLE) expect([at("check.card").length, at("say.text").length]).toEqual([6, 7]);
    expect(Math.min(at("check.card").length, at("say.text").length, at("check.gone").length)).toBeGreaterThan(0);
    for (const one of [...at("check.card"), ...at("say.text")]) expect(one.news.filter((words) => words.startsWith(saying(one))), `${one.event.at_ms}: ${saying(one)}`).toHaveLength(1);
    expect([...at("check.gone"), ...at("say.gone")].flatMap(({ news, lines }) => [...news, ...lines])).toEqual([]);
  });
});

it("has nothing left to read once a call that keeps nothing is over", () => {
  const store = createLineStore();
  const page = render(<LineStoreProvider value={store}><CallWindow store={store} lang="en" layout="split" /></LineStoreProvider>).container;
  const log = () => [...page.querySelectorAll("[role=log] > *")].map((row) => row.textContent!);
  const events = read("story-en").slice(0, 200);
  for (const event of events) act(() => { store.push(event); vi.advanceTimersByTime(200); });
  const lines = store.lists.all.ids().map((id) => store.line(id)!.record);
  const texts = [...log(), ...lines.flatMap(({ shown, translation }) => [shown.text, translation?.text])].filter((text): text is string => !!text);
  expect([log().length, lines.length].every((count) => count > 3)).toBe(true);
  // What desk.rs sends at its end (`empty`): the whole call once more, without a line.
  const { call, seq, at_ms } = events[events.length - 1];
  act(() => {
    store.push({ v: 1, seq, type: "call.snapshot", call, at_ms, data: { part: 1, last: true, older: 0, call: { ...store.call().state!, state: "after" }, agreed: { state: "none", items: [] }, lines: [] } } as CallEvent);
    vi.advanceTimersByTime(5_000);
  });
  expect([log(), store.lists.all.ids()]).toEqual([[], []]);
  expect(texts.filter((text) => page.textContent!.includes(text))).toEqual([]);
});

it("draws once for a message, and nothing more when nobody speaks: a long call costs battery only while there is talk", () => {
  const store = createLineStore();
  let drawn = 0;
  render(<LineStoreProvider value={store}><Profiler id="call" onRender={() => { drawn += 1; }}><CallWindow store={store} lang="en" layout="split" /></Profiler></LineStoreProvider>);
  const events = read("story-en").slice(0, 100);
  for (const event of events) act(() => { store.push(event); vi.advanceTimersByTime(200); });
  expect(drawn).toBeLessThan(1.2 * events.length);
  // What moves may come to its place first.
  act(() => { vi.advanceTimersByTime(5_000); });
  drawn = 0;
  for (let second = 0; second < 60; second += 1) act(() => { vi.advanceTimersByTime(1_000); });
  expect([drawn, vi.getTimerCount()]).toEqual([0, 0]);
});

it.runIf(WHOLE)("is the same for every way the lines can stand", () => {
  const told = (layout: Layout) => call("story-en", layout).heard.flatMap(({ lines }) => lines);
  const split = told("split");
  expect(told("column")).toEqual(split);
  expect(told("focus")).toEqual(split);
}, PLAYS_MS);
