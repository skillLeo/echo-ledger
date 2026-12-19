// The "Record?" prompt's own window (CA-A6, its second look): what it says and offers, its keys, its hold and its time.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import MicPromptApp from "./MicPromptApp";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondAll, setWindowLabel } from "../../test/tauri";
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
    await emitEvent("ask:show", v2({ site: "meet.google.com", product: "Google Meet", prep: { id: "p9", title: "Mehran Foods call" } }));
    expect(second()).toHaveTextContent("Your prep “Mehran Foods call” is ready.");
    expect(buttons()).toEqual(["Start with Assistant", "Record", "Not now", "More choices"]);
    fireEvent.click(button("Start with Assistant"));
    await waitFor(() => expect(callsOf("ask_answer")).toEqual([{ id: "ask-1", answer: "assist" }]));
  });

  it("without the Assistant: no Record + Assistant", async () => {
    await renderPrompt();
    await emitEvent("ask:show", v2({ assist: false, prep: { id: "p9", title: "Mehran Foods call" } }));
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
    fail("ask_answer", "Not paired");
    await renderPrompt();
    await emitEvent("ask:show", v2());
    fireEvent.click(button("Record"));
    expect(await screen.findByRole("alert")).toHaveTextContent("Not paired");
    expect(prompt()).toBeInTheDocument();
  });

  it("goes after 12 s, but not while the pointer is over it or its menu is open", async () => {
    respond("ask_hold", undefined);
    await renderPrompt();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "Date"] });
    await emitEvent("ask:show", v2({ id: "ask-h" }));
    await act(async () => {
      await vi.advanceTimersByTimeAsync(9_000);
    });
    await emitEvent("ask:pointer", true);
    // The pointer is the core's to hold: the page tells it nothing.
    expect(callsOf("ask_hold")).toEqual([]);
    await act(async () => {
      await vi.advanceTimersByTimeAsync(30_000);
    });
    expect(prompt()).toHaveClass("el-mic-chip--held");
    await emitEvent("ask:pointer", false);
    await act(async () => {
      await vi.advanceTimersByTimeAsync(2_900);
    });
    expect(prompt()).toBeInTheDocument();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(200);
    });
    expect(prompt()).not.toBeInTheDocument();
    expect(callsOf("ask_answer")).toHaveLength(0);
  });

  it("stays while its menu is open, even with the pointer gone", async () => {
    respond("ask_hold", undefined);
    await renderPrompt();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    await emitEvent("ask:show", v2({ id: "ask-m" }));
    fireEvent.click(more());
    expect(callsOf("ask_hold")).toEqual([{ id: "ask-m", over: true }]);
    await act(async () => {
      await vi.advanceTimersByTimeAsync(20_000);
    });
    expect(prompt()).toBeInTheDocument();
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
