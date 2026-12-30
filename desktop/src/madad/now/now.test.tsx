import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterAll, afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { callsOf, Channel, flushAsync, resetTauriMock, respondAll, respondWith } from "../../test/tauri";
import { KEPT_KEY } from "../adjust/choices";
import { CallFrame } from "../frame";
import { theCall } from "../live/LiveCall";
import { callState } from "../store/testCall";
import { word } from "../words";
import * as rules from "./best";
import * as heardWords from "./heard";
import * as words from "./words";

const { say } = words;

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

/** The page follows the call once, whichever test here opens the window first, and `resetTauriMock` forgets how. */
let line: (typeof Channel.instances)[number] | undefined;
const theLine = () => (line ??= Channel.instances[0]);
const refuse = (code: string, status?: number) => () => { throw Object.assign(new Error(code), { code, status }); };
const JAMES = { id: "p_james", name: "James", kind: "client" };
const read = (change: object = {}) => ({ kept: true, state: "ready", file: JAMES, steps: [], open: [], learned: [], ...change });
const STEP = { what: "promise", id: "s1", topic: { names: { en: "Contract", ar: "x", ur: "x" } }, by: "me", due: "2027-01-10", times: 1, proof: [] };
let stands = "transcribe";

beforeEach(() => {
  resetTauriMock();
  stands = "transcribe";
  respondAll({ madad_follow: undefined, call_facts: null, ui_flags: { ui_flags: { md_page: true } }, call_goal: "", madad_filing: null, madad_page_open: "browser", madad_people: [JAMES] });
  respondWith("madad_what_now", () => stands);
  respondWith("madad_after", refuse("not_yet"));
});
afterEach(() => { theLine(); cleanup(); localStorage.clear(); vi.restoreAllMocks(); vi.useRealTimers(); });
afterAll(() => theCall().stop());

const TITLE = say("title", "en");
const question = () => screen.queryByRole("heading", { name: TITLE });
const heard = () => screen.queryByRole("complementary", { name: say("heard", "en") });
const button = (name: string) => screen.getByRole("button", { name });
/** By the title, which is read first; the rest of what stands on it follows. */
const way = (name: string) => screen.getByRole("button", { name: (all) => all.startsWith(`${name} `) });
const wait = (ms: number) => act(async () => { await new Promise((done) => setTimeout(done, ms)); });

let calls = 0;
/** A call of this test: its messages, numbered by themselves. */
function aCall({ sides = ["me", "them"] }: { sides?: ("me" | "them")[] } = {}) {
  const call = `c_now_${++calls}`;
  let seq = 0;
  const message = (type: string, at_ms: number, data: unknown) => ({ v: 1, call, seq: ++seq, type, at_ms, data });
  const state = (is: string) => message("call.state", seq * 1000, { ...callState, state: is, sides: { me: { lang: "en" }, them: { lang: "en", name: "James" } } });
  const said = (n: number, side: "me" | "them", text: string, facts: object[] = []) => message("line.settled", n * 1000, {
    changed: false, line: { id: `${side}-${n}`, side, n, rev: 1, start_ms: n * 1000, end_ms: n * 1000 + 900, lang: "en", ears: 2, state: "clear", heard: { text }, shown: { text, from: "ear1" }, facts },
  });
  const fact = (value: object) => ({ id: "f1", state: "clear", in_heard: [0, 5], in_shown: [0, 5], sound: [571_000, 572_000], ears: 2, readings: [], tries: 0, ...value });
  const hear = (...messages: unknown[]) => act(async () => { messages.forEach((one) => theLine()!.onmessage(one)); await new Promise((painted) => setTimeout(painted, 200)); });
  const price = (n: number, side: "me" | "them") => said(n, side, "5,000 for the website", [fact({ kind: "amount", value: 5000, unit: "SAR" })]);
  /** Both said yes to it in this call: at 5 s and at 6 s. */
  const deal = (topic: object = { id: "t1", names: { en: "Website", ar: "x", ur: "x" } }) => message("agreed.changed", 7000, { state: "draft", items: [{ id: "ag-1", version: 1, topic, deal: { value: { kind: "amount", value: 5000, unit: "SAR" },
    proof: (["them", "me"] as const).map((side, i) => ({ kind: "this_call", line_id: `${side}-${5 + i}`, start_ms: (5 + i) * 1000, end_ms: (5 + i) * 1000 + 900, said_by: side, quote: "Yes", quote_lang: "en" })) } }] });
  return { call, state, said, fact, hear, price, deal, start: () => hear(state("live"), ...sides.map((side, n) => said(n + 1, side, `hello ${n}`))), end: () => hear(state("after")) };
}
/** The window with a call in it that has a price and has just ended. */
async function ended(more: (call: ReturnType<typeof aCall>) => unknown[] = (call) => [call.price(5, "them"), call.deal()]) {
  const onClose = vi.fn();
  const page = render(<CallFrame onClose={onClose} onEnlarge={() => {}} />);
  await act(flushAsync);
  const call = aCall();
  await call.start();
  await call.hear(...more(call));
  expect(question()).toBeNull();
  expect(heard()).toBeNull();
  const at = performance.now();
  await call.end();
  return { ...call, onClose, page, at };
}

