// The keys N (a voice note), ? (every key) and Esc in the whole window, in both designs. They work in the drawer beside
// the Library's table, where a recording is open: Esc closes a message on screen first, then the recording. An N that
// waits its half second (is it the first letter of a word?) is called off by what the person does next, and by what
// changed meanwhile.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import MainApp from "./MainApp";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeEntitlements, makeItem, makeRecording, makeSettings, makeStatus } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { ALONE_MS, SAME_WORD_MS } from "../../lib/loneKey";
import type { AppStatus } from "../../lib/ipc";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOTE = makeRecording({ mode: "mic_note", clientRef: "note" });
const CALL = makeRecording({ mode: "call", clientRef: "call" });
const settle = async () => {
  await act(flushAsync);
  await act(flushAsync);
};
const clock = Date.now.bind(Date);
let ahead = 0;
/** Until an N that waits would have acted; then on, past the second in which a letter belongs to the word before it. */
const later = async () => {
  await act(() => new Promise((done) => setTimeout(done, ALONE_MS + 100)));
  ahead += SAME_WORD_MS;
};
const press = (key: string, more = {}) => fireEvent.keyDown(document.activeElement ?? document.body, { key, ...more });
const toggled = () => callsOf("toggle_mic_note").length;

beforeEach(() => {
  resetTauriMock();
  resetEntitlementsForTests(makeEntitlements());
  localStorage.clear();
  Object.defineProperty(window, "innerWidth", { value: 1440, configurable: true, writable: true });
  ahead = 0;
  vi.spyOn(Date, "now").mockImplementation(() => clock() + ahead);
});
afterEach(() => vi.restoreAllMocks());

describe.each([["the classic design", false, "drawer"], ["the new design", true, "el-drawer"]] as const)("N, ? and Esc in %s", (_name, v2, drawer) => {
  async function app(status: Partial<AppStatus> = {}) {
    localStorage.setItem("echoledger-library-layout", "table");
    localStorage.setItem("echoledger-v2-library-layout", "table");
    const items = [makeItem("a", { title: "Zoom with Acme" })];
    respond("app_status", makeStatus(status));
    respond("get_settings", makeSettings());
    respond("library_list", items);
    respond("library_refresh", items);
    respond("list_clients", { data: [] });
    respond("projects_list", { data: [] });
    respond("mic_users", []);
    respond("session_detail", {});
    respond("transcript_detail", { id: "t", kind: "final", provider: "p", status: "completed", language: null, text: null, segments: [] });
    respond("bin_list", { data: [] });
    respond("help_guides", { data: [] });
    respond("help_whats_new", { data: [] });
    respond("toggle_mic_note", makeStatus());
    if (v2) respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true, "ui_v2.settings": true }, ui_classic: false });
    render(<MainApp />);
    await screen.findByRole("table", {}, { timeout: 15_000 });
    await settle();
  }
  /** Opens the recording beside the table, with the keyboard in it. */
  async function openDrawer() {
    fireEvent.click(within(screen.getByRole("table")).getByRole("button", { name: "Zoom with Acme" }));
    await settle();
    const box = screen.getByRole("dialog", { name: "Zoom with Acme" });
    expect(box).toHaveClass(drawer);
    act(() => within(box).getAllByRole("button")[0].focus());
    expect(box.contains(document.activeElement)).toBe(true);
  }

  it("a running voice note is stopped with N while a recording is open beside the table", async () => {
    await app({ recording: NOTE });
    await openDrawer();
    press("n");
    await later();
    expect(toggled()).toBe(1);
  });

  it("? opens Help from there", async () => {
    await app();
    await openDrawer();
    press("?");
    await settle();
    expect(screen.queryAllByRole("heading", { name: /Help|shortcuts/i }).length).toBeGreaterThan(0);
  });

  it("Esc closes the message on screen first, and the recording beside the table with the next press", async () => {
    await app();
    await openDrawer();
    const open = () => screen.queryByRole("dialog", { name: "Zoom with Acme" });
    await emitEvent("app:toast", "Library synced");
    expect(screen.getByText("Library synced")).toBeInTheDocument();
    press("Escape");
    await settle();
    expect(screen.queryByText("Library synced")).toBeNull();
    expect(open()).not.toBeNull();
    press("Escape");
    await settle();
    expect(open()).toBeNull();
  });

  it("an N that waits is called off by Esc, by a press and by the search opened over it; N again starts one", async () => {
    await app();
    for (const next of [() => press("Escape"), () => fireEvent.pointerDown(document.body), () => press("k", { ctrlKey: true })]) {
      press("n");
      next();
      await later();
      expect(toggled()).toBe(0);
    }
    press("Escape");
    await settle();
    expect(document.querySelector(".palette")).toBeNull();
    // The new design puts the cursor back into its search field: N is a letter there.
    act(() => (document.activeElement as HTMLElement | null)?.blur());
    press("n");
    await later();
    expect(toggled()).toBe(1);
  });

  it("an N that waits is called off by Enter too, which presses the button it is on; N alone from there starts one", async () => {
    await app();
    act(() => within(screen.getByRole("table")).getByRole("button", { name: "Zoom with Acme" }).focus());
    press("n");
    press("Enter");
    await later();
    expect(toggled()).toBe(0);
    press("n");
    await later();
    expect(toggled()).toBe(1);
  });

  it("an N that waits does nothing once what it was meant for has changed: a call began, or the note was stopped elsewhere", async () => {
    await app();
    press("n");
    await emitEvent("app:status", makeStatus({ recording: CALL }));
    await later();
    expect(toggled()).toBe(0);
    await emitEvent("app:status", makeStatus({ recording: NOTE }));
    press("n");
    await emitEvent("app:status", makeStatus());
    await later();
    expect(toggled()).toBe(0);
  });
});
