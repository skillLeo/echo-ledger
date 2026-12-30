// What somebody types under "Fix" after a call, in the whole window as the real one has it. The cards stand in the strip, in a low window
// in the page, and nowhere while a question has the place; the typed words stand above all of them.
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { useState } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { callsOf, resetTauriMock, respondWith } from "../../test/tauri";
import { FrameView } from "../frame/FrameView";
import type { Agreed } from "../store/events";
import { LineStoreProvider, useCall } from "../store/hooks";
import { createLineStore } from "../store/lineStore";
import { callState } from "../store/testCall";
import { word } from "../words";
import { AfterOf } from "./afterLive";
import { AFTER_EVERY_MS } from "./useAfter";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);

type Box = readonly [width: number, height: number];
/** The side view; a window on a small laptop, too low for the whole strip; a big one, and the same one with only its height gone down. */
const SIDE: Box = [418, 860], LOW: Box = [1232, 672], HIGH: Box = [1232, 900], LOWER: Box = [1232, 790];

const names = (en: string) => ({ id: en, kind: "price", names: { en, ar: en, ur: en } });
const proof = [{ kind: "call", recording_id: "r-1", start_ms: 1000, end_ms: 2000, at: "2026-12-01T10:00:00+03:00", quote: "Yes", quote_lang: "en", said_by: "them", playable: true }];
const price = (id: string, topic: string, value: number, more = {}) => ({ id, topic: names(topic), kind: "price", by: "me", yes_by: "them", value: { kind: "amount", value, unit: "SAR" }, status: "accepted", proof, ...more });
const promise = (id: string, topic: string, more = {}) => ({ id, what: "promise", topic: names(topic), by: "them", checked: false, proof, ...more });
/** Still being read: the page asks again every few seconds. */
const AFTER = { kept: true, state: "reading", file: { id: "p-james", name: "James", kind: "client" }, steps: [] as object[], open: [] as object[], learned: [price("f-3", "Website", 5000), price("f-4", "Logo", 900)] as object[] };
const AGREED = { state: "agreed", agreed_at: "2026-12-25T10:00:00+03:00", items: [{ id: "a-1", topic: names("Hosting"), deal: { value: { kind: "amount", value: 1200, unit: "SAR" }, proof } }] } as unknown as Agreed;

const answers = (command: string, answer: unknown) => respondWith(command, typeof answer === "function" ? (answer as () => unknown) : () => answer);
const says = (now: Partial<typeof AFTER>) => answers("madad_after", { ...AFTER, ...now });
const refused = (code: string, status?: number) => () => { throw Object.assign(new Error(code), { code, status }); };

beforeEach(() => {
  vi.useFakeTimers();
  resetTauriMock();
  for (const [command, answer] of Object.entries({ call_goal: "", madad_filing: null, madad_answer: undefined })) answers(command, answer);
  says({});
});
afterEach(() => { cleanup(); vi.useRealTimers(); vi.unstubAllGlobals(); });
const pass = (ms = 0) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });

/** What is typed stays until the page of another call opens, so each page here has a call of its own. */
let calls = 0;
/** The page of a call that is over. `agreed`: over its agreement the side view's cards wait behind one line. */
async function over(first: Box, agreed = false, call = `c_${++calls}`) {
  const looks = new Set<(seen: unknown) => void>();
  vi.stubGlobal("ResizeObserver", class { constructor(private look: (seen: unknown) => void) {} observe() { looks.add(this.look); } unobserve() {} disconnect() { looks.delete(this.look); } });
  let [seq, drawn] = [0, 0];
  let paint = () => {};
  let ask = (_asks: boolean) => {};
  let setSide = (_side: boolean) => {};
  const has = ([width, height]: Box) => { vi.stubGlobal("innerWidth", width); vi.stubGlobal("innerHeight", height); };
  has(first);
  const store = createLineStore({ clock: { now: () => 0, later: () => {}, frame: (run) => { paint = run; } } });
  const Page = () => {
    const call = useCall();
    const [side, onSide] = useState(first === SIDE);
    const [asks, onAsk] = useState(false);
    [ask, setSide] = [onAsk, onSide];
    return (
      <AfterOf lang="en" assistant="Madad" call={call} them="James" over={call.state?.state === "after"} privacy="private">{(after) => {
        drawn++;
        return (
          <FrameView lang="en" moment="after" time={{ ms: 0, running: false }} assistant="Madad" file={{ name: "James" }} them="James" privacy="private" layout="split" onLayout={() => {}} onAction={() => {}} captionsOn ownButtons
            sideView={side} stripHead={after?.head} stripOpen={after?.hasStrip} strip={after?.strip} noStrip={asks}>
            {({ strip }) => (asks ? <p key="question">What now?</p> : <div key="page">{after?.page(strip)}</div>)}
          </FrameView>
        );
      }}</AfterOf>
    );
  };
  render(<LineStoreProvider value={store}><Page /></LineStoreProvider>);
  const say = (of: string) => act(async () => {
    seq = 0;
    store.push({ v: 1, seq: ++seq, type: "call.state", call: of, at_ms: 0, data: { ...callState, state: "after" } });
    if (agreed) store.push({ v: 1, seq: ++seq, type: "agreed.changed", call: of, at_ms: 0, data: AGREED });
    paint();
    await vi.advanceTimersByTimeAsync(0);
  });
  await say(call);
  await pass();
  return {
    call,
    say,
    drawn: () => drawn,
    ask: (now: boolean) => act(() => ask(now)),
    becomes: ([width, height]: Box) => act(() => {
      has([width, height]);
      setSide(width === SIDE[0]);
      looks.forEach((look) => look([{ contentRect: { width, height } }]));
    }),
  };
}