describe("the moment a call ends", () => {
  it("shows within a second what was heard clearly, asks what now, and opens nothing by itself", async () => {
    const { call, at } = await ended();
    await screen.findByRole("heading", { name: TITLE });
    expect(performance.now() - at).toBeLessThan(1000);
    expect(within(heard()!).getByText("5,000 SAR")).toBeTruthy();
    expect(heard()!.textContent).toContain(`Website \u00b7 ${word("W.agreed", "en")}`);
    expect(way(say("confirm", "en")).dataset.best).toBe("true");
    expect(way(say("sign", "en")).getAttribute("aria-disabled")).toBe("true");
    expect(document.querySelector(".mdf-strip")).toBeNull();
    expect(callsOf("madad_what_now")[0]).toEqual({ call });
    // The server has nothing of it yet, so a page cannot be opened, and that is said.
    expect(way(say("confirm", "en")).getAttribute("aria-disabled")).toBe("true");
    expect(screen.getByText(say("wait", "en"))).toBeTruthy();
    fireEvent.click(way(say("confirm", "en")));
    expect(callsOf("madad_page_open")).toEqual([]);
  });

  it("shows no value out of a single sentence: a calm line until something is agreed, and the recording to open", async () => {
    for (const said of [(call: ReturnType<typeof aCall>) => [call.price(5, "them")], (call: ReturnType<typeof aCall>) => [call.price(5, "them"), call.deal(), call.said(8, "them", "Sorry, 4,000", [call.fact({ kind: "amount", value: 4000, unit: "SAR", state: "ask" })])]]) {
      respondWith("madad_after", refuse("not_yet"));
      await ended(said);
      await screen.findByRole("heading", { name: TITLE });
      expect(within(heard()!).getByRole("status").textContent).toBe(say("reading", "en"));
      expect(within(heard()!).queryByRole("listitem")).toBeNull();
      expect(document.querySelector(".mdn")!.textContent).not.toMatch(/SAR|5,000|4,000/);
      expect(screen.getByRole("button", { name: word("bar.12", "en") })).toBeTruthy();
      cleanup();
      // Read to the end, it is not still reading.
      respondAll({ madad_after: read() });
      await ended(said);
      await screen.findByText(word("window.emptyAgreed", "en"));
      cleanup();
    }
  });

  it("opens the page of this call when the person presses, also only a copy, and says where it waits", async () => {
    respondAll({ madad_after: read({ steps: [STEP] }) });
    const { call } = await ended();
    await screen.findByText(say("who", "en"));
    fireEvent.click(way(say("confirm", "en")));
    await screen.findByText(say("opened", "en"));
    // In a window of its own, that is said.
    respondAll({ madad_page_open: "window" });
    fireEvent.click(way(say("copy", "en")));
    await screen.findByText(say("openedHere", "en"));
    expect(callsOf("madad_page_open")).toEqual([{ call, lang: "en", copy: false }, { call, lang: "en", copy: true }]);
    respondWith("madad_page_open", refuse("no_browser"));
    fireEvent.click(way(say("confirm", "en")));
    expect((await screen.findByRole("alert")).textContent).toBe(say("failed", "en"));
  });

  it("answers a press directly under the card that was pressed: under all the cards it was out of sight in a small window", async () => {
    respondAll({ madad_after: read({ steps: [STEP] }) });
    await ended();
    await screen.findByText(say("who", "en"));
    fireEvent.click(way(say("confirm", "en")));
    const opened = await screen.findByText(say("opened", "en"));
    expect(way(say("confirm", "en")).nextElementSibling).toBe(opened);
    respondWith("madad_page_open", refuse("no_browser"));
    fireEvent.click(way(say("copy", "en")));
    const failed = await screen.findByRole("alert");
    expect(way(say("copy", "en")).nextElementSibling).toBe(failed);
    expect(screen.queryByText(say("opened", "en"))).toBeNull();
    cleanup();
    // While the call is still being saved, the first card says so in the same place.
    respondWith("madad_after", refuse("not_yet"));
    await ended();
    const waits = await screen.findByText(say("wait", "en"));
    expect(way(say("confirm", "en")).nextElementSibling).toBe(waits);
  });

  it("says why there is no page for a call that is in nobody's file, marks no way that cannot be gone, and opens the recording to choose who it was", async () => {
    respondAll({ madad_after: read({ file: null }) });
    const { call } = await ended();
    const reason = await screen.findByText(say("noFile", "en"));
    fireEvent.click(way(say("confirm", "en")));
    expect(callsOf("madad_page_open")).toEqual([]);
    expect(document.querySelector("[data-best]")).toBeNull();
    fireEvent.click(within(reason.parentElement!).getByRole("button", { name: word("bar.12", "en") }));
    expect(callsOf("madad_open_recording")).toEqual([{ call }]);
  });

  it("sees who was chosen in the app when our user comes back to the window, and asks no more once it is known", async () => {
    respondAll({ madad_after: read({ file: null }) });
    await ended();
    await screen.findByText(say("noFile", "en"));
    const asked = () => callsOf("madad_after").length;
    const before = asked();
    // Behind the main window nothing is asked.
    const seen = vi.spyOn(document, "visibilityState", "get").mockReturnValue("hidden");
    await act(async () => { document.dispatchEvent(new Event("visibilitychange")); await flushAsync(); });
    expect(asked()).toBe(before);
    seen.mockRestore();
    respondAll({ madad_after: read() });
    for (const back of [() => window.dispatchEvent(new Event("focus")), () => document.dispatchEvent(new Event("visibilitychange"))]) await act(async () => { back(); await flushAsync(); });
    expect(asked()).toBe(before + 1);
    expect(screen.queryByText(say("noFile", "en"))).toBeNull();
    expect(way(say("confirm", "en")).getAttribute("aria-disabled")).toBeNull();
    expect(document.querySelector("[data-best]")).toBeTruthy();
  });

  it("says it when the recording could not be opened", async () => {
    respondAll({ madad_after: read({ file: null }) });
    await ended();
    const reason = await screen.findByText(say("noFile", "en"));
    const open = () => fireEvent.click(within(reason.parentElement!).getByRole("button", { name: word("bar.12", "en") }));
    for (const [code, says] of [["not_found", "This call is not here any more."], ["locked", "That did not work. Please try again."]] as const) {
      respondWith("madad_open_recording", refuse(code));
      open();
      expect((await within(reason.parentElement!).findByText(says)).getAttribute("role")).toBe("alert");
    }
    respondAll({ madad_open_recording: undefined });
    open();
    await act(flushAsync);
    expect(screen.queryByRole("alert")).toBeNull();
  });

  it("keeps it for the person: today's page comes, and the question not again, also after the window was closed", async () => {
    respondAll({ madad_after: read({ steps: [STEP] }) });
    const { page } = await ended();
    await screen.findByRole("heading", { name: TITLE });
    expect(within(heard()!).getByRole("heading", { name: say("who", "en") })).toBeTruthy();
    // The small window was scrolled down to this button; the page that comes begins at its top.
    document.querySelector(".mdn")!.scrollTop = 300;
    fireEvent.click(way(say("keep", "en")));
    expect(document.querySelector(".mdn")!.scrollTop).toBe(0);
    expect(question()).toBeNull();
    expect(screen.getByRole("heading", { name: word("L.next", "en") })).toBeTruthy();
    // Today's page has the steps itself, so they are not there twice; the prices stay.
    expect(within(heard()!).getAllByRole("heading").map((one) => one.textContent)).toEqual([say("heard", "en"), say("prices", "en")]);
    page.unmount();
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    await wait(50);
    expect(screen.getByRole("heading", { name: word("L.next", "en") })).toBeTruthy();
    expect(question()).toBeNull();
  });
});

