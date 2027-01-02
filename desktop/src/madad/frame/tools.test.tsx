// The two tools of the bottom bar in the connected window: what they ask of the core, what they never do without a press, and what is said
// when something stands in the way.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { CallFacts } from "../../lib/ipc";
import { callsOf, Channel, emitEvent, fail, flushAsync, invoke, resetTauriMock, respond, respondAll, respondWith } from "../../test/tauri";
import { fastCall } from "../store/testCall";
import { word, type WindowLang, type WordKey } from "../words";
import { HEARD_MS } from "../live/languages";
import { CallFrame } from "./index";
import { LanguagesPopUp } from "./Languages";
import { LookPopUp } from "./LookAtScreen";
import { PRIVACY, type PrivacyKind } from "./privacy";
import { CODES, hear, NOTICES, stepOf, type HelpState, type LookAtScreen } from "./screenLook";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "../../../..");
let line: (typeof Channel.instances)[number] | undefined;
const theLine = () => (line ??= Channel.instances[0]);
const [first] = fastCall({ minutes: 1, facts: true });
if (first.type !== "call.state") throw new Error("a call says first how it stands");
const { sides } = first.data;

const facts: CallFacts = { side: false, onTop: false, shown: false, line: "private", lineWords: "", staysPrivate: true };
const help: HelpState = {
  session_id: "as-1", on: true, supported: true, window: { kind: "window", title: "Quotation-v2.pdf", app: "Preview" }, busy: false, system_picker: false,
  secret_pending: false, unread: false, looks_left: null, notice: null, permission: true,
};
/** What the core answers now, and what it was asked to do about the screen. */
let state: HelpState;
const about = () => invoke.mock.calls.map(([name]) => name).filter((name) => name.startsWith("screen_help_") && name !== "screen_help_state");
const looks = () => callsOf("screen_help_look");
const flags = (on: boolean) => ({ ui_flags: { ca_screen_help: on }, ui_classic: false });

const button = (name: string | RegExp) => screen.getByRole("button", { name });
const reasonOf = (b: HTMLElement) => document.getElementById(b.getAttribute("aria-describedby") ?? "")?.textContent;
const popUp = () => screen.queryByRole("dialog", { name: "Look at screen" });
const panel = () => document.querySelector<HTMLElement>(".mdf-proof");
let calls = 0;
/** The last message of each call. A call that did not begin with its first one would be asked for anew, on another line than this one. */
let told: Record<string, number> = {};
const theCall = () => `c_tools_${calls}`;
const says = (more: object = {}, call = theCall()) => act(async () => {
  theLine()!.onmessage({ ...first, call, seq: (told[call] = (told[call] ?? 0) + 1), data: { ...first.data, state: "live", checks: "on", sides: { ...sides, me: { lang: "ar" }, them: { lang: "en", name: "James" } }, ...more } });
  await new Promise((done) => setTimeout(done, 60));
});
const tell = (message: object) => emitEvent("assist:message", message);
const openWindow = async () => {
  const page = render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
  await flushAsync();
  await says();
  await act(flushAsync);
  return page;
};

beforeEach(() => {
  resetTauriMock();
  vi.stubGlobal("innerWidth", 1440);
  vi.stubGlobal("innerHeight", 900);
  calls++;
  told = {};
  state = { ...help };
  respondAll({ madad_follow: undefined, call_facts: facts, ui_flags: flags(true), madad_command: undefined, madad_languages: null });
  respondWith("screen_help_state", () => state);
});
afterEach(() => { theLine(); vi.unstubAllGlobals(); });

describe("what opens over a tool", () => {
  it("has a title of its own and is no second head of the window, for a screen reader", async () => {
    await openWindow();
    fireEvent.click(button("Look at screen"));
    expect(within(popUp()!).getByRole("heading", { name: "Look at screen" })).toBeTruthy();
    expect(within(popUp()!).queryByRole("banner")).toBeNull();
  });
});

