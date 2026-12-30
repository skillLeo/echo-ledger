// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { Agreed, CallEvent, CallState, CheckCard } from "../store/events";
import { fastCall } from "../store/testCall";
import { word, type WindowLang } from "../words";
import { CallPage, TITLE, type CallPageProps } from "./CallPage";
import type { CallListener, CallSource } from "./source";
import { startCallPage } from "./start";
import bothYes from "../../../../docs/madad-samples/cards/9-both-yes.json";
import priceChanged from "../../../../docs/madad-samples/cards/1-deal-changed.json";
import saidYes from "../../../../docs/madad-samples/agreed.changed-agreed.json";
import sayText from "../../../../docs/madad-samples/say.text.json";

const CALL = fastCall({ minutes: 1, facts: true });
const [first] = CALL;
if (first.type !== "call.state") throw new Error("a call says first how it stands");
const NAME = "Marker Name";
const stateOf = (change: Partial<CallState>): CallState => ({ ...first.data, ...change, sides: { ...first.data.sides, them: { ...first.data.sides.them, name: NAME } } });
const DEAL = saidYes.data as unknown as Agreed;
const [POINT] = DEAL.items;
const deals = (seq: number, change: Partial<Agreed> = {}): CallEvent => ({ ...first, seq, type: "agreed.changed", data: { ...DEAL, ...change } });
const says = (seq: number, change: Partial<CallState>): CallEvent => ({ ...first, seq, data: stateOf(change) });

let opened: { from: number | undefined; open: boolean }[];
let line: CallListener;
const source: CallSource = {
  open(from, listener) {
    const stream = { from, open: true };
    opened.push(stream);
    line = listener;
    return () => void (stream.open = false);
  },
};

function show(more: Partial<CallPageProps> = {}) {
  return render(<CallPage source={source} lang="en" assistant="Madad" file={{ name: "Marker File" }} links={{ home: "/home", file: "/people/7", recording: (id) => `/recordings/${encodeURIComponent(id)}` }} {...more} />);
}
/** Gives messages and lets the page paint. */
const give = (...messages: CallEvent[]) => act(() => {
  messages.forEach((message) => line.message(message));
  vi.advanceTimersByTime(300);
});
const tell = (what: "lost" | "found" | "over" | "refused") => act(() => {
  line[what]();
  vi.advanceTimersByTime(300);
});
const text = () => document.body.textContent ?? "";

beforeEach(() => {
  opened = [];
  vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "setInterval", "clearInterval", "performance", "requestAnimationFrame", "cancelAnimationFrame"] });
  localStorage.clear();
  Object.defineProperty(window, "innerWidth", { value: 1440, configurable: true });
  Object.defineProperty(window, "innerHeight", { value: 900, configurable: true });
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