describe("never two questions, and never a wrong one", () => {
  it("waits until today's question about the recording is answered", async () => {
    for (const first of ["closing", "asked"]) {
      stands = first;
      await ended();
      await wait(50);
      expect(question(), first).toBeNull();
      expect(heard(), first).not.toBeNull();
      stands = "transcribe";
      await screen.findByRole("heading", { name: TITLE }, { timeout: 2500 });
      cleanup();
    }
  });

  it("asks nothing for a recording that is not transcribed, was deleted, or of which nobody knows how it stands", async () => {
    for (const is of ["audio", "delete", "gone"]) {
      stands = is;
      await ended();
      await wait(50);
      expect(question(), is).toBeNull();
      cleanup();
    }
    respondWith("madad_what_now", refuse("locked"));
    await ended();
    await wait(50);
    expect(question()).toBeNull();
  });

  it("asks nothing after a call without a price, a date or a task, and nothing about a price that was not clear", async () => {
    await ended(({ said, fact }) => [said(5, "them", "15 or 50", [fact({ kind: "amount", value: 15, unit: "SAR", state: "unsure" })])]);
    await wait(50);
    expect(question()).toBeNull();
    expect(heard()!.textContent).not.toContain("SAR");
  });

  it("leaves the question whose file the call goes to alone on the page", async () => {
    respondAll({ madad_after: read({ file: null }), madad_filing: { id: 1, file: JAMES.id, was: null, people: 3, link: false } });
    await ended();
    expect(await screen.findByText(word("after.keepAsk", "en", { name: "James" }))).toBeTruthy();
    expect(question()).toBeNull();
  });

  it("marks no way when only one side was recorded", async () => {
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    await act(flushAsync);
    const call = aCall({ sides: ["me"] });
    await call.start();
    await call.hear(call.price(5, "me"));
    await call.end();
    await screen.findByRole("heading", { name: TITLE });
    expect(document.querySelector("[data-best]")).toBeNull();
    expect(screen.getByText(say("why.oneSide", "en"))).toBeTruthy();
  });

  it("asks as often as the person wants, and Never can be undone in Adjust", async () => {
    await ended();
    await screen.findByRole("heading", { name: TITLE });
    fireEvent.click(button(say("change", "en")));
    fireEvent.click(screen.getByRole("radio", { name: say("ask.never", "en") }));
    expect(question()).toBeNull();
    expect(JSON.parse(localStorage.getItem(KEPT_KEY)!).ask).toBe("never");
    fireEvent.click(button("Adjust"));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("radio", { name: say("ask.always", "en") }));
    expect(question()).not.toBeNull();
  });
});