describe("Look at screen", () => {
  it("is grey with its reason while the server does not offer it, and asks nothing of the core", async () => {
    respond("ui_flags", flags(false));
    await openWindow();
    const look = button("Look at screen");
    expect(look.getAttribute("aria-disabled")).toBe("true");
    expect(reasonOf(look)).toBe(word("look.unavailable", "en"));
    fireEvent.click(look);
    expect(popUp()).toBeNull();
    expect([...about(), ...callsOf("screen_help_state")]).toEqual([]);

    // The server turns it on while the window stands there, and off again while it is open: what was open goes.
    await emitEvent("ui:flags", flags(true));
    fireEvent.click(button("Look at screen"));
    await act(flushAsync);
    expect(popUp()).toBeTruthy();
    await emitEvent("ui:flags", flags(false));
    expect(popUp()).toBeNull();
    expect(about()).toEqual([]);
  });

  it("says that it is off while the person has it off, sends nothing, and turning it on sends nothing either", async () => {
    state = { ...help, on: false, window: null };
    respondWith("screen_help_set", ({ on }) => (state = { ...help, on: on as boolean }));
    await openWindow();
    fireEvent.click(button("Look at screen"));
    await act(flushAsync);
    const mine = screen.getByRole("switch", { name: "Look at screen in this call" });
    expect(mine.getAttribute("aria-checked")).toBe("false");
    expect(popUp()!.textContent).toContain(word("look.off", "en", { assistant: word("brand.assistant", "en") }));
    expect(within(popUp()!).queryByRole("button", { name: "Look at this window" })).toBeNull();
    expect(about()).toEqual([]);

    fireEvent.click(mine);
    await act(flushAsync);
    expect(callsOf("screen_help_set")).toEqual([{ on: true }]);
    expect(within(popUp()!).getByRole("button", { name: "Look at this window" })).toBeTruthy();
    expect(looks()).toEqual([]);
  });

  it("says that the system does not allow it, opens the system's settings on a press, and sends nothing", async () => {
    state = { ...help, permission: false };
    respond("open_privacy_settings", undefined);
    await openWindow();
    fireEvent.click(button("Look at screen"));
    await act(flushAsync);
    expect(popUp()!.textContent).toContain(word("look.noPermission", "en"));
    expect(within(popUp()!).queryByRole("button", { name: "Look at this window" })).toBeNull();
    fireEvent.click(button("Open the settings"));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "screen" }]);
    expect(looks()).toEqual([]);
  });

  it("says why nothing was sent when the window is a test or exam page, and opens no answer", async () => {
    respondWith("screen_help_look", () => (state = { ...help, notice: "Screen help is off on test and exam pages." }));
    await openWindow();
    fireEvent.click(button("Look at screen"));
    await act(flushAsync);
    fireEvent.click(button("Look at this window"));
    await act(flushAsync);
    expect(looks()).toHaveLength(1);
    expect(within(popUp()!).getByRole("alert").textContent).toBe(word("look.testPage", "en"));
    expect(panel()).toBeNull();
  });

  it("says that it needs the Call Assistant when none runs in this call", async () => {
    state = { ...help, session_id: null, on: false };
    await openWindow();
    fireEvent.click(button("Look at screen"));
    await act(flushAsync);
    expect(popUp()!.textContent).toContain(word("look.noAssistant", "en"));
    expect(within(popUp()!).queryByRole("switch")).toBeNull();
    expect(about()).toEqual([]);
  });

  it("looks once for each press, and the answer comes on the right side; the next call leaves nothing of it", async () => {
    respondWith("screen_help_look", () => (state = { ...help, busy: true }));
    await openWindow();
    const look = button("Look at screen");
    fireEvent.click(look);
    await act(flushAsync);
    expect(popUp()!.textContent).toMatch(/Preview.*Quotation-v2\.pdf/);
    expect(looks()).toEqual([]);
    fireEvent.click(button("Look at this window"));
    await act(flushAsync);
    expect(looks()).toEqual([{ question: "", trigger: "button", closer: false, sendAnyway: false }]);
    expect(popUp()).toBeNull();
    expect(panel()!.textContent).toContain(word("look.looking", "en"));

    await tell({ type: "say_delta", suggestion_id: "s-1", text: "This is the ⟦second⟧ offer.", n: 1 });
    await tell({ type: "say_delta", suggestion_id: "s-1", text: "The app has its own price.", n: 2 });
    expect(panel()!.textContent).toContain("This is the second offer. The app has its own price.");
    await tell({ type: "screen_answer", suggestion_id: "s-1", intent: "explain", say: "This is the ⟦second⟧ offer. The app costs extra.", where: null, plan: [], code: [], scroll_down: true, looked_at: help.window });
    state = { ...help };
    expect(panel()!.textContent).toMatch(/Say this.*The app costs extra\..*There is more below/);
    expect(looks()).toHaveLength(1);

    // Closed it can be shown again. An answer that somebody asked for with the card's own button does not take its place.
    fireEvent.click(within(panel()!).getByRole("button", { name: "Close this page" }));
    expect(panel()).toBeNull();
    await tell({ type: "screen_answer", suggestion_id: "s-2", say: "Another one.", code: [] });
    fireEvent.click(button("Look at screen"));
    await act(flushAsync);
    fireEvent.click(button("Show the last answer"));
    expect(panel()!.textContent).toContain("The app costs extra.");
    expect(looks()).toHaveLength(1);

    await says({}, `${theCall()}_next`);
    expect(document.body.textContent).not.toContain("The app costs extra.");
  });

  it.each([["private", true, true], ["private", false, false], ["visible", true, false], ["may_show", true, false]] as const)("keeps the answer for a window that nobody else sees, and shows nothing of it in any other (%s, stays so: %s)", async (line, staysPrivate, isShown) => {
    respondWith("screen_help_look", () => (state = { ...help, busy: true }));
    await openWindow();
    fireEvent.click(button("Look at screen"));
    await act(flushAsync);
    fireEvent.click(button("Look at this window"));
    await act(flushAsync);
    // Others may see the window only since the look was taken: before, no press takes one.
    respond("call_facts", { ...facts, line, staysPrivate });
    await emitEvent("call:changed", null);
    await act(flushAsync);
    await tell({ type: "screen_answer", suggestion_id: "s-1", say: "Do not go under 4,500.", where: "At the top", code: [{ code: "x = 1" }], looked_at: help.window });
    const text = panel()!.textContent!;
    expect([text.includes("4,500"), text.includes("At the top"), text.includes("x = 1"), text.includes("Preview"), text.includes("Shown only in a private window")]).toEqual([isShown, isShown, isShown, isShown, !isShown]);
  });

  it("takes no look while others see this window, and one press there hides it, so that the look can be taken", async () => {
    respond("call_facts", { ...facts, shown: true, line: "visible" });
    respondWith("call_share", ({ shown }) => ({ ...facts, shown, line: shown ? "visible" : "private" }));
    respondWith("screen_help_look", () => (state = { ...help, busy: true }));
    await openWindow();
    fireEvent.click(button("Look at screen"));
    await act(flushAsync);
    fireEvent.click(button("Look at this window"));
    await act(flushAsync);
    expect(looks()).toEqual([]);
    expect(panel()).toBeNull();
    expect(reasonOf(button("Look at this window")), "the grey button says what comes first").toBe("First hide EchoLedger from screen shares.");
    fireEvent.click(button("Hide from screen shares"));
    await act(flushAsync);
    expect(callsOf("call_share")).toEqual([{ shown: false }]);
    expect(within(popUp()!).queryByRole("button", { name: "Hide from screen shares" })).toBeNull();
    fireEvent.click(button("Look at this window"));
    await act(flushAsync);
    expect(looks()).toHaveLength(1);
    expect(panel()).toBeTruthy();
  });

  it("asks before a picture that seems to show a password goes, and lets it go only with a yes", async () => {
    respondWith("screen_help_look", ({ sendAnyway }) => (state = sendAnyway ? { ...help, busy: true } : { ...help, secret_pending: true }));
    respondWith("screen_help_drop_look", () => (state = { ...help }));
    await openWindow();
    fireEvent.click(button("Look at screen"));
    await act(flushAsync);
    fireEvent.click(button("Look at this window"));
    await act(flushAsync);
    expect(within(popUp()!).getByRole("alert").textContent).toBe(word("look.secret", "en"));
    expect(panel()).toBeNull();
    fireEvent.click(button("Do not send"));
    await act(flushAsync);
    expect(callsOf("screen_help_drop_look")).toHaveLength(1);
    expect(looks()).toHaveLength(1);

    fireEvent.click(button("Look at this window"));
    await act(flushAsync);
    fireEvent.click(button("Send anyway"));
    await act(flushAsync);
    expect(looks().map(({ sendAnyway }) => sendAnyway)).toEqual([false, false, true]);
    expect(panel()).toBeTruthy();
  });

  it("lets the person pick another window: the system's own choice where it has one, and the list where that fails", async () => {
    state = { ...help, system_picker: true };
    fail("screen_help_pick_system", "no picker");
    respond("screen_help_windows", [{ id: 7, app: "Zoom", title: "Zoom Meeting", meeting: true }, { id: 9, app: "Excel", title: "Prices.xlsx", meeting: false }]);
    respondWith("screen_help_pick", ({ id }) => (state = { ...help, window: id === 9 ? { kind: "window", app: "Excel", title: "Prices.xlsx" } : null }));
    await openWindow();
    fireEvent.click(button("Look at screen"));
    await act(flushAsync);
    fireEvent.click(button("Another window"));
    await act(flushAsync);
    const list = screen.getByRole("list", { name: "Pick a window" });
    expect(within(list).getAllByRole("button").map((b) => b.textContent)).toEqual(["Zoom, the meeting windowZoom Meeting", "ExcelPrices.xlsx"]);
    fireEvent.click(within(list).getByRole("button", { name: /Excel/ }));
    await act(flushAsync);
    expect(callsOf("screen_help_pick")).toEqual([{ id: 9 }]);
    expect(popUp()!.textContent).toContain("Prices.xlsx");
    expect(looks()).toEqual([]);
  });

  describe("with others who may see this window", () => {
    const all = [{ id: 9, app: "Excel", title: "Offer for Omar.xlsx", meeting: false }, { id: 4, app: "Excel", title: "Salaries.xlsx", meeting: false }, { id: 7, app: "Mail", title: "Re: your debt", meeting: false }];
    const becomes = async (line: CallFacts["line"], staysPrivate = true) => {
      respond("call_facts", { ...facts, line, staysPrivate });
      await emitEvent("call:changed", null);
      await act(flushAsync);
    };
    const names = () => within(screen.getByRole("list", { name: "Pick a window" })).getAllByRole("button").map((b) => b.textContent);
    const theOne = () => popUp()!.querySelector(".mdt-window strong")!.textContent;
    const openList = async () => {
      respond("screen_help_windows", all);
      respondWith("screen_help_pick", ({ id }) => (state = { ...help, window: { kind: "window", app: "Excel", title: all.find((one) => one.id === id)!.title } }));
      await openWindow();
      fireEvent.click(button("Look at screen"));
      await act(flushAsync);
      fireEvent.click(button("Another window"));
      await act(flushAsync);
    };

    it("takes the titles of other windows away at once while this is open, and brings them back when it is private again", async () => {
      await openList();
      const withTitles = ["ExcelOffer for Omar.xlsx", "ExcelSalaries.xlsx", "MailRe: your debt"];
      expect(names()).toEqual(withTitles);
      await becomes("visible");
      expect(names()).toEqual(["Excel 2", "Excel 1", "Mail"]);
      expect(popUp()!.textContent).toContain(word("look.noTitles", "en"));
      await becomes("private");
      expect(names()).toEqual(withTitles);
      expect(popUp()!.textContent).not.toContain(word("look.noTitles", "en"));
      // Private now, but not for as long as the card stands there.
      await becomes("private", false);
      expect(names()).toEqual(["Excel 2", "Excel 1", "Mail"]);
    });

    it("the one that was picked keeps its number, also when this is opened again, until another one was picked elsewhere", async () => {
      respond("call_facts", { ...facts, line: "visible" });
      await openList();
      fireEvent.click(within(popUp()!).getByRole("button", { name: "Excel 2" }));
      await act(flushAsync);
      expect(callsOf("screen_help_pick")).toEqual([{ id: 9 }]);
      fireEvent.click(button("Look at screen"));
      expect(popUp()).toBeNull();
      fireEvent.click(button("Look at screen"));
      await act(flushAsync);
      expect(theOne()).toBe("Excel 2");
      expect(document.body.innerHTML).not.toContain("Offer for Omar");
      // Another one was picked with the card: a number would name the wrong window.
      state = { ...help, window: { kind: "window", app: "Excel", title: "Salaries.xlsx" } };
      await waitFor(() => expect(theOne()).toBe("Excel"), { timeout: 4000 });
    });
  });

  it("says that no answer came when the core gave the look up, and why when the server refused it", async () => {
    respondWith("screen_help_look", () => (state = { ...help, busy: true }));
    await openWindow();
    const go = async () => {
      state = { ...help };
      fireEvent.click(button("Look at screen"));
      await act(flushAsync);
      fireEvent.click(button("Look at this window"));
      await act(flushAsync);
    };
    await go();
    await tell({ type: "screen_error", code: "screen_help_limit", message: "You've used this month's screen looks.", retry: false, suggestion_id: null });
    expect(panel()!.textContent).toContain(word("look.usedUp", "en"));
    fireEvent.click(within(panel()!).getByRole("button", { name: "Close this page" }));
    await go();
    state = { ...help, notice: "Screen help didn't answer. Try again." };
    await waitFor(() => expect(panel()!.textContent).toContain(word("look.noAnswer", "en")), { timeout: 4000 });
  });

  it("covers the page in a narrow window, where it can be closed, and gives the keyboard back to the button it came from", async () => {
    vi.stubGlobal("innerWidth", 560);
    await openWindow();
    fireEvent.click(button("More"));
    fireEvent.click(button("Look at screen"));
    await act(flushAsync);
    expect(popUp()).toBeTruthy();
    const close = within(popUp()!).getByRole("button", { name: "Close this page" });
    close.focus();
    fireEvent.click(close);
    expect(popUp()).toBeNull();
    expect(document.activeElement).toBe(button("More"));
  });
});

