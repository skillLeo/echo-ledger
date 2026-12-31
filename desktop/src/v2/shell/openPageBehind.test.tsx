// Ask, Tools and the assistant are the shell's own pages, in front of the app's page. A button that opens a page leaves
// them, also when that page is the one behind them already: from the Library to Ask, and a source, a found recording,
// "Open Library", a notification's press or Help did nothing.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import MainApp from "../../views/main/MainApp";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeEntitlements, makeItem, makeSettings, makeStatus, makeTranscript, withFeature } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { ALONE_MS, SAME_WORD_MS } from "../../lib/loneKey";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ITEMS = [makeItem("a", { title: "Bilal Usmani" }), makeItem("b", { title: "Weekly Zoom" })];
const PROJECTS = [{ id: "p1", name: "Qureshi Textiles" }];
const settle = async () => {
  await act(flushAsync);
  await act(flushAsync);
};
const rail = () => within(screen.getByRole("navigation", { name: "Main" }));
const askShown = () => screen.queryByRole("heading", { level: 1, name: "Ask" });

async function app(flags: Record<string, boolean> = {}, projects = PROJECTS) {
  respond("app_status", makeStatus({ platform: "macos" }));
  respond("get_settings", makeSettings());
  respond("library_list", ITEMS);
  respond("library_refresh", ITEMS);
  respond("list_clients", { data: projects });
  respond("projects_list", { data: [] });
  respond("client_workspace", { data: { ai: { configured: true } } });
  respond("client_ask", { data: { answer: "He agreed to pay 5,000.", citations: [{ type: "call", session_id: "b", title: "Weekly Zoom", at_ms: 64_000 }] } });
  respond("mic_users", []);
  respond("session_detail", {});
  respond("transcript_detail", makeTranscript({ id: "tr-b" }));
  respond("bin_list", { data: [] });
  respond("help_guides", { data: [] });
  respond("help_whats_new", { data: [] });
  respond("search_library", { data: [], next_page: null });
  respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true, "ui_v2.ask": true, "ui_v2.settings": true, "ui_v2.live": true, ...flags }, ui_classic: false });
  render(<MainApp />);
  await settle();
  // The first test of the file loads the new design's pages: longer than a second on a busy machine.
  await screen.findByRole("navigation", { name: "Main" }, { timeout: 10_000 });
}
async function openAsk() {
  fireEvent.click(rail().getByRole("button", { name: "Ask" }));
  await settle();
  expect(askShown(), "Ask is open").not.toBeNull();
}

beforeEach(() => {
  Object.defineProperty(window, "innerWidth", { value: 1440, configurable: true, writable: true });
  resetTauriMock();
  resetEntitlementsForTests(withFeature(makeEntitlements(), "ai_notes"));
  localStorage.clear();
});

describe.each([["the three levels", {}], ["the older sidebar", { "ui_v2.library": false }]] as const)("a page opened from Ask, which was opened from it (%s)", (_name, flags) => {
  it("the recording under an answer opens", async () => {
    await app(flags);
    await openAsk();
    fireEvent.change(screen.getByRole("textbox", { name: "Your question" }), { target: { value: "What did he agree?" } });
    fireEvent.click(within(screen.getByRole("main")).getByRole("button", { name: "Ask" }));
    await settle();
    fireEvent.click(screen.getByRole("button", { name: /Weekly Zoom/ }));
    await settle();
    expect(askShown()).toBeNull();
    expect(screen.getByRole("heading", { name: /Weekly Zoom/ })).toBeInTheDocument();
  });

  it("\"Open Library\", the one button of Ask without a project, opens the Library", async () => {
    await app(flags, []);
    await openAsk();
    fireEvent.click(screen.getByRole("button", { name: "Open Library" }));
    await settle();
    expect(askShown()).toBeNull();
    expect(rail().getByRole("button", { name: /^Library/ })).toHaveAttribute("aria-current", "page");
  });

  it("a notification's press (from outside the window) opens its page", async () => {
    await app(flags);
    await openAsk();
    await act(() => emitEvent("main:navigate", { view: "library", pendingId: null }));
    await settle();
    expect(askShown()).toBeNull();
  });
});

describe("typed before a field has the cursor", () => {
  /** What the window gets when somebody types: one key after the other, without a pause. */
  const type = (words: string) => { for (const key of words) fireEvent.keyDown(document.activeElement ?? document.body, { key }); };
  const later = () => act(() => new Promise((r) => setTimeout(r, ALONE_MS + 100)));

  it("words typed on the Library or on Tools start no voice note and open no Help; N alone still starts one", async () => {
    respond("toggle_mic_note", makeStatus());
    await app();
    type("Northwind");
    await later();
    fireEvent.click(rail().getByRole("button", { name: /^Tools|^Live/ }));
    await settle();
    type("Client wants a new site?");
    await later();
    expect(callsOf("toggle_mic_note")).toHaveLength(0);
    expect(screen.queryByRole("heading", { level: 1, name: /Help|Home/ })).toBeNull();
    await act(() => new Promise((r) => setTimeout(r, SAME_WORD_MS)));
    fireEvent.keyDown(document.body, { key: "n" });
    await later();
    expect(callsOf("toggle_mic_note")).toHaveLength(1);
  });

  it("on Ask the words are the question", async () => {
    await app();
    await openAsk();
    expect(screen.getByRole("textbox", { name: "Your question" })).toHaveFocus();
    type("Northwind?");
    await later();
    expect(callsOf("toggle_mic_note")).toHaveLength(0);
    expect(askShown()).not.toBeNull();
  });
});

it("Help opens from Tools and from Ask also when Settings or Help stands behind them", async () => {
  await app();
  const help = () => screen.queryByRole("heading", { level: 1, name: /Help/ });
  fireEvent.click(rail().getByRole("button", { name: "Help" }));
  await settle();
  expect(help()).not.toBeNull();
  await openAsk();
  expect(help()).toBeNull();
  fireEvent.click(rail().getByRole("button", { name: "Help" }));
  await settle();
  expect(askShown()).toBeNull();
  expect(help()).not.toBeNull();
});