const strip = () => document.querySelector<HTMLElement>(".mdf")!.dataset.strip;
const card = (topic: string) => screen.getByRole("region", { name: new RegExp(topic) });
const field = (topic = "Website") => within(card(topic)).getByRole<HTMLInputElement>("textbox");
const press = async (name: string | RegExp, topic = "Website") => { fireEvent.click(within(card(topic)).getByRole("button", { name })); await pass(); };
const type = (text: string, topic?: string) => fireEvent.change(field(topic), { target: { value: text } });
const fix = async (text: string, topic?: string) => { await press(/^Fix: /, topic); type(text, topic); };
/** What is typed, whether the next key goes on there, and at which letter. */
const typing = (topic?: string) => [field(topic).value, document.activeElement === field(topic), field(topic).selectionStart, field(topic).selectionEnd];
const line = () => document.querySelector<HTMLButtonElement>(".mdp-fold")!;
const isOpen = () => line().getAttribute("aria-expanded") === "true";

describe("what is typed under Fix after a call", () => {
  it.each([["the side view becomes a low window", SIDE, LOW, "row"], ["a low window becomes the side view", LOW, SIDE, "stack"], ["only the height of the window goes down", HIGH, LOWER, "row"]] as const)(
    "stands there when %s and when it goes back, ready for the next key and for Save", async (_, from, to, as) => {
      const page = await over(from, true);
      if (from === SIDE) fireEvent.click(line());
      await fix("4,750");
      field().setSelectionRange(1, 1);
      page.becomes(to);
      expect([strip(), typing()]).toEqual([as, ["4,750", true, 1, 1]]);
      page.becomes(from);
      expect(typing()).toEqual(["4,750", true, 1, 1]);
      page.becomes(to);
      await press(/^Save: /);
      expect(callsOf("madad_answer")).toEqual([{ fact: "f-3", answer: { answer: "fix", text: "4,750" } }]);
      expect(card("Website").textContent).toMatch(/4,750.*Fixed and saved/);
    });

  it("is kept for each point on its own, and only the field that had the keyboard gets it again", async () => {
    const page = await over(HIGH);
    await fix("4,750");
    await fix("950", "Logo");
    page.becomes(LOW);
    expect([typing()[0], typing("Logo").slice(0, 2)]).toEqual(["4,750", ["950", true]]);
    const away = screen.getByRole("heading", { name: word("L.next", "en") });
    act(() => away.focus());
    page.becomes(HIGH);
    expect([field().value, field("Logo").value, document.activeElement === field("Logo")]).toEqual(["4,750", "950", false]);
  });

  it("comes into sight in its new place with its whole card: Save stands under the field, where the page may end", async () => {
    const before = Element.prototype.scrollIntoView;
    const shown: Element[] = [];
    Element.prototype.scrollIntoView = function (this: Element) { shown.push(this); };
    try {
      const page = await over(HIGH);
      await fix("4,750");
      page.becomes(LOWER);
      expect(shown.at(-1)).toBe(card("Website"));
      // Somebody who reads something else by now is not taken away from there.
      const away = screen.getByRole("heading", { name: word("L.next", "en") });
      act(() => away.focus());
      const { length } = shown;
      page.becomes(HIGH);
      expect([field().value, shown.length]).toEqual(["4,750", length]);
    } finally { Element.prototype.scrollIntoView = before; }
  });

  it("is there again at a line that is not checked yet, with its question open", async () => {
    says({ steps: [promise("s-1", "Contract")] });
    const page = await over(HIGH);
    fireEvent.click(screen.getByRole("button", { name: /^Not checked yet: .*Contract/ }));
    await fix("Friday", "Contract");
    page.becomes(LOW);
    page.ask(true);
    page.ask(false);
    expect(typing("Contract").slice(0, 2)).toEqual(["Friday", true]);
    await press("Cancel", "Contract");
    page.ask(true);
    page.ask(false);
    expect([screen.queryByRole("textbox"), screen.queryByRole("button", { name: /^Not checked yet: .*Contract/ }) !== null]).toEqual([null, true]);
  });

  it("is there again when a question had the place of the page meanwhile", async () => {
    for (const size of [HIGH, LOW]) {
      const page = await over(size);
      await fix("4,750");
      page.ask(true);
      expect(screen.queryByRole("textbox")).toBeNull();
      page.ask(false);
      expect(typing().slice(0, 2)).toEqual(["4,750", true]);
      cleanup();
    }
  });

  it.each([["big window", HIGH], ["side view", SIDE]] as const)("is there again when the %s was hidden: shown again, its page is drawn anew", async (_, size) => {
    const { call } = await over(size, true);
    if (size === SIDE) fireEvent.click(line());
    await fix("4,750");
    cleanup();
    await over(size, true, call);
    expect(typing().slice(0, 2)).toEqual(["4,750", true]);
    expect(size === SIDE ? isOpen() : true).toBe(true);
  });

  it.each([["before the window was hidden", false], ["after it was closed, right behind Save", true]])("is there again when it could not be saved: the server said so %s", async (_, isLate) => {
    const { call } = await over(HIGH);
    let late = () => {};
    answers("madad_answer", () => new Promise((_done, fail) => { late = () => fail(Object.assign(new Error("no number"), { code: "fix_needs_value" })); }));
    await fix("the usual");
    await press(/^Save: /);
    if (!isLate) late();
    await pass();
    cleanup();
    if (isLate) late();
    await pass();
    await over(HIGH, false, call);
    expect(within(card("Website")).queryByRole("alert")?.textContent).toBe(word("after.needsValue", "en"));
    await press(/^Fix: /);
    expect(typing()).toEqual(["the usual", true, 0, 9]);
    // Saved, it is no longer kept.
    answers("madad_answer", undefined);
    type("4,750");
    await press(/^Save: /);
    cleanup();
    await over(HIGH, false, call);
    expect([within(card("Website")).queryByRole("alert"), screen.queryByRole("textbox")]).toEqual([null, null]);
  });

  it("draws nothing else with a key: the page would read the whole call again", async () => {
    const page = await over(HIGH);
    await fix("4");
    const before = page.drawn();
    for (const text of ["4,", "4,7", "4,75", "4,750"]) type(text);
    expect([field().value, page.drawn()]).toEqual(["4,750", before]);
  });

  it("goes with the button that closes it, with Escape, and with the page of another call", async () => {
    const page = await over(HIGH);
    for (const close of [() => press("Cancel"), async () => { fireEvent.keyDown(field(), { key: "Escape" }); }]) {
      await fix("4,750");
      await close();
      page.becomes(LOW);
      expect(screen.queryByRole("textbox")).toBeNull();
      page.becomes(HIGH);
      await press(/^Fix: /);
      expect(field().value, "Fix begins with the value again").toBe("5,000 SAR");
      await press("Cancel");
    }
    await fix("4,750");
    // The same points, on the page of another call and then on their own again.
    for (const call of ["another", page.call]) {
      await page.say(call);
      await pass();
      expect([card("Website") !== null, screen.queryByRole("textbox")], call).toEqual([true, null]);
    }
  });
});