describe("Languages", () => {
  /** What the core has now, and one change that is on its way. */
  let languages: { me: string; them: string | null; choices: string[]; heard?: boolean };
  let ends: ((how: "changed" | "refused") => void)[];
  const asked = () => callsOf("madad_languages_set");
  const box = (name: string) => screen.queryByRole("dialog", { name });
  const chosen = (group: string) => within(screen.getByRole("radiogroup", { name: group })).getAllByRole("radio").filter((b) => b.getAttribute("aria-checked") === "true").map((b) => b.textContent);
  const press = (group: string, name: string) => fireEvent.click(within(screen.getByRole("radiogroup", { name: group })).getByRole("radio", { name }));
  const end = async (how: "changed" | "refused") => {
    ends.shift()!(how);
    await act(flushAsync);
  };
  const status = () => within(box("Languages")!).getByRole("status").textContent;

  beforeEach(() => {
    languages = { me: "ar", them: "en", choices: ["ar", "ur", "en"] };
    ends = [];
    respondWith("madad_languages", () => ({ ...languages }));
    respondWith("madad_languages_set", ({ me, them }) => new Promise<void>((done, not) => ends.push((how) => {
      if (how === "refused") return not("not_opened");
      languages = { ...languages, me: me as string, them: them as string | null };
      done();
    })));
  });

  it("shows the two of this call, and another one is asked for with one press, while every line stays", async () => {
    await openWindow();
    const [, ...lines] = fastCall({ minutes: 1, facts: true });
    await act(async () => {
      for (const message of lines.slice(0, 12)) theLine()!.onmessage({ ...message, call: theCall(), seq: ++told[theCall()] });
      await new Promise((done) => setTimeout(done, 60));
    });
    const written = () => [...document.querySelectorAll(".mdw-line")].map((one) => one.textContent);
    const before = written();
    expect(before.length).toBeGreaterThan(0);

    fireEvent.click(button("Languages"));
    await act(flushAsync);
    expect(box("Languages")).toBeTruthy();
    expect([chosen("You speak and read"), chosen("James speaks")]).toEqual([["Arabic"], ["English"]]);
    expect(asked()).toEqual([]);

    press("James speaks", "Urdu");
    await act(flushAsync);
    expect(asked()).toEqual([{ call: theCall(), me: "ar", them: "ur" }]);
    expect([chosen("James speaks"), status()]).toEqual([["Urdu"], word("langs.changing", "en")]);
    await end("changed");
    expect([chosen("James speaks"), status()]).toEqual([["Urdu"], word("langs.changed", "en")]);
    expect(written()).toEqual(before);
  });

  it("goes back to the languages before and says so when the new one could not be started", async () => {
    await openWindow();
    fireEvent.click(button("Languages"));
    await act(flushAsync);
    press("James speaks", "Urdu");
    await end("refused");
    expect([chosen("James speaks"), status()]).toEqual([["English"], word("langs.failed", "en")]);
    // It can be tried again.
    press("James speaks", "Urdu");
    await end("changed");
    expect([chosen("James speaks"), status(), asked().length]).toEqual([["Urdu"], word("langs.changed", "en"), 2]);
  });

  it("makes one change at a time: what is picked meanwhile waits, and only the last of it is asked for", async () => {
    await openWindow();
    fireEvent.click(button("Languages"));
    await act(flushAsync);
    press("James speaks", "Arabic");
    press("James speaks", "Urdu");
    press("You speak and read", "English");
    await act(flushAsync);
    expect(asked()).toEqual([{ call: theCall(), me: "ar", them: "ar" }]);
    await end("changed");
    expect(asked().slice(1)).toEqual([{ call: theCall(), me: "en", them: "ur" }]);
    expect([chosen("You speak and read"), chosen("James speaks"), status()]).toEqual([["English"], ["Urdu"], word("langs.changing", "en")]);
    await end("changed");
    expect([chosen("You speak and read"), chosen("James speaks"), status()]).toEqual([["English"], ["Urdu"], word("langs.changed", "en")]);
    expect(asked()).toHaveLength(2);
  });

  /** The other side goes on in another language; the core and the call know it. */
  const goOnIn = async (them: string, heard: boolean) => {
    languages = { ...languages, them, heard };
    await says({ sides: { ...sides, me: { lang: "ar" }, them: { lang: them, name: "James" } } });
    await act(flushAsync);
  };
  const news = () => screen.queryByRole("button", { name: /^Now hearing/ });

  it("says for a moment which language they went on in by themselves, and a press on it opens the two", async () => {
    await openWindow();
    expect(news()).toBeNull();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"], shouldAdvanceTime: true });
    try {
      await goOnIn("ur", true);
      expect(news()?.textContent).toBe("Now hearing Urdu");
      expect(news()!.closest("[role=status]")).toBeTruthy();
      fireEvent.click(news()!);
      await act(flushAsync);
      expect([chosen("James speaks"), news()]).toEqual([["Urdu"], null]);
      expect(asked()).toEqual([]);
      // Our user knows better: that is no news to them.
      press("James speaks", "Arabic");
      await end("changed");
      fireEvent.keyDown(box("Languages")!, { key: "Escape" });
      await act(flushAsync);
      expect([box("Languages"), news()]).toEqual([null, null]);
      // It goes by itself.
      await goOnIn("en", true);
      expect(news()?.textContent).toBe("Now hearing English");
      await act(async () => { await vi.advanceTimersByTimeAsync(HEARD_MS - 2_000); });
      expect(news()).not.toBeNull();
      await act(async () => { await vi.advanceTimersByTimeAsync(2_000); });
      expect(news()).toBeNull();
    } finally {
      vi.useRealTimers();
    }
  });

  it("has no news of a language that was picked, nor in a window that opens after they changed", async () => {
    languages = { ...languages, them: "ur", heard: true };
    await openWindow();
    expect(news()).toBeNull();
    // The language chip on the bar: somebody said it.
    await goOnIn("ar", false);
    expect(news()).toBeNull();
    await goOnIn("ur", true);
    expect(news()).not.toBeNull();
    await goOnIn("en", false);
    expect(news()).toBeNull();
  });

  it("an answer about the call before says nothing about the next one", async () => {
    await openWindow();
    fireEvent.click(button("Languages"));
    await act(flushAsync);
    press("James speaks", "Urdu");
    await act(flushAsync);
    languages = { me: "en", them: null, choices: ["ar", "ur", "en"] };
    await says({}, `${theCall()}_next`);
    ends.shift()!("refused");
    await act(flushAsync);
    if (!box("Languages")) {
      fireEvent.click(button("Languages"));
      await act(flushAsync);
    }
    expect([chosen("You speak and read"), chosen("James speaks"), status()]).toEqual([["English"], [], word("langs.about", "en")]);
    expect(box("Languages")!.textContent).toContain(word("langs.unsaid", "en", { name: "James" }));
  });

  it("is grey while the core runs no such call, and asks for nothing", async () => {
    respond("madad_languages", null);
    await openWindow();
    const languagesButton = button("Languages");
    expect(languagesButton.getAttribute("aria-disabled")).toBe("true");
    expect(reasonOf(languagesButton)).toBe(word("langs.notNow", "en"));
    fireEvent.click(languagesButton);
    expect([box("Languages"), asked()]).toEqual([null, []]);
  });

  it("covers the page in a narrow window, where it can be closed", async () => {
    vi.stubGlobal("innerWidth", 560);
    await openWindow();
    fireEvent.click(button("More"));
    fireEvent.click(button("Languages"));
    await act(flushAsync);
    fireEvent.click(within(box("Languages")!).getByRole("button", { name: "Close this page" }));
    expect([box("Languages"), document.activeElement]).toEqual([null, button("More")]);
  });

  it.each(["ar", "ur"] as WindowLang[])("stands in the window's language, right to left (%s)", (lang) => {
    const pick = vi.fn();
    const show = (ended: "changed" | "failed" | null) => <LanguagesPopUp lang={lang} them="" languages={{ now: { me: lang, them: null, choices: ["ar", "ur", "en"] }, isChanging: false, ended, pick }} onClose={null} />;
    const { container, rerender } = render(show(null));
    expect(container.querySelector(".mdt")!.getAttribute("dir")).toBe("rtl");
    const [mine, theirs] = screen.getAllByRole("radiogroup");
    expect([mine, theirs].map((one) => one.getAttribute("aria-label"))).toEqual([word("before.youSpeak", lang), word("before.theySpeak", lang, { name: word("before.they", lang) })]);
    expect(within(theirs).getAllByRole("radio").every((one) => one.getAttribute("aria-checked") === "false")).toBe(true);
    fireEvent.click(within(theirs).getAllByRole("radio")[0]);
    expect(pick.mock.calls).toEqual([["them", "ar"]]);
    rerender(show("failed"));
    expect(screen.getByRole("status").textContent).toBe(word("langs.failed", lang));
  });
});

