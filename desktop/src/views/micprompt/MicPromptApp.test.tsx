// The "Record?" prompt's own window (CA-A6, its second look): what it says and offers, its keys, its hold and its time.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import MicPromptApp from "./MicPromptApp";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondAll, respondWith, setWindowLabel } from "../../test/tauri";
import { makeAskPayload } from "../../test/fixtures";
import { resetLanguageForTests } from "../../i18n";
import { KEPT_LANGUAGE_KEY } from "../../i18n/language";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
vi.mock("@tauri-apps/api/webviewWindow", async () => (await import("../../test/tauri")).windowModule);

class NoopResizeObserver {
  observe() {}
  unobserve() {}
  disconnect() {}
}

const button = (name: string | RegExp) => screen.getByRole("button", { name });

function setup() {
  resetTauriMock();
  setWindowLabel("mic-prompt");
  vi.stubGlobal("ResizeObserver", NoopResizeObserver);
  respondAll({ overlay_set_hit_regions: undefined, ask_answer: undefined, ask_hold: undefined });
}

async function renderPrompt() {
  const view = render(<MicPromptApp />);
  await flushAsync();
  return view;
}

describe("the Record? prompt's own window (CA-A6)", () => {
  beforeEach(setup);
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  const v2 = (o: Parameters<typeof makeAskPayload>[0] = {}) => makeAskPayload({ v2: true, assist: true, seconds: 12, ...o });
  const prompt = () => screen.queryByTestId("mic-chip");
  const title = () => screen.getByTestId("mic-chip-title");
  const second = () => screen.queryByTestId("mic-chip-second");
  const more = () => button("More choices");
  const buttons = () => within(prompt()!.querySelector(".el-mic-chip__actions") as HTMLElement).getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent);
  const items = () => within(screen.getByRole("menu")).getAllByRole("menuitem").map((m) => m.textContent);

  it("Meet in Chrome: the product's name and mark, the browser under it, Record first", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ name: "com.google.Chrome", site: "meet.google.com", product: "Google Meet", mark: "google_meet" }));
    expect(title()).toHaveTextContent("Google Meet is using your microphone");
    expect(second()).toHaveTextContent("in Google Chrome · Record this call?");
    expect(prompt()).not.toHaveTextContent("com.google.Chrome");
    expect(prompt()?.querySelector("[data-icon=mark] .source-logo")).not.toBeNull();
    expect(buttons()).toEqual(["Record", "Record + Assistant", "Not now", "More choices"]);
    expect(button("Record")).toHaveClass("el-button--primary");
    fireEvent.click(more());
    expect(items()).toEqual(["Always record meet.google.com", "Never for meet.google.com", "Settings…"]);
  });

  it("an unknown site: its host and a globe", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ site: "rooms.example.org" }));
    expect(title()).toHaveTextContent("rooms.example.org is using your microphone");
    expect(prompt()?.querySelector("[data-icon=site]")).not.toBeNull();
  });

  it("an AI chat or voice site puts Never for it first", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ site: "claude.ai", ai: true }));
    expect(title()).toHaveTextContent("claude.ai is using your microphone");
    expect(buttons()).toEqual(["Never for claude.ai", "Record", "Not now", "More choices"]);
    expect(button("Never for claude.ai")).toHaveClass("el-button--primary");
    fireEvent.click(more());
    expect(items()).toEqual(["Record + Assistant", "Always record claude.ai", "Settings…"]);
  });

  it("a site that can't be told (two windows, or Automation not allowed): a website in the browser, no rule", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ name: "msedge.exe", app: "Microsoft Edge", site: null, canRule: false }));
    expect(title()).toHaveTextContent("A website in Microsoft Edge is using your microphone");
    expect(second()).toHaveTextContent("Record this call?");
    fireEvent.click(more());
    expect(items()).toEqual(["Settings…"]);
  });

  it("an app by its name, its rules by its name", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ name: "net.whatsapp.WhatsApp", app: "WhatsApp", browser: false, site: null, mark: "whatsapp" }));
    expect(title()).toHaveTextContent("WhatsApp is using your microphone");
    expect(prompt()).not.toHaveTextContent("net.whatsapp");
    fireEvent.click(more());
    expect(items()).toEqual(["Always record WhatsApp", "Never for WhatsApp", "Settings…"]);
  });

  it("a prep that is ready: Start with Assistant is the main button", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ site: "meet.google.com", product: "Google Meet", prep: { id: "p9", title: "Kestrel Foods call" } }));
    expect(second()).toHaveTextContent("Your prep “Kestrel Foods call” is ready.");
    expect(buttons()).toEqual(["Start with Assistant", "Record", "Not now", "More choices"]);
    fireEvent.click(button("Start with Assistant"));
    await waitFor(() => expect(callsOf("ask_answer")).toEqual([{ id: "ask-1", answer: "assist" }]));
  });

  it("without the Assistant: no Record + Assistant", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ assist: false, prep: { id: "p9", title: "Kestrel Foods call" } }));
    expect(buttons()).toEqual(["Record", "Not now", "More choices"]);
  });

  it.each([
    ["Record", "record"],
    ["Record + Assistant", "record_assist"],
    ["Not now", "ignore"],
  ])("%s answers %s and closes it", async (name, answer) => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ id: "ask-7" }));
    fireEvent.click(button(name));
    await waitFor(() => expect(callsOf("ask_answer")).toEqual([{ id: "ask-7", answer }]));
    await flushAsync();
    expect(prompt()).not.toBeInTheDocument();
  });

  it.each([
    ["Always record call.example.test", "always_record"],
    ["Never for call.example.test", "never"],
    ["Settings…", "settings"],
  ])("the menu's %s answers %s", async (name, answer) => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ id: "ask-8" }));
    fireEvent.click(more());
    fireEvent.click(within(screen.getByRole("menu")).getByRole("menuitem", { name }));
    await waitFor(() => expect(callsOf("ask_answer")).toEqual([{ id: "ask-8", answer }]));
  });

  it("Enter is the main button; Esc closes the menu, then answers Not now", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ id: "ask-k", site: "claude.ai", ai: true }));
    fireEvent.click(more());
    expect(more()).toHaveAttribute("aria-expanded", "true");
    fireEvent.keyDown(window, { key: "Escape" });
    expect(screen.queryByRole("menu")).toBeNull();
    expect(callsOf("ask_answer")).toHaveLength(0);
    fireEvent.keyDown(window, { key: "Enter" });
    await waitFor(() => expect(callsOf("ask_answer")).toEqual([{ id: "ask-k", answer: "never" }]));
    await emitEvent("ask:show", v2({ id: "ask-e" }));
    fireEvent.keyDown(window, { key: "Escape" });
    await waitFor(() => expect(callsOf("ask_answer")).toContainEqual({ id: "ask-e", answer: "ignore" }));
  });

  it("the system's Enter and Esc, read while the pointer is over it", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ id: "ask-s" }));
    await emitEvent("window:enter", null);
    await waitFor(() => expect(callsOf("ask_answer")).toEqual([{ id: "ask-s", answer: "record" }]));
  });

  it("keeps itself and shows the message when the answer fails", async () => {
    // The core is a stand-in here: that it leaves the prompt up until the start was tried, and opens the main window with the
    // same reason, is not proven here but by its own tests (src-tauri: detect/outcome.rs, detect/mod.rs, refusal.rs).
    fail("ask_answer", "Not paired");
    await renderPrompt();
    await emitEvent("ask:show", v2());
    fireEvent.click(button("Record"));
    expect(await screen.findByRole("alert")).toHaveTextContent("Not paired");
    expect(prompt()).toBeInTheDocument();
  });

  it.each([
    ["Record", "Record"],
    ["Record + Assistant", "Record + Assistant"],
    ["Always record call.example.test", "Record"],
  ])("%s says Starting… while the start is tried, takes nothing twice, and stays with the reason and its whole time", async (name, on) => {
    let refuse: (why: string) => void = () => undefined;
    respondWith("ask_answer", () => new Promise((_, reject) => { refuse = reject; }));
    await renderPrompt();
    await emitEvent("ask:show", v2({ id: "ask-r" }));
    const line = () => prompt()!.querySelector(".el-mic-chip__line > span");
    const first = line();
    const label = buttons();
    if (!label.includes(name)) fireEvent.click(more());
    fireEvent.click(screen.getByRole(label.includes(name) ? "button" : "menuitem", { name }));
    expect(buttons()).toEqual(label.map((b) => (b === on ? "Starting…" : b)));
    expect(button("Starting…")).toHaveAttribute("aria-busy", "true");
    expect(prompt()).toHaveClass("el-mic-chip--held");
    fireEvent.click(button("Starting…"));
    fireEvent.click(button("Not now"));
    expect(callsOf("ask_answer")).toHaveLength(1);
    await act(async () => { refuse("Not recorded: your storage is full. Free up space to record calls again."); await flushAsync(); });
    expect(screen.getByRole("alert")).toHaveTextContent("Not recorded: your storage is full. Free up space to record calls again.");
    expect(buttons()).toEqual(label);
    expect(prompt()).not.toHaveClass("el-mic-chip--held");
    expect(line()).not.toBe(first);
    // Pressed again, it asks again; once the call records the core takes the prompt away.
    fireEvent.click(button("Record"));
    expect(screen.queryByRole("alert")).toBeNull();
    expect(callsOf("ask_answer")).toHaveLength(2);
    await emitEvent("ask:hide", "ask-r");
    expect(prompt()).not.toBeInTheDocument();
  });

  it("the reason is in the window's language", async () => {
    fail("ask_answer", "This computer is not signed in to an EchoLedger server yet.");
    const ur = JSON.parse(readFileSync(join(__dirname, "../../i18n/ur.json"), "utf8")) as Record<string, string>;
    resetLanguageForTests(ur);
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    try {
      await renderPrompt();
      await emitEvent("ask:show", v2());
      // The prompt's Record has words of its own.
      fireEvent.click(await screen.findByRole("button", { name: ur["chip_context.record"] }));
      expect(await screen.findByRole("alert")).toHaveTextContent("یہ کمپیوٹر ابھی کسی EchoLedger سرور میں سائن اِن نہیں ہے۔");
    } finally {
      localStorage.removeItem(KEPT_LANGUAGE_KEY);
      resetLanguageForTests();
    }
  });

  it("its time is the core's: it never goes by itself, even held by the Automation dialog past 12 s and then refused", async () => {
    await renderPrompt();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "Date"] });
    await emitEvent("ask:show", v2({ id: "ask-d" }));
    await emitEvent("ask:held", { id: "ask-d", held: true });
    expect(prompt()).toHaveClass("el-mic-chip--held");
    await act(async () => {
      await vi.advanceTimersByTimeAsync(20_000);
    });
    await emitEvent("ask:held", { id: "ask-d", held: false });
    await act(async () => {
      await vi.advanceTimersByTimeAsync(5_000);
    });
    expect(prompt()).toBeInTheDocument();
    expect(prompt()).not.toHaveClass("el-mic-chip--held");
    expect(callsOf("ask_answer")).toHaveLength(0);
    // The core says it went (its 12 s, counted as Not now): only then.
    await emitEvent("ask:hide", "ask-d");
    expect(prompt()).not.toBeInTheDocument();
  });

  it("the end of a prompt another has replaced leaves the new one alone, and what held the old one doesn't hold it", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ id: "ask-first", site: "meet.google.com", product: "Google Meet" }));
    await emitEvent("ask:held", { id: "ask-first", held: true });
    // A second app takes the microphone: its prompt takes the first one's place.
    await emitEvent("ask:show", v2({ id: "ask-second", name: "net.whatsapp.WhatsApp", app: "WhatsApp", browser: false, site: null }));
    expect(title()).toHaveTextContent("WhatsApp is using your microphone");
    expect(prompt()).not.toHaveClass("el-mic-chip--held");
    // The first one's 12 s are over, and its hold with it.
    await emitEvent("ask:held", { id: "ask-first", held: true });
    await emitEvent("ask:hide", "ask-first");
    expect(title()).toHaveTextContent("WhatsApp is using your microphone");
    expect(prompt()).not.toHaveClass("el-mic-chip--held");
    // Its own hold and its own end count.
    await emitEvent("ask:held", { id: "ask-second", held: true });
    expect(prompt()).toHaveClass("el-mic-chip--held");
    await emitEvent("ask:hide", "ask-second");
    expect(prompt()).not.toBeInTheDocument();
  });

  it("the pointer is the core's to hold; its menu is told to the core", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ id: "ask-m" }));
    await emitEvent("ask:held", { id: "ask-m", held: true });
    expect(callsOf("ask_hold")).toEqual([]);
    fireEvent.click(more());
    expect(callsOf("ask_hold")).toEqual([{ id: "ask-m", over: true }]);
    fireEvent.click(more());
    expect(callsOf("ask_hold")).toEqual([{ id: "ask-m", over: true }, { id: "ask-m", over: false }]);
  });

  it("a test or exam page: recording only, never the Assistant, even with a prep ready", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ site: "hackerrank.com", assessment: true, prep: { id: "p9", title: "Kestrel Foods call" } }));
    expect(title()).toHaveTextContent("hackerrank.com is using your microphone");
    expect(buttons()).toEqual(["Record", "Not now", "More choices"]);
    fireEvent.click(more());
    expect(items()).toEqual(["Always record hackerrank.com", "Never for hackerrank.com", "Settings…"]);
  });

  it("after Never for a site: its line with Undo, until the core takes it away; Undo puts it back", async () => {
    respond("ask_undo", undefined);
    await renderPrompt();
    await emitEvent("ask:show", v2({ id: "ask-n", site: "claude.ai", ai: true }));
    fireEvent.click(button("Never for claude.ai"));
    const line = await screen.findByTestId("mic-chip-never");
    expect(line).toHaveTextContent("claude.ai won't be asked about again.");
    expect(prompt()).toBeNull();
    fireEvent.click(within(line).getByRole("button", { name: "Undo" }));
    await waitFor(() => expect(callsOf("ask_undo")).toEqual([{ id: "ask-n" }]));
    // The core brings the prompt back for that call, its time from the start.
    await emitEvent("ask:show", v2({ id: "ask-n2", site: "claude.ai", ai: true }));
    expect(screen.queryByTestId("mic-chip-never")).toBeNull();
    expect(title()).toHaveTextContent("claude.ai is using your microphone");
    expect(buttons()[0]).toBe("Never for claude.ai");
    // Without Undo, the core's ask:hide takes the line away.
    await emitEvent("ask:show", v2({ id: "ask-o", name: "net.whatsapp.WhatsApp", app: "WhatsApp", browser: false, site: null }));
    fireEvent.click(more());
    fireEvent.click(within(screen.getByRole("menu")).getByRole("menuitem", { name: "Never for WhatsApp" }));
    expect(await screen.findByTestId("mic-chip-never")).toHaveTextContent("WhatsApp won't be asked about again.");
    await emitEvent("ask:hide", "ask-o");
    expect(screen.queryByTestId("mic-chip-never")).toBeNull();
  });

  it("Never for … not saved: it says so, without Undo, until the core takes it away", async () => {
    fail("ask_answer", "Couldn't write the settings file.");
    await renderPrompt();
    await emitEvent("ask:show", v2({ id: "ask-x", site: "claude.ai", ai: true }));
    fireEvent.click(button("Never for claude.ai"));
    const line = await screen.findByTestId("mic-chip-never");
    expect(line).toHaveTextContent("Couldn't save that. claude.ai may be asked about again.");
    expect(within(line).queryByRole("button", { name: "Undo" })).toBeNull();
    await emitEvent("ask:hide", "ask-x");
    expect(screen.queryByTestId("mic-chip-never")).toBeNull();
  });

  it("the keyboard's focus in it holds its time, as the pointer does", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ id: "ask-f" }));
    act(() => button("Not now").focus());
    expect(prompt()).toHaveClass("el-mic-chip--held");
    expect(callsOf("ask_hold")).toEqual([{ id: "ask-f", over: true }]);
    act(() => button("Not now").blur());
    expect(prompt()).not.toHaveClass("el-mic-chip--held");
    expect(callsOf("ask_hold")).toEqual([{ id: "ask-f", over: true }, { id: "ask-f", over: false }]);
  });

  it("a focus while its window hasn't the keyboard (it never takes it) doesn't hold it", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ id: "ask-g" }));
    const noKeyboard = vi.spyOn(document, "hasFocus").mockReturnValue(false);
    fireEvent.focus(button("Not now"));
    expect(prompt()).not.toHaveClass("el-mic-chip--held");
    // Its menu's first item takes the focus as it opens: the menu holds it, the focus doesn't once it closes.
    fireEvent.click(more());
    expect(callsOf("ask_hold")).toEqual([{ id: "ask-g", over: true }]);
    fireEvent.click(more());
    expect(prompt()).not.toHaveClass("el-mic-chip--held");
    expect(callsOf("ask_hold")).toEqual([{ id: "ask-g", over: true }, { id: "ask-g", over: false }]);
    noKeyboard.mockRestore();
  });

  it("names it again in place when the core learns its site (the Automation permission given)", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ id: "ask-a", site: null, canRule: false }));
    expect(title()).toHaveTextContent("A website in Google Chrome");
    await emitEvent("ask:show", v2({ id: "ask-a", site: "meet.google.com", product: "Google Meet", mark: "google_meet" }));
    expect(title()).toHaveTextContent("Google Meet is using your microphone");
  });
});