describe("the page that follows a call", () => {
  it("opens one stream and closes it when the page goes", () => {
    const page = show();
    give(...CALL.slice(0, 60));
    expect(opened).toEqual([{ from: undefined, open: true }]);
    page.unmount();
    expect(opened).toEqual([{ from: undefined, open: false }]);
  });

  it("says that it can be seen and that it follows, in three languages", () => {
    for (const lang of ["en", "ar", "ur"] as WindowLang[]) {
      const page = show({ lang });
      give(says(1, { state: "live" }));
      expect(text()).toContain(word("web.follows", lang));
      expect(screen.getAllByRole("button", { name: new RegExp(word("web.seen", lang)) }).length).toBeGreaterThan(0);
      expect(text()).not.toContain(word("window.privacy.private", lang));
      expect(text()).toContain(word("web.onComputer", lang));
      page.unmount();
    }
  });

  it("has no button that would change the call", () => {
    show();
    give(...CALL.slice(0, 200));
    const names = screen.getAllByRole("button").map((button) => button.getAttribute("aria-label") ?? button.textContent ?? "");
    for (const key of ["bar.0", "bar.1", "bar.2", "bar.3", "bar.5", "bar.6", "bar.7", "bar.8", "bar.9", "bar.10", "bar.11", "bar.12"] as const) expect(names).not.toContain(word(key, "en", { name: NAME }));
    expect(screen.queryByRole("textbox")).toBeNull();
    expect(screen.queryByRole("button", { name: word("tab.2", "en") })).toBeNull();
  });

  it("says how much help there is, without a way to change it here", () => {
    show();
    give(says(1, { state: "live", level: "every_line" }));
    expect(text()).toContain(word("level.everyLine", "en"));
    expect(screen.queryByRole("radio", { name: word("level.everyLine", "en") })).toBeNull();
    expect(screen.queryByRole("button", { name: word("level.everyLine", "en") })).toBeNull();
  });

  it("has a page for the deal only when there is a point on it, and nothing to press there", () => {
    show();
    const tab = () => screen.queryByRole("button", { name: word("tab.1", "en") });
    give(says(1, { state: "live" }), deals(2, { state: "none", agreed_at: undefined, items: [] }));
    expect(tab()).toBeNull();
    give(deals(3));
    fireEvent.click(tab()!);
    const panel = document.querySelector(".mdf-panel")!;
    expect(panel).toHaveTextContent("Website");
    expect(panel).toHaveTextContent("4,500 SAR");
    // A name stands between two marks that keep its direction.
    expect(panel.textContent!.replace(/[\u2068\u2069]/g, "")).toContain(word("agreed.saved", "en", { name: "Marker File" }));
    expect(panel.querySelectorAll(".mdg button")).toHaveLength(0);
    // The last point taken out again: the page goes, and the file stands there.
    give(deals(4, { state: "none", agreed_at: undefined, items: [] }));
    expect(tab()).toBeNull();
    expect(document.querySelector(".mdf-panel .mdww-file")).not.toBeNull();
  });

  it("keeps the deal in its place after the call, and no longer says what comes during one", () => {
    const during = [word("strip.emptyCheck", "en"), word("strip.emptySay", "en")];
    const strip = () => document.querySelector(".mdf-strip-cards");
    show();
    give(says(1, { state: "live" }), deals(2));
    for (const words of during) expect(strip()).toHaveTextContent(words);
    expect(strip()!.querySelector(".mds-tile")).toBeNull();
    give(says(3, { state: "after" }));
    expect(strip()!.querySelectorAll(".mds-tile")).toHaveLength(1);
    expect(strip()).toHaveTextContent(`${word("L.deal", "en")}Website4,500 SAR`);
    for (const words of during) expect(text()).not.toContain(words);
    // Nobody checked that nothing is wrong.
    expect(text()).not.toContain(word("L.okQuiet", "en"));
    // The same when the line was cut and the page learns all of it at once; and nothing at all when nothing was agreed.
    give(says(4, { state: "ended" }));
    expect(strip()!.querySelectorAll(".mds-tile")).toHaveLength(1);
    cleanup();
    show();
    give(says(1, { state: "ended" }));
    expect(strip()).toBeNull();
  });

  it("shows every point of a long deal after the call, and lets the keyboard reach the rows below", () => {
    const deal = (count: number) => ({ items: Array.from({ length: count }, (_, n) => ({ ...POINT, id: `ag-${n}` })) });
    const tiles = () => document.querySelector<HTMLElement>(".mdww-tiles")!;
    show();
    give(says(1, { state: "after" }), deals(2, deal(4)));
    expect(tiles()).not.toHaveAttribute("tabindex");
    give(deals(3, deal(6)));
    expect(tiles().querySelectorAll(".mds-tile")).toHaveLength(6);
    expect(tiles()).toHaveAttribute("tabindex", "0");
    expect(tiles()).toHaveAccessibleName(word("L.deal", "en"));
  });

  it("puts the points into the yes of both sides, and the deal in its place when that card goes", () => {
    show();
    give(says(1, { state: "live" }), deals(2), { ...first, seq: 3, type: "check.card", data: bothYes.data } as unknown as CallEvent);
    const card = () => document.querySelector(".mdww-card--check .mdc");
    expect(card()!.querySelectorAll(".mdg-tile")).toHaveLength(1);
    expect(card()!.querySelector(".mdg-time")).not.toBeNull();
    give(says(4, { state: "after" }));
    expect(document.querySelectorAll(".mdf-strip-cards .mdg-tile")).toHaveLength(1);
    give({ ...first, seq: 5, type: "check.gone", data: { card_id: bothYes.data.card.id, why: "done" } } as unknown as CallEvent);
    expect(card()).toBeNull();
    expect(document.querySelectorAll(".mdf-strip-cards .mds-tile")).toHaveLength(1);
  });

  it("takes the yes of both sides away as soon as a point is open again", () => {
    show();
    give(says(1, { state: "live" }), deals(2), { ...first, seq: 3, type: "check.card", data: bothYes.data } as unknown as CallEvent);
    expect(document.querySelector('.mdc[data-tone="green"]')).not.toBeNull();
    give(deals(4, { state: "draft", agreed_at: undefined }));
    expect(document.querySelector('.mdc[data-tone="green"]')).toBeNull();
    expect(text()).not.toContain("Both said yes");
  });

  it("opens the whole card over the lines from its one line in a low window, and closes it again", () => {
    Object.defineProperty(window, "innerHeight", { value: 560, configurable: true });
    Object.defineProperty(window, "innerWidth", { value: 1024, configurable: true });
    show();
    const both = bothYes.data.card;
    const card = (seq: number, id: string) => ({ ...first, seq, type: "check.card", data: { card: { ...both, id } } }) as unknown as CallEvent;
    give(says(1, { state: "live" }), deals(2), card(3, "k-1"));
    const line = () => document.querySelector<HTMLButtonElement>(".mds-row > button")!;
    const whole = () => screen.queryByRole("dialog", { name: word("switch.check", "en") });
    expect(line().querySelector(".mdc[data-row]")).not.toBeNull();
    expect(line()).toHaveAttribute("aria-expanded", "false");
    expect(whole()).toBeNull();
    fireEvent.click(line());
    // All of it: the points it stands for are not in the one line.
    expect(whole()!.querySelectorAll(".mdg-tile")).toHaveLength(1);
    fireEvent.keyDown(document.activeElement!, { key: "Escape" });
    expect(whole()).toBeNull();
    expect(line()).toHaveFocus();
    // The next card never opens by itself over the lines.
    fireEvent.click(line());
    give(card(4, "k-2"));
    expect(whole()).toBeNull();
  });

  it("tells a card in two lines on a high phone as soon as the sentence under it has no whole place, as the call window does", () => {
    Object.defineProperty(window, "innerWidth", { value: 418, configurable: true });
    Object.defineProperty(window, "innerHeight", { value: 860, configurable: true });
    const strips = (el: Element) => el.classList.contains("mdf-strip-cards");
    let whole = 300;
    const spies = [
      vi.spyOn(Element.prototype, "scrollHeight", "get").mockImplementation(function (this: Element) { return !strips(this) ? 0 : this.querySelector(".mdww-card--check") ? whole : 230; }),
      vi.spyOn(Element.prototype, "clientHeight", "get").mockImplementation(function (this: Element) { return strips(this) ? 309 : 0; }),
    ];
    const card = { ...first, seq: 2, type: "check.card", data: priceChanged.data } as unknown as CallEvent;
    const say = { ...first, seq: 3, type: "say.text", data: sayText.data } as unknown as CallEvent;
    for (const [height, isWhole] of [[300, true], [406, false]] as const) {
      whole = height;
      show();
      give(says(1, { state: "live" }), card);
      expect(document.querySelector(".mdww-card--check")).not.toBeNull();
      give(say);
      expect([document.querySelector(".mdww-card--check") !== null, document.querySelector(".mds-short .mdc[data-row]") !== null]).toEqual([isWhole, !isWhole]);
      expect(document.querySelectorAll(".mdc--say:not([data-row])")).toHaveLength(1);
      cleanup();
    }
    spies.forEach((spy) => spy.mockRestore());
  });

  it("lets a card that is too long for its place get smaller and then scroll, also with the keyboard", () => {
    const high = (cut: (el: Element) => boolean) => vi.spyOn(Element.prototype, "scrollHeight", "get").mockImplementation(function (this: Element) { return cut(this) ? 50 : 0; });
    const card = { ...first, seq: 3, type: "check.card", data: bothYes.data } as unknown as CallEvent;
    const place = () => document.querySelector<HTMLElement>(".mdww-card--check > .mds-in")!;
    for (const [fits, cut, stop] of [
      ["", () => false, null],
      ["small", (el: Element) => el.classList.contains("mdc") && el.parentElement!.dataset.fit === "", null],
      ["scroll", (el: Element) => el.classList.contains("mdc"), "0"],
    ] as const) {
      const spy = high(cut);
      show();
      give(says(1, { state: "live" }), deals(2), card);
      expect(place().dataset.fit).toBe(fits);
      expect(place().querySelector(".mdc")!.getAttribute("tabindex")).toBe(stop);
      cleanup();
      spy.mockRestore();
    }
  });

  it("says the deal in one line in a low window, with a tick only when both said yes", () => {
    Object.defineProperty(window, "innerHeight", { value: 560, configurable: true });
    Object.defineProperty(window, "innerWidth", { value: 1024, configurable: true });
    show();
    give(says(1, { state: "after" }), deals(2));
    const row = () => document.querySelector<HTMLElement>(".mdww-deal-line")!;
    expect(row()).toHaveTextContent(`${word("L.deal", "en")} · 4,500 SAR`);
    expect(row().dataset.tone).toBe("good");
    give(deals(3, { state: "draft", agreed_at: undefined }));
    expect(row().dataset.tone).toBeUndefined();
  });

  it("keeps the lines when a point of the deal has a part missing", () => {
    const quiet = vi.spyOn(console, "error").mockImplementation(() => undefined);
    show();
    give(says(1, { state: "after" }), { ...(CALL[1] as CallEvent), seq: 2 }, deals(3, { items: [{ ...POINT, topic: null } as unknown as Agreed["items"][number]] }));
    expect(text()).not.toContain(word("web.broken", "en"));
    expect(document.querySelectorAll(".mdw-line").length).toBe(1);
    quiet.mockRestore();
  });

  it("waits while nobody records, and starts by itself", () => {
    show();
    expect(text()).toContain(word("web.opening", "en"));
    give(says(1, { state: "before" }));
    expect(text()).toContain(word("web.notRecording", "en"));
    give(says(2, { state: "live" }), { ...(CALL[1] as CallEvent), seq: 3 });
    expect(text()).not.toContain(word("web.notRecording", "en"));
    expect(document.querySelectorAll(".mdw-line").length).toBe(1);
  });

  it("keeps the lines when the line to the call is lost, and says that the call goes on", () => {
    show();
    give(...CALL.slice(0, 200));
    const lines = document.querySelectorAll(".mdw-line").length;
    expect(lines).toBeGreaterThan(3);
    tell("lost");
    expect(text()).toContain(word("web.reconnecting", "en"));
    expect(document.querySelectorAll(".mdw-line").length).toBe(lines);
    tell("found");
    expect(text()).not.toContain(word("web.reconnecting", "en"));
  });

  it("offers the recording after the call, beside this page", () => {
    show();
    give(says(1, { state: "live" }));
    expect(screen.queryByRole("link", { name: word("bar.12", "en") })).toBeNull();
    expect(text()).toContain(word("web.follows", "en"));
    give(says(2, { state: "after", recording_id: "r/22 dec" }));
    expect(text()).not.toContain(word("web.follows", "en"));
    const link = screen.getByRole("link", { name: word("bar.12", "en") });
    expect(link.getAttribute("href")).toBe("/recordings/r%2F22%20dec");
    expect(link.getAttribute("target")).toBe("_blank");
    expect(link.getAttribute("rel")).toBe("noopener noreferrer");
  });

  it("takes everything of the call away when the right is gone", () => {
    show();
    give(says(1, { state: "live" }), ...CALL.slice(1, 200));
    expect(text()).toContain("Marker File");
    tell("refused");
    expect(text()).toBe(word("web.refused", "en") + word("web.home", "en"));
    expect(document.title).toBe(TITLE);
  });

  it("keeps names and words out of the title", () => {
    show();
    give(says(1, { state: "live" }), ...CALL.slice(1, 200));
    expect(document.title).toBe("Call · EchoLedger");
  });

  it("shows only the title of a card with a rule of your own, whatever the message holds", () => {
    const card = { id: "card-1", check: 6, level: "care", title_key: "check.your_rule", vars: { rule: "RULE 40,000" }, proof: [{ kind: "rule", text: "RULE 40,000" }] } as unknown as CheckCard;
    show();
    give(says(1, { state: "live" }), { ...first, seq: 2, type: "check.card", data: { card } } as CallEvent);
    expect(text()).toContain(word("card.checkRule", "en"));
    expect(text()).not.toContain("40,000");
    expect(document.body.innerHTML).not.toContain("40,000");
  });

  it("shows and hides parts for this page alone, and remembers it here", () => {
    show();
    give(says(1, { state: "live" }), { ...first, seq: 2, type: "check.card", data: { card: { id: "c", check: 6, level: "care", title_key: "check.your_rule", private: true } } } as unknown as CallEvent);
    const strip = screen.getAllByRole("group", { name: word("L.show", "en") })[0];
    fireEvent.click(within(strip).getByRole("switch", { name: word("switch.check", "en") }));
    expect(document.querySelector(".mdww-card--check")).toBeNull();
    expect(Object.keys(localStorage)).toEqual(["echoledger.callWindow.v1"]);
    expect(opened).toHaveLength(1);
  });

  it("leaves out a card with a part missing and keeps the lines, and the next card has its place again", () => {
    const quiet = vi.spyOn(console, "error").mockImplementation(() => undefined);
    const start = CALL.slice(0, 60).filter(({ type }) => !/^(check|say)\./.test(type)).map((message, n) => ({ ...message, seq: n + 1 }) as CallEvent);
    const amount = (value: number) => ({ kind: "amount", value, unit: "SAR" });
    const shows = (seq: number, id: string, vars: object | null) => ({ ...first, seq, type: "check.card", data: { card: { id, check: 2, level: "amber", title_key: "check.changed_in_call", why: { line_id: "them-1" }, since_ms: 0, vars } } }) as unknown as CallEvent;
    show();
    give(...start);
    const lines = document.querySelectorAll(".mdw-line").length;
    expect(lines).toBeGreaterThan(0);
    for (const [n, vars] of [null, { before: amount(5000) }].entries()) {
      give(shows(start.length + 1 + n, `broken-${n}`, vars));
      expect(document.querySelector(".mdc")).toBeNull();
      expect(document.querySelectorAll(".mdw-line")).toHaveLength(lines);
      expect(text()).not.toContain(word("web.broken", "en"));
    }
    give(shows(start.length + 3, "broken-1", { before: amount(5000), now: amount(4000) }));
    expect(document.querySelector(".mdc")).toHaveTextContent("4,000 SAR");
    quiet.mockRestore();
  });

  it("names the two things an open question is between, as they stand in its line", () => {
    const call = fastCall({ minutes: 3, facts: true });
    const at = call.findIndex((message) => message.type === "check.card" && message.data.card.check === 7);
    const card = call[at];
    if (card?.type !== "check.card" || !card.data.card.why) throw new Error("the test call has an open question");
    const { line_id, fact_id } = card.data.card.why;
    const readings = [{ value: 15, text: "fifteen", ears: 1 }, { value: null, text: "", ears: 1 }, { value: 50, text: "fifty", ears: 1 }];
    show();
    give(...call.slice(0, at + 1));
    expect(document.querySelector(".mdww-card--check")).toHaveTextContent(word("card.unclear", "en"));
    const { record } = [...call.slice(0, at)].reverse().flatMap((message) => (message.type === "fact.ask" && message.data.line.id === line_id ? { record: message.data.line } : []))[0];
    const facts = record.facts.map((fact) => (fact.id === fact_id ? { ...fact, readings } : fact));
    give({ ...card, seq: card.seq + 1, type: "fact.ask", data: { fact_id, line: { ...record, rev: record.rev + 1, facts } } } as CallEvent);
    expect(document.querySelector(".mdww-card--check")).toHaveTextContent(word("card.wasIt", "en", { a: "15%", b: "50%" }));
  });

  it("has the sentence for an open question to read out and to copy, and nothing that would ask the call itself", async () => {
    const call = fastCall({ minutes: 3, facts: true });
    const asked = call.find((message) => message.type === "fact.ask" && message.data.line.side === "them");
    if (asked?.type !== "fact.ask") throw new Error("the test call has an open question of the other side");
    const { fact_id, line: record } = asked.data;
    const readings = [{ value: 15, text: "fifteen", ears: 1 }, { value: 50, text: "fifty", ears: 1 }];
    const wrote = vi.fn(() => Promise.resolve());
    Object.defineProperty(navigator, "clipboard", { value: { writeText: wrote }, configurable: true });
    show();
    give(...call.slice(0, call.indexOf(asked)), { ...asked, data: { fact_id, line: { ...record, lang: "en", facts: record.facts.map((fact) => (fact.id === fact_id ? { ...fact, readings } : fact)) } } } as CallEvent);
    const names = () => screen.getAllByRole("button").map((button) => button.getAttribute("aria-label") ?? button.textContent ?? "");
    expect(names().filter((name) => name.includes(word("again.ask", "en")))).toEqual([]);
    fireEvent.click(screen.getByRole("button", { name: new RegExp(`^${word("again.askThem", "en")}`) }));
    const card = within(screen.getByRole("dialog"));
    expect(document.querySelector(".mdg-says-it")).toHaveTextContent("Sorry, did you say fifteen or fifty? One-five or five-zero?");
    expect(card.getAllByRole("button").map((button) => button.textContent)).toEqual([word("strip.copy", "en"), word("again.close", "en")]);
    fireEvent.click(card.getByRole("button", { name: word("strip.copy", "en") }));
    await act(async () => {});
    expect(wrote).toHaveBeenCalledWith("Sorry, did you say fifteen or fifty? One-five or five-zero?");
  });

  it("shows fixed words when the page itself breaks, and says nothing of the call, not even in the console", () => {
    const said = vi.spyOn(console, "error").mockImplementation(() => undefined);
    const Broken = () => { throw new Error("Marker words of the call"); };
    const place = document.body.appendChild(document.createElement("div"));
    let stop: () => void = () => undefined;
    act(() => void (stop = startCallPage(place, { source, lang: "en", assistant: "Madad", file: { name: "Marker File" }, links: { home: "/home" }, filePanel: <Broken /> })));
    give(says(1, { state: "live" }));
    expect(place.textContent).toContain(word("web.broken", "en"));
    expect(place.textContent).not.toContain("Marker");
    expect(said.mock.calls.map((call) => call.map((part) => (part instanceof Error ? part.message : String(part))).join(" ")).join("\n")).not.toContain("Marker");
    expect(opened.filter(({ open }) => open)).toHaveLength(0);
    act(() => stop());
    place.remove();
    said.mockRestore();
  });
});