const nothing = () => undefined;
const lookOf = (now: HelpState, more: Partial<LookAtScreen> = {}): LookAtScreen => ({
  isOffered: true, state: now, step: stepOf(now), why: null, isBusy: false, windows: null, nth: null, seen: null, turn: nothing, choose: nothing, pick: nothing, look: async () => false, dontSend: nothing, allow: nothing,
  watch: () => nothing, ...more,
});

describe("the titles of other windows", () => {
  const TITLE = "Re: your debt";
  const picked = (app: string, kind: "window" | "meeting" = "window"): HelpState => ({ ...help, window: { kind, app, title: TITLE } });
  const windows = [
    { id: 3, app: "Mail", title: `${TITLE} (1)`, meeting: false }, { id: 2, app: "Mail", title: `${TITLE} (2)`, meeting: false }, { id: 1, app: "", title: `${TITLE} (3)`, meeting: false },
    { id: 5, app: "", title: `${TITLE} (4)`, meeting: false }, { id: 6, app: "Zoom", title: `${TITLE} (5)`, meeting: true },
  ];
  /** Every place where a window is named, or could be. */
  const places: [string, HelpState, Partial<LookAtScreen>][] = [
    ["picked", picked("Mail"), {}], ["picked, no name", picked(""), {}], ["the meeting", picked("Zoom", "meeting"), {}], ["the meeting, no name", picked("", "meeting"), {}], ["the list", picked("Mail"), { windows }],
    ["a password", { ...picked("Mail"), secret_pending: true }, {}], ["not checked", { ...picked("Mail"), secret_pending: true, unread: true }, {}],
    ...[...new Set([...Object.values(NOTICES), ...Object.values(CODES)])].flatMap((why): [string, HelpState, Partial<LookAtScreen>][] => (why ? [[why, picked("Mail"), { why }]] : [])),
  ];
  const draw = (lang: WindowLang, privacy: PrivacyKind, [, now, more]: (typeof places)[number]) =>
    render(<LookPopUp lang={lang} assistant="Madad" look={lookOf(now, more)} privacy={privacy} sign={privacy} onHide={nothing} onClose={nothing} onSent={nothing} onShow={nothing} />);
  const others = (Object.keys(PRIVACY) as PrivacyKind[]).filter((kind) => kind !== "private");

  it.each(others)("stand nowhere while others may see this window (%s), and a line says why", (privacy) => {
    expect(others).toHaveLength(7);
    for (const lang of ["en", "ar", "ur"] as const) for (const place of places) {
      const { container, unmount } = draw(lang, privacy, place);
      // Also not in a label or a tooltip.
      expect(container.innerHTML, `${place[0]} ${lang}`).not.toContain(TITLE);
      expect(container.textContent!.includes(word("look.noTitles", lang)), `${place[0]} ${lang}`).toBe(!place[1].secret_pending);
      unmount();
    }
    // Two windows of one app are still two.
    const { container } = draw("en", privacy, places[4]);
    expect([...container.querySelectorAll("li")].map((one) => one.textContent)).toEqual(["Mail 2", "Mail 1", "A window 1", "A window 2", "Zoom, the meeting window"]);
  });

  it("stand there while only our user sees it, and nothing says that they do not", () => {
    for (const place of places.slice(0, 5)) {
      const { container, unmount } = draw("en", "private", place);
      expect(container.textContent, place[0]).toContain(TITLE);
      expect(container.textContent, place[0]).not.toContain(word("look.noTitles", "en"));
      unmount();
    }
    const { container } = draw("en", "private", places[4]);
    expect([...container.querySelectorAll("li")].map((one) => one.textContent)).toEqual([`Mail${TITLE} (1)`, `Mail${TITLE} (2)`, `${TITLE} (3)`, `${TITLE} (4)`, `Zoom, the meeting window${TITLE} (5)`]);
  });
});