describe("a call about something private", () => {
  const marked = () => [...document.querySelectorAll<HTMLElement>("[data-best]")].map((one) => one.querySelector("strong")!.textContent);

  it("gets \"Keep it for me\" marked and says why, and the summary can still be chosen", async () => {
    respondAll({ madad_after: read({ steps: [STEP], private: false }) });
    const { call } = await ended((call) => [call.said(4, "them", "The doctor found something, I need surgery."), call.price(5, "them"), call.deal()]);
    await screen.findByText(say("who", "en"));
    expect(marked()).toEqual([say("keep", "en")]);
    expect(way(say("keep", "en")).textContent).toContain(say("why.private", "en"));
    // It is the first of the ways, and its mark stands beside the title, not on it.
    expect(document.querySelector(".mdn-ways")!.firstElementChild).toBe(way(say("keep", "en")));
    expect(document.querySelector(".mdn-best")!.previousElementSibling!.textContent).toBe(say("keep", "en"));
    fireEvent.click(way(say("confirm", "en")));
    await screen.findByText(say("opened", "en"));
    expect(callsOf("madad_page_open")).toEqual([{ call, lang: "en", copy: false }]);
  });

  it("is private too when only the server found it in the finished words", async () => {
    respondAll({ madad_after: read({ private: true }) });
    await ended();
    await waitFor(() => expect(marked()).toEqual([say("keep", "en")]));
    cleanup();
    // Nobody knows yet, or a server that never says it: what the window heard counts.
    for (const says of [{ private: null }, {}]) {
      respondAll({ madad_after: read(says) });
      await ended();
      await screen.findByRole("heading", { name: TITLE });
      expect(marked()).toEqual([say("confirm", "en")]);
      cleanup();
    }
  });

  it("asks no question when nothing was said that could be sent, unless the person wants to be asked always", async () => {
    await ended((call) => [call.said(5, "them", "My lawyer is ill.")]);
    await wait(50);
    expect(question()).toBeNull();
    cleanup();
    localStorage.setItem(KEPT_KEY, JSON.stringify({ ask: "always" }));
    await ended((call) => [call.said(5, "them", "My lawyer is ill.")]);
    await screen.findByRole("heading", { name: TITLE });
    expect(marked()).toEqual([say("keep", "en")]);
  });
});