describe("the line over the agreement in the side view", () => {
  it("opens by itself only for something new, not when one of the things behind it is done", async () => {
    await over(SIDE, true);
    fireEvent.click(line());
    let late = (_error: unknown) => {};
    answers("madad_answer", refused("offline"));
    await press(/^Right: /, "Logo");
    expect(within(card("Logo")).getByRole("alert").textContent).toBe(word("after.notSaved", "en"));
    await fix("4,750");
    fireEvent.click(line());
    expect(isOpen()).toBe(false);
    // The other point was answered on the phone meanwhile.
    says({ learned: [AFTER.learned[0], price("f-4", "Logo", 900, { answer: "right" })] });
    await pass(AFTER_EVERY_MS);
    expect(isOpen(), "closed on purpose, and nothing came").toBe(false);
    fireEvent.click(line());
    expect(field().value).toBe("4,750");
    answers("madad_answer", () => new Promise((_done, fail) => { late = fail; }));
    await press(/^Save: /);
    fireEvent.click(line());
    late(new Error("offline"));
    await pass();
    expect([isOpen(), within(card("Website")).getByRole("alert").textContent], "what was not saved is new").toEqual([true, word("after.notSaved", "en")]);
  });
});

describe("when the server has an answer for the point that is being typed", () => {
  it.each([["right", "5,000 SAR · Saved as right", "f-3"], ["not_important", "5,000 SAR · Left out", "f-3"], ["fixed", "4,900 SAR · Fixed and saved", "f-9"]] as const)(
    "keeps the words and Save, and says what the server has: %s", async (answer, told, saved) => {
      await over(HIGH);
      await fix("4,750");
      says({ learned: [price("f-3", "Website", 5000, { answer, ...(answer === "fixed" && { now: price("f-9", "Website", 4900) }) })] });
      await pass(AFTER_EVERY_MS);
      expect(typing().slice(0, 2)).toEqual(["4,750", true]);
      expect(within(card("Website")).queryByRole("button", { name: /^Save: / }), "a way to save it").not.toBeNull();
      expect(within(card("Website")).getByRole("status").textContent).toBe(told);
      await press(/^Save: /);
      // A corrected point is corrected where it stands now; for the one before it is too late.
      expect(callsOf("madad_answer")).toEqual([{ fact: saved, answer: { answer: "fix", text: "4,750" } }]);
      expect(card("Website").textContent).toMatch(/4,750.*Fixed and saved/);
    });

  it("closes the field on Cancel, and shows what the server has", async () => {
    await over(HIGH);
    await fix("4,750");
    says({ learned: [price("f-3", "Website", 5000, { answer: "right" })] });
    await pass(AFTER_EVERY_MS);
    await press("Cancel");
    expect([screen.queryByRole("textbox"), card("Website").textContent]).toEqual([null, expect.stringMatching(/5,000 SAR.*Saved as right/)]);
  });

  it("loses no word when it comes only with Save: the card says that it was not saved, and Fix goes on with them", async () => {
    await over(HIGH);
    await fix("4,750");
    // Corrected on the phone a moment ago.
    says({ learned: [price("f-3", "Website", 5000, { answer: "fixed", now: price("f-9", "Website", 4900) })] });
    answers("madad_answer", refused("fact_changed", 409));
    await press(/^Save: /);
    await pass();
    expect([within(card("Website")).getByRole("alert").textContent, card("Website").textContent]).toEqual([word("after.notSaved", "en"), expect.stringContaining("4,900 SAR")]);
    await press(/^Fix: /);
    expect(field().value).toBe("4,750");
    answers("madad_answer", undefined);
    await press(/^Save: /);
    expect(callsOf("madad_answer").map(({ fact }) => fact)).toEqual(["f-3", "f-9"]);
  });

  it("stays in its place when the server's list goes on without the point, until it is saved or put away", async () => {
    const heard = promise("s-1", "Contract");
    says({ steps: [heard], learned: [price("f-3", "Website", 5000), price("f-4", "Logo", 900)] });
    await over(HIGH);
    await fix("4,750");
    fireEvent.click(screen.getByRole("button", { name: /^Not checked yet: .*Contract/ }));
    await fix("Friday", "Contract");
    // More of the call is read, and five other points are newer; the promise was answered on the phone, so it is a step now.
    says({ steps: [promise("s-1", "Contract", { checked: true })], learned: [5, 6, 7, 8, 9].map((n) => price(`f-${n}0`, `Part ${n}`, n)) });
    await pass(AFTER_EVERY_MS);
    expect([field().value, field("Contract").value]).toEqual(["4,750", "Friday"]);
    expect(screen.getAllByRole("region", { name: /said yes/ })).toHaveLength(5);
    await press(/^Save: /, "Contract");
    await press(/^Save: /);
    expect(callsOf("madad_answer").map(({ fact }) => fact)).toEqual(["s-1", "f-3"]);
    await pass(AFTER_EVERY_MS);
    expect([screen.queryByRole("region", { name: /Contract/ }), screen.queryByRole("region", { name: /Website/ })]).toEqual([null, null]);
  });
});