describe("the Record? prompt speaks the main window's language", () => {
  const UR = JSON.parse(readFileSync(join(__dirname, "../../i18n/ur.json"), "utf8")) as Record<string, string>;
  beforeEach(() => {
    setup();
    resetLanguageForTests(UR);
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
  });
  afterEach(() => {
    localStorage.clear();
    resetLanguageForTests();
    vi.unstubAllGlobals();
  });

  it("in Urdu, right to left, right to left: its words, its buttons and its menu", async () => {
    await renderPrompt();
    respond("ask_hold", undefined);
    await emitEvent("ask:show", makeAskPayload({ v2: true, assist: true, app: "Google Chrome", site: "meet.google.com", product: "Google Meet", seconds: 12 }));
    const chipEl = await screen.findByTestId("mic-chip");
    expect(document.documentElement).toHaveAttribute("dir", "rtl");
    expect(chipEl).not.toHaveAttribute("lang", "en");
    expect(screen.getByTestId("mic-chip-title")).toHaveTextContent("Google Meet");
    expect(screen.getByTestId("mic-chip-title")).toHaveTextContent("آپ کا مائیکروفون استعمال کر رہی ہے");
    expect(screen.getByTestId("mic-chip-second")!.textContent!.replace(/[\u2066-\u2069]/g, "")).toBe("Google Chrome میں · یہ کال ریکارڈ کریں؟");
    expect(within(chipEl).getByRole("button", { name: "ریکارڈ کریں" })).toHaveClass("el-button--primary");
    expect(within(chipEl).getByRole("button", { name: "ریکارڈ + اسسٹنٹ" })).toBeInTheDocument();
    expect(within(chipEl).getByRole("button", { name: "ابھی نہیں" })).toBeInTheDocument();
    fireEvent.click(within(chipEl).getByRole("button", { name: "مزید اختیارات" }));
    const menuEl = screen.getByRole("menu");
    expect(within(menuEl).getByRole("menuitem", { name: /ہمیشہ ریکارڈ کریں/ })).toHaveTextContent("meet.google.com");
    expect(within(menuEl).getByRole("menuitem", { name: /کے لیے کبھی نہیں/ })).toHaveTextContent("meet.google.com");
    expect(within(menuEl).getByRole("menuitem", { name: "ترتیبات…" })).toBeInTheDocument();
    await emitEvent("ask:show", makeAskPayload({ id: "ask-tab", v2: true, app: "Google Chrome", site: null, canRule: false }));
    expect(screen.getByTestId("mic-chip-title").textContent!.replace(/[\u2066-\u2069]/g, "")).toBe("Google Chrome میں ایک ویب سائٹ آپ کا مائیکروفون استعمال کر رہی ہے");
  });

});