describe("the call window without What now?", () => {
  it("is today's page to the letter while the switch is off, and asks the core nothing", async () => {
    respondAll({ ui_flags: { ui_flags: { md_page: false } }, madad_after: read() });
    await ended();
    await wait(50);
    expect([question(), heard(), document.querySelector(".mdn")]).toEqual([null, null, null]);
    expect(callsOf("madad_what_now")).toEqual([]);
    fireEvent.click(button("Adjust"));
    expect(within(screen.getByRole("dialog")).queryByRole("radiogroup", { name: say("ask", "en") })).toBeNull();
  });

  it("goes on when any part of What now? fails: today's page and its strip stand there, the bars too, and the recording is told nothing", async () => {
    const quiet = vi.spyOn(console, "error").mockImplementation(() => undefined);
    const fails = () => { throw new Error("broken"); };
    const stays = (what: string) => {
      expect(button("Close this window"), what).toBeTruthy();
      expect(document.querySelectorAll(".mdw-line").length, what).toBeGreaterThan(0);
      expect(question(), what).toBeNull();
    };
    // The rules only decide whether it asks: without them it does not ask.
    for (const [what, broken] of [["finished", vi.spyOn(heardWords, "finished")], ["saidIn", vi.spyOn(heardWords, "saidIn")], ["whatNow", vi.spyOn(rules, "whatNow")]] as const) {
      broken.mockImplementation(fails);
      await ended();
      await wait(50);
      expect(broken, what).toHaveBeenCalled();
      stays(what);
      cleanup();
      broken.mockRestore();
    }
    // What the page itself needs takes only the page away.
    const page: [string, () => { mockRestore(): void }][] = [
      ["agreedIn", () => vi.spyOn(heardWords, "agreedIn").mockImplementation(fails)],
      ["priceIn", () => vi.spyOn(heardWords, "priceIn").mockImplementation(fails)],
      ["say", () => vi.spyOn(words, "say").mockImplementation(fails)],
      ["an unknown reason", () => vi.spyOn(rules, "whatNow").mockReturnValue({ best: "confirm", why: "no such reason" as never })],
    ];
    for (const [what, breaks] of page) {
      const broken = breaks();
      await ended();
      await wait(50);
      expect(broken, what).toHaveBeenCalled();
      stays(what);
      expect(document.querySelector(".mdn"), what).toBeNull();
      expect(document.querySelector(".mdf-strip"), what).not.toBeNull();
      cleanup();
      broken.mockRestore();
    }

    // The next call is recorded and written along, whatever became of the page of the last one.
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    await act(flushAsync);
    const next = aCall();
    await next.start();
    expect(screen.getByText(word("L.rec", "en"))).toBeTruthy();
    expect(document.querySelectorAll(".mdw-line").length).toBeGreaterThan(0);
    for (const command of ["stop_recording", "pause_recording", "pending_discard", "pending_delete", "start_recording"]) expect(callsOf(command), command).toEqual([]);
    quiet.mockRestore();
  });

  it("stands as without What now? when a point of the deal comes without its name", async () => {
    const quiet = vi.spyOn(console, "error").mockImplementation(() => undefined);
    const looks: string[] = [];
    for (const on of [false, true]) {
      respondAll({ ui_flags: { ui_flags: { md_page: on } } });
      await ended((call) => [call.price(5, "them"), call.deal({ id: "t1", names: {} })]);
      await wait(50);
      expect(button("Close this window"), String(on)).toBeTruthy();
      expect(document.querySelector(".mdn"), String(on)).toBeNull();
      // What was already read out for a screen reader (role=log) is not read out a second time.
      looks.push([...document.querySelectorAll(".mdw-line")].map((one) => one.textContent).join("\n"));
      cleanup();
    }
    expect(looks[0]).toContain("5,000 for the website");
    expect(looks[1]).toBe(looks[0]);
    quiet.mockRestore();
  });
});