describe("a look whose answer could not be shown here", () => {
  const ready: HelpState = { ...help, window: { kind: "window", app: "Mail", title: "Inbox" }, looks_left: 2 };
  const draw = (lang: WindowLang, privacy: PrivacyKind, now: HelpState, more: Partial<LookAtScreen> = {}, sign = privacy, onHide = nothing) =>
    render(<LookPopUp lang={lang} assistant="Madad" look={lookOf(now, more)} privacy={privacy} sign={sign} onHide={onHide} onClose={nothing} onSent={nothing} onShow={nothing} />);
  /** Every button that sends the picture. */
  const sends: [string, HelpState, WordKey][] = [
    ["ready", ready, "look.go"], ["a password", { ...ready, secret_pending: true }, "look.sendAnyway"], ["not checked", { ...ready, secret_pending: true, unread: true }, "look.sendAnyway"],
  ];

  it("is not taken: the button that sends the picture is off, and why stands over it", () => {
    for (const privacy of (Object.keys(PRIVACY) as PrivacyKind[])) for (const lang of ["en", "ar", "ur"] as const) for (const [name, now, button] of sends) {
      const look = vi.fn(async () => true);
      const { container, unmount } = draw(lang, privacy, now, { look });
      const isMine = privacy === "private";
      const says = word(PRIVACY[privacy].about, lang);
      const send = screen.getByRole("button", { name: word(button, lang) });
      const line = [...container.querySelectorAll("p")].find((p) => p.textContent === says);
      expect(Boolean(line), `${privacy} ${lang} ${name}`).toBe(!isMine);
      if (line) expect(line.compareDocumentPosition(send) & Node.DOCUMENT_POSITION_FOLLOWING, "it stands before the button").toBeTruthy();
      // Where one press takes it away, the grey button names that press.
      expect(reasonOf(send), `${privacy} ${lang} ${name}`).toBe(isMine ? undefined : word(privacy === "visible" ? "look.hideFirst" : "side.privateOnly", lang));
      fireEvent.click(send);
      expect(look, `${privacy} ${lang} ${name}`).toHaveBeenCalledTimes(isMine ? 1 : 0);
      unmount();
    }
  });

  it("says so also where the sign says private, but the next call could show this window", () => {
    const look = vi.fn(async () => true);
    const { container } = draw("en", "not_checked", ready, { look }, "private");
    expect([...container.querySelectorAll("p")].map((p) => p.textContent)).toContain(word("side.privateOnly", "en"));
    expect(container.textContent).not.toContain(word(PRIVACY.not_checked.about, "en"));
    fireEvent.click(screen.getByRole("button", { name: word("look.go", "en") }));
    expect(look).not.toHaveBeenCalled();
  });

  it("says where the computer is checked, over the button that waits for it, and only where the sign says that nothing was checked", () => {
    const place = "EchoLedger › Settings › Screen-share privacy › Check screen-share privacy";
    const signs: [PrivacyKind, PrivacyKind][] = [["not_checked", "private"], ...(Object.keys(PRIVACY) as PrivacyKind[]).map((kind): [PrivacyKind, PrivacyKind] => [kind, kind])];
    for (const [privacy, sign] of signs) for (const lang of ["en", "ar", "ur"] as const) for (const [name, now, button] of sends) {
      const { container, unmount } = draw(lang, privacy, now, {}, sign);
      const where = [...container.querySelectorAll("p")].filter((p) => p.textContent!.includes(place));
      expect(where, `${privacy} ${sign} ${lang} ${name}`).toHaveLength(sign === "not_checked" ? 1 : 0);
      if (where[0]) expect(where[0].compareDocumentPosition(screen.getByRole("button", { name: word(button, lang) })) & Node.DOCUMENT_POSITION_FOLLOWING, "it stands before the button").toBeTruthy();
      unmount();
    }
  });

  it("can be taken after one press that hides the window, where the window is only not hidden", () => {
    for (const privacy of (Object.keys(PRIVACY) as PrivacyKind[])) for (const lang of ["en", "ar", "ur"] as const) for (const [name, now] of sends) {
      const onHide = vi.fn();
      const { unmount } = draw(lang, privacy, now, {}, privacy, onHide);
      const hide = screen.queryByRole("button", { name: word("phone.hideWindow", lang) });
      expect(Boolean(hide), `${privacy} ${lang} ${name}`).toBe(privacy === "visible");
      if (hide) fireEvent.click(hide);
      expect(onHide).toHaveBeenCalledTimes(hide ? 1 : 0);
      unmount();
    }
  });

  it("stands low while others may see this window: what a press sends is said only when a press can send it, and both buttons stand in one row", () => {
    for (const privacy of (Object.keys(PRIVACY) as PrivacyKind[])) for (const lang of ["en", "ar", "ur"] as const) {
      const { container, unmount } = draw(lang, privacy, ready);
      const isMine = privacy === "private";
      expect(container.textContent!.includes(word("look.about", lang, { assistant: "Madad" })), `${privacy} ${lang}`).toBe(isMine);
      // The rule is on the grey button and in the line about the titles: no third row says it.
      expect([...container.querySelectorAll("p")].map((p) => p.textContent), `${privacy} ${lang}`).not.toContain(word("side.privateOnly", lang));
      const row = screen.getByRole("button", { name: word("look.go", lang) }).closest(".mdt-two");
      expect(row === null ? null : [...row.querySelectorAll("button")].map((b) => b.textContent), `${privacy} ${lang}`).toEqual(privacy === "visible" ? [word("phone.hideWindow", lang), word("look.go", lang)] : null);
      unmount();
    }
  });

  it("never puts the button that sends a look where the one stood that hides the window: a second press there meets nothing", () => {
    for (const lang of ["en", "ar", "ur"] as const) {
      const look = vi.fn(async () => true);
      const at = (privacy: PrivacyKind) => <LookPopUp lang={lang} assistant="Madad" look={lookOf(ready, { look })} privacy={privacy} sign={privacy} onHide={nothing} onClose={nothing} onSent={nothing} onShow={nothing} />;
      const { rerender, unmount } = render(at("visible"));
      const row = screen.getByRole("button", { name: word("phone.hideWindow", lang) }).closest(".mdt-two")!;
      expect(row.children[0].textContent).toBe(word("phone.hideWindow", lang));
      rerender(at("private"));
      expect([...row.children].map((half) => half.textContent)).toEqual(["", word("look.go", lang)]);
      expect(row.isConnected).toBe(true);
      fireEvent.click(row.children[0]);
      expect(look).not.toHaveBeenCalled();
      fireEvent.click(screen.getByRole("button", { name: word("look.go", lang) }));
      expect(look).toHaveBeenCalledTimes(1);
      unmount();
    }
  });

  it("goes to nobody by a second press on what hides the window: the answers about a password keep their place when that goes", () => {
    for (const unread of [false, true]) {
      const { container, unmount } = draw("en", "visible", { ...ready, secret_pending: true, unread });
      const hide = screen.getByRole("button", { name: word("phone.hideWindow", "en") });
      // It hangs over the bar, so whatever stands above the last row can go without moving it.
      expect(hide.compareDocumentPosition(container.querySelector(".mdt-two")!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      expect(container.querySelector(".mdt")!.lastElementChild!.textContent).toBe(word("look.show", "en"));
      unmount();
    }
  });

  it("is not spoken of where no press can send a picture", () => {
    const others: [HelpState, Partial<LookAtScreen>][] = [[{ ...ready, looks_left: 0 }, {}], [{ ...ready, on: false }, {}], [{ ...ready, window: null }, {}], [ready, { windows: [] }], [ready, { windows: "coming" }]];
    for (const [now, more] of others) {
      const { container, unmount } = draw("en", "visible", now, more);
      expect(container.textContent).not.toContain(word(PRIVACY.visible.about, "en"));
      expect(screen.queryByRole("button", { name: word("phone.hideWindow", "en") })).toBeNull();
      unmount();
    }
  });
});

describe("the question about a password", () => {
  it("offers the safe answer first and as the strong button, and the picture goes only by the other one", () => {
    for (const lang of ["en", "ar", "ur"] as const) for (const unread of [false, true]) {
      const { container, unmount } = render(<LookPopUp lang={lang} assistant="Madad" look={lookOf({ ...help, secret_pending: true, unread })} privacy="private" sign="private" onHide={nothing} onClose={nothing} onSent={nothing} onShow={null} />);
      const both = [...container.querySelectorAll(".mdt-two button")];
      expect(both.map((b) => b.textContent)).toEqual([word("look.dontSend", lang), word("look.sendAnyway", lang)]);
      expect(both.map((b) => b.classList.contains("mdp-act--main"))).toEqual([true, false]);
      unmount();
    }
  });
});

describe("what stands in the way of a look", () => {
  const steps: [Partial<HelpState>, WordKey][] = [
    [{ session_id: null }, "look.noAssistant"], [{ supported: false }, "look.unavailable"], [{ on: false }, "look.off"], [{ permission: false }, "look.noPermission"],
    [{ supported: null }, "look.connecting"], [{ looks_left: 0 }, "look.usedUp"], [{ secret_pending: true }, "look.secret"], [{ secret_pending: true, unread: true }, "look.unchecked"],
  ];
  it.each(["en", "ar", "ur"] as WindowLang[])("is said in the window's language, and then no press can look (%s)", (lang) => {
    const assistant = word("brand.assistant", lang);
    for (const [change, says] of steps) {
      const now = { ...help, ...change };
      const { container, unmount } = render(<LookPopUp lang={lang} assistant={assistant} look={lookOf(now)} privacy="private" sign="private" onHide={nothing} onClose={null} onSent={nothing} onShow={null} />);
      expect(container.textContent, says).toContain(word(says, lang, { assistant }));
      expect(screen.queryByRole("button", { name: word("look.go", lang) }), says).toBeNull();
      expect(container.querySelector(".mdt")!.getAttribute("dir"), lang).toBe(lang === "en" ? "ltr" : "rtl");
      unmount();
    }
  });

  it("has words for every sentence of the core and every reason of the server", () => {
    const rust = (file: string) => readFileSync(join(ROOT, "desktop/src-tauri/src", file), "utf8").split("#[cfg(test)]")[0];
    const constants = (text: string) => [...text.matchAll(/^pub const \w+: &str = "([^"]*[ ][^"]*)";/gm)].map((m) => m[1]);
    const sentences = [...constants(rust("assist/screen_help.rs")), ...constants(rust("screens/platform/mod.rs")).filter((s) => s.includes("screen help") || s.startsWith("Screen help"))];
    expect(sentences.length).toBeGreaterThan(20);
    expect(sentences.filter((s) => !(s in NOTICES))).toEqual([]);
    expect(rust("screens/mod.rs")).toContain('"Allow screen capture for EchoLedger in System Settings."');
    // The new name of the same feature (words::named).
    for (const s of Object.keys(NOTICES).filter((s) => s.startsWith("Live Assist"))) expect(NOTICES[s.replace("Live Assist", "Call Assistant")], s).toBe(NOTICES[s]);
    const errors = rust("assist/card.rs").split("pub fn screen_error_sentence")[1].split("\n}\n")[0];
    const codes = [...errors.matchAll(/^\s+((?:"\w+"(?: \| )?)+)(?: if retry)? =>/gm)].flatMap((m) => [...m[1].matchAll(/"(\w+)"/g)].map((c) => c[1]));
    expect(codes.length).toBeGreaterThan(12);
    // These are about a question, files or a deeper answer, and this window asks for none of them.
    const others = ["frame_skipped", "nothing_to_answer", "deeper_used_up", "deeper_unavailable_in_grace", "deeper_locked", "folder_locked", "project_too_large"];
    expect(codes.filter((code) => !(code in CODES) && !others.includes(code))).toEqual([]);
  });
});

describe("the answer to a look", () => {
  const looking: NonNullable<ReturnType<typeof hear>> = { id: null, stands: "looking", window: null, say: "", where: null, code: [], goesOn: false, isCut: false, why: null };

  it("is the first that begins after the press, begins anew when it is told to, and takes nothing that another look asked for", () => {
    let now = hear({ ...looking }, { type: "say_delta", suggestion_id: "a", text: "One." })!;
    expect(hear(now, { type: "say_delta", suggestion_id: "b", text: "Other." })).toBe(now);
    expect(hear(now, { type: "screen_error", code: "model_declined", suggestion_id: "b" })).toBe(now);
    now = hear(now, { type: "say_delta", suggestion_id: "a", text: "Two.", reset: true })!;
    expect(now.say).toBe("Two.");
    expect(hear(now, { type: "screen_answer", suggestion_id: "c", say: "x", rewrite_of: "a" })).toBe(now);
    const done = hear(now, { type: "screen_answer", suggestion_id: "a", say: "Three.", code: [{ code: "a = 1", note: "here" }, {}], truncated: true })!;
    expect(done).toMatchObject({ stands: "answered", say: "Three.", code: [{ text: "a = 1", note: "here" }], isCut: true });
    expect(hear(done, { type: "screen_answer", suggestion_id: "a", say: "Four." })).toBe(done);
    expect(hear(null, { type: "screen_answer", suggestion_id: "a", say: "x" })).toBeNull();
  });

  it("tells a busy moment from time that is used up, and a code nobody knows from both", () => {
    const why = (code: string, retry: boolean) => hear({ ...looking }, { type: "screen_error", code, retry, suggestion_id: null })!.why;
    expect([why("budget_exhausted", true), why("budget_exhausted", false), why("something_new", false)]).toEqual(["look.later", "look.timeUsedUp", "look.noAnswer"]);
    // While the AI answers nothing for now, another try would not help, so nobody is told to try again.
    expect([why("turned_off", false), why("turned_off", true)]).toEqual(["look.paused", "look.paused"]);
  });
});