describe("the look of What now?", () => {
  const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "now.css"), "utf8").replace(/\/\*[\s\S]*?\*\//g, "");
  it("takes every colour, size and time from the tokens, and only ones that are there", () => {
    expect(css.match(/#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(|(?<![\w.-])(?!0s\b)\d*\.?\d+(?:px|r?em|ch|d?v[hw]|vmin|vmax|pt|m?s)\b/gi)).toBeNull();
    const here = dirname(fileURLToPath(import.meta.url));
    const known = readFileSync(join(here, "../../tokens.css"), "utf8") + readFileSync(join(here, "../frame/frame.css"), "utf8") + css;
    expect([...new Set([...css.matchAll(/var\((--[\w-]+)/g)].map(([, name]) => name))].filter((name) => !known.includes(`${name}:`))).toEqual([]);
  });

  it("gives the list all its height in a narrow window: it was cut through its second row over 200 px of nothing", () => {
    const rules = (text: string) => [...text.replace(/\/\*[\s\S]*?\*\//g, "").matchAll(/([^{}]+)\{([^{}]*)\}/g)].map(([, of, says]) => ({ of: of.trim(), says }));
    expect(rules(css).filter(({ of, says }) => of.endsWith(".mdn-heard") && says.includes("max-block-size"))).toEqual([]);
    const frame = rules(readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../frame/frame.css"), "utf8"));
    expect(frame.find(({ of }) => of === '.mdf[data-side][data-moment="after"] .mdf-strip')?.says).toContain("flex: 0 1 auto");
  });
});
