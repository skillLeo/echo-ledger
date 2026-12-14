// UX-17 (v21_preview_pane, off until the owner approves): from 1280 px a row opens its recording beside the list, as in
// WhatsApp's desktop app and Mail; Enter or a double-click opens the full page; J and K walk the list and the pane
// follows once they rest; Sort & display › Preview pane: Right / Off, kept. With the flag off, under 1280 px, in the
// table or in Trash nothing changes: a row opens the full page as before.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem } from "../../lib/ipc";
import type { LibraryScope } from "./scope";
import { callsOf, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import { LibraryV2, PANE_FOLLOW_MS, PANE_OPENED_MS, PREVIEW_FROM } from "./LibraryV2";
import { menuSnapshot } from "../actions/menuState";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 10, 24, 15, 0);
const done = (id: string) => ({ final_status: "completed", final_transcript_id: id, live_available: false, preview: "Let us agree the terms" });
const ITEMS: LibraryItem[] = [
  makeItem("payment", { title: "Payment terms", source_app: "whatsapp", started_at: new Date(2026, 10, 24, 11).toISOString(), duration_ms: 120_000, opened: true, transcript: done("t1") }),
  makeItem("delivery", { title: "Delivery rates", source_app: "phone_call", started_at: new Date(2026, 10, 24, 9).toISOString(), duration_ms: 120_000, opened: false, transcript: done("t2") }),
  makeItem("weekly", { title: "Weekly sync", source_app: "zoom", started_at: new Date(2026, 10, 24, 8).toISOString(), duration_ms: 120_000, opened: true, transcript: done("t3") }),
];
const play = vi.fn(() => Promise.resolve());
const pause = vi.fn();
const list = () => screen.getByRole("list", { name: "Recordings" });
const row = (title: string) => within(list()).getByRole("button", { name: title });
const rowIds = () => [...list().querySelectorAll<HTMLElement>("[data-row-id]")].map((r) => r.dataset.rowId);
const pane = () => screen.queryByRole("region", { name: "Preview" });
const shownInPane = () => within(pane()!).queryByRole("heading", { level: 1 })?.textContent ?? null;
const setWidth = (width: number) => {
  Object.defineProperty(window, "innerWidth", { value: width, configurable: true, writable: true });
  window.dispatchEvent(new Event("resize"));
};
/** A click as the mouse makes it (its count); Enter on a row is a click with none. */
const press = async (el: HTMLElement, count = 1) => {
  fireEvent.click(el, { detail: count });
  await act(flushAsync);
};
const key = async (el: Element, k: string, extra: Partial<KeyboardEventInit> = {}) => {
  fireEvent.keyDown(el, { key: k, ...extra });
  await act(flushAsync);
};
const wait = async (ms: number) => {
  await act(async () => {
    vi.advanceTimersByTime(ms);
  });
  await act(flushAsync);
};
const sortItems = () => {
  fireEvent.click(screen.getByRole("button", { name: "Sort & display" }));
  return [...screen.getByRole("menu").querySelectorAll('[role="menuitemradio"]')].map((m) => m.textContent);
};
const fullPage = () => screen.queryByRole("button", { name: "Library" });
const selectionBar = () => screen.queryByRole("button", { name: "Cancel selection" });

describe("the preview pane (UX-17)", () => {
  beforeEach(() => {
    resetTauriMock();
    window.localStorage.clear();
    vi.useFakeTimers({ toFake: ["Date", "setTimeout", "clearTimeout"] });
    vi.setSystemTime(NOW);
    Object.assign(HTMLMediaElement.prototype, { play, pause });
    play.mockClear();
    respond("library_list", ITEMS);
    respond("library_refresh", ITEMS);
    respond("bin_list", { data: [] });
    respond("list_clients", { data: [] });
    respond("session_opened", null);
    respond("session_detail", { playback_url: "https://ledger.example.com/a.m4a", speaker_names: {} });
    respond("transcript_detail", makeTranscript({ id: "t1" }));
    setWidth(1440);
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    setWidth(1024);
    resetLanguageForTests();
  });

  it("with the flag off nothing changes: no pane, no current row, no Preview pane choice; a click opens the full page", async () => {
    render(<LibraryV2 />);
    await act(flushAsync);
    // Before any click: the list as it was.
    expect(pane()).toBeNull();
    expect(document.querySelector(".el-lib--preview, .el-lib-preview, .el-rec--current, [aria-current], [data-tabs-more]")).toBeNull();
    expect(document.querySelectorAll(".el-lib-tabs__count").length).toBeGreaterThan(0);
    expect(sortItems()).not.toContain("Right");
    fireEvent.keyDown(document.activeElement ?? document.body, { key: "Escape" });
    await press(row("Payment terms"));
    expect(pane()).toBeNull();
    expect(fullPage()).toBeInTheDocument();
    expect(screen.queryByRole("list", { name: "Recordings" })).toBeNull();
  });

  it("a click shows the recording beside the list and focuses its row; it counts as opened after 2 s on show", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    expect(within(pane()!).getByText("Select a recording")).toBeInTheDocument();
    await press(row("Delivery rates"));
    expect(shownInPane()).toMatch(/Delivery rates/);
    expect(list()).toBeInTheDocument();
    expect(fullPage()).toBeNull();
    // A Mac's click leaves a button unfocused: the row is focused, so J, K and Space answer next.
    expect(row("Delivery rates")).toHaveFocus();
    expect(row("Delivery rates")).toHaveAttribute("aria-current", "true");
    expect(row("Delivery rates").closest("li")).toHaveClass("el-rec--current");
    expect(row("Payment terms")).not.toHaveAttribute("aria-current");
    // Not opened yet: a glance is not a read.
    expect(callsOf("session_opened")).toEqual([]);
    expect(row("Delivery rates").closest("li")!.querySelector(".el-rec__unread")).not.toBeNull();
    await wait(PANE_OPENED_MS - 1);
    expect(callsOf("session_opened")).toEqual([]);
    await wait(1);
    expect(callsOf("session_opened")).toEqual([{ id: "delivery" }]);
    expect(row("Delivery rates").closest("li")!.querySelector(".el-rec__unread")).toBeNull();
    // In the pane: Open full page, not Back.
    expect(within(pane()!).getByRole("button", { name: "Open full page" })).toHaveAttribute("aria-keyshortcuts", "Enter");
  });

  it("any use of the pane counts the recording as opened at once", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Delivery rates"));
    const open = within(pane()!).getByRole("button", { name: "Open full page" });
    // Moving through the pane is not a use: Tab, ↑↓, F6 out and back in, Esc back to the row, ←/→ along its tabs.
    act(() => open.focus());
    for (const k of ["Tab", "Shift", "ArrowDown"]) await key(open, k);
    await key(open, "F6");
    expect(row("Delivery rates")).toHaveFocus();
    await key(row("Delivery rates"), "F6");
    expect(open).toHaveFocus();
    await key(open, "Escape");
    expect(row("Delivery rates")).toHaveFocus();
    const tab = within(pane()!).getByRole("tab", { name: "Transcript" });
    act(() => tab.focus());
    await key(tab, "ArrowRight");
    expect(within(pane()!).getByText(/0:00 \/ /)).toBeInTheDocument();
    expect(callsOf("session_opened")).toEqual([]);
    fireEvent.pointerDown(open);
    expect(callsOf("session_opened")).toEqual([{ id: "delivery" }]);
    await wait(PANE_OPENED_MS);
    expect(callsOf("session_opened")).toEqual([{ id: "delivery" }]);
    // A key that uses it does: an arrow the player takes, in the next recording shown.
    await press(row("Weekly sync"));
    await key(within(pane()!).getByRole("heading", { level: 1 }), "ArrowRight");
    expect(within(pane()!).getByText(/0:05 \/ /)).toBeInTheDocument();
    expect(callsOf("session_opened")).toEqual([{ id: "delivery" }, { id: "weekly" }]);
  });

  it("Enter on a row, a double-click, or Open full page opens the full page, at the pane player's moment", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Payment terms"), 0);
    expect(fullPage()).toBeInTheDocument();
    expect(pane()).toBeNull();
    fireEvent.click(fullPage()!);
    await act(flushAsync);

    await press(row("Weekly sync"), 1);
    expect(fullPage()).toBeNull();
    await press(row("Weekly sync"), 2);
    expect(fullPage()).toBeInTheDocument();
    fireEvent.click(fullPage()!);
    await act(flushAsync);

    await press(row("Delivery rates"));
    // → on the row is the pane's player: 5 s on; the full page goes on from there.
    await key(row("Delivery rates"), "ArrowRight");
    expect(within(pane()!).getByText(/0:05 \/ /)).toBeInTheDocument();
    fireEvent.click(within(pane()!).getByRole("button", { name: "Open full page" }));
    await act(flushAsync);
    expect(fullPage()).toBeInTheDocument();
    expect(screen.getByRole("heading", { level: 1, name: /Delivery rates/ })).toBeInTheDocument();
    expect(screen.getByText(/0:05 \/ /)).toBeInTheDocument();
  });

  it("Space and ←/→ on a row play and move the pane's player; Enter still opens the full page", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Payment terms"));
    await key(row("Payment terms"), " ");
    expect(play).toHaveBeenCalledTimes(1);
    expect(fullPage()).toBeNull();
    await key(row("Payment terms"), "ArrowRight", { shiftKey: true });
    expect(within(pane()!).getByText(/0:10 \/ /)).toBeInTheDocument();
    await key(row("Payment terms"), "ArrowLeft");
    expect(within(pane()!).getByText(/0:05 \/ /)).toBeInTheDocument();
    // The keyup half of Space is not a press of the row's button.
    const up = new KeyboardEvent("keyup", { key: " ", bubbles: true, cancelable: true });
    row("Payment terms").dispatchEvent(up);
    expect(up.defaultPrevented).toBe(true);
    await press(row("Payment terms"), 0);
    expect(fullPage()).toBeInTheDocument();
  });

  it("Space or an arrow on another row than the pane's shows that row first; the next press plays it", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Payment terms"));
    act(() => row("Weekly sync").focus());
    await key(row("Weekly sync"), " ");
    expect(play).not.toHaveBeenCalled();
    expect(shownInPane()).toMatch(/Weekly sync/);
    const up = new KeyboardEvent("keyup", { key: " ", bubbles: true, cancelable: true });
    row("Weekly sync").dispatchEvent(up);
    expect(up.defaultPrevented).toBe(true);
    expect(fullPage()).toBeNull();
    await key(row("Weekly sync"), " ");
    expect(play).toHaveBeenCalledTimes(1);
  });

  it("←/→ on another row than the pane's shows that row, without moving its player", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Payment terms"));
    act(() => row("Weekly sync").focus());
    await key(row("Weekly sync"), "ArrowRight");
    expect(shownInPane()).toMatch(/Weekly sync/);
    expect(within(pane()!).getByText(/0:00 \/ /)).toBeInTheDocument();
    expect(play).not.toHaveBeenCalled();
    // Shown now: the next arrow is its player's.
    await key(row("Weekly sync"), "ArrowRight");
    expect(within(pane()!).getByText(/0:05 \/ /)).toBeInTheDocument();
  });

  it("with nothing to play, Space on the row is the row's own press (its keyup is left alone)", async () => {
    respond("session_detail", { playback_url: null, speaker_names: {} });
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Payment terms"));
    await key(row("Payment terms"), " ");
    expect(play).not.toHaveBeenCalled();
    const up = new KeyboardEvent("keyup", { key: " ", bubbles: true, cancelable: true });
    row("Payment terms").dispatchEvent(up);
    expect(up.defaultPrevented).toBe(false);
  });

  it("J and K move along the list at once; the pane follows once they rest, and only the row they stop on counts as opened", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Payment terms"));
    await key(row("Payment terms"), "j");
    expect(row("Delivery rates")).toHaveFocus();
    await key(row("Delivery rates"), "j");
    expect(row("Weekly sync")).toHaveFocus();
    expect(shownInPane()).toMatch(/Payment terms/);
    await wait(PANE_FOLLOW_MS);
    expect(shownInPane()).toMatch(/Weekly sync/);
    expect(row("Weekly sync")).toHaveAttribute("aria-current", "true");
    await wait(PANE_OPENED_MS);
    // Delivery rates was passed over: still unread.
    expect(callsOf("session_opened")).toEqual([{ id: "weekly" }]);
    await key(row("Weekly sync"), "k");
    await wait(PANE_FOLLOW_MS);
    expect(shownInPane()).toMatch(/Delivery rates/);
  });

  it("in the pane its keys are the recording's: J, ⌘A and Esc never reach the list; Esc goes back to the row", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Payment terms"));
    const open = within(pane()!).getByRole("button", { name: "Open full page" });
    open.focus();
    await key(open, "j");
    await wait(PANE_FOLLOW_MS);
    expect(open).toHaveFocus();
    expect(shownInPane()).toMatch(/Payment terms/);
    await key(open, "a", { metaKey: true });
    await key(open, "a", { ctrlKey: true });
    expect(selectionBar()).toBeNull();
    await key(open, "Escape");
    expect(row("Payment terms")).toHaveFocus();
  });

  it("⇧⌘U (Ctrl+Shift+U) in the pane marks its recording unread when nothing is picked", async () => {
    respond("sessions_unopened", { done: ["weekly"], not_found: [] });
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Weekly sync"));
    const unreadDot = () => row("Weekly sync").closest("li")!.querySelector(".el-rec__unread");
    expect(unreadDot()).toBeNull();
    const open = within(pane()!).getByRole("button", { name: "Open full page" });
    open.focus();
    const mac = /Mac/.test(navigator.platform);
    await key(open, "U", { shiftKey: true, metaKey: mac, ctrlKey: !mac });
    expect(callsOf("sessions_unopened")).toEqual([{ ids: ["weekly"] }]);
    expect(unreadDot()).not.toBeNull();
  });

  it("Esc in a dialog of the pane closes the dialog only: the list's selection stays", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Payment terms"));
    await key(row("Payment terms"), "x");
    expect(selectionBar()).toBeInTheDocument();
    expect(row("Payment terms")).toHaveAttribute("aria-pressed", "true");
    fireEvent.click(within(pane()!).getByRole("button", { name: /Payment terms/ }));
    await act(flushAsync);
    const dialog = screen.getByRole("dialog");
    // ⌘A over the dialog is not the list's Select all.
    await key(dialog, "a", { metaKey: true });
    expect(row("Weekly sync")).not.toHaveAttribute("aria-pressed", "true");
    expect(row("Delivery rates")).not.toHaveAttribute("aria-pressed", "true");
    await key(within(dialog).getByRole("textbox"), "Escape");
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(selectionBar()).toBeInTheDocument();
  });

  it("F6 goes from the current row into the pane and back; the pane gone with focus in it, the row gets focus", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Weekly sync"));
    await key(row("Weekly sync"), "F6");
    const open = within(pane()!).getByRole("button", { name: "Open full page" });
    expect(open).toHaveFocus();
    await key(open, "F6");
    expect(row("Weekly sync")).toHaveFocus();
    await key(row("Weekly sync"), "F6");
    expect(open).toHaveFocus();
    setWidth(PREVIEW_FROM - 1);
    await act(flushAsync);
    expect(pane()).toBeNull();
    expect(row("Weekly sync")).toHaveFocus();
  });

  it("a recording deleted from the pane: the pane goes on to the row that took its place", async () => {
    respond("delete_session", null);
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Payment terms"));
    respond("library_list", ITEMS.slice(1));
    fireEvent.click(within(pane()!).getByRole("button", { name: "Recording actions" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Delete" }));
    // As a Mac's own menu does: focus has left the pane and lands nowhere.
    act(() => (document.activeElement as HTMLElement | null)?.blur());
    fireEvent.focusOut(pane()!, { relatedTarget: document.body });
    await act(flushAsync);
    expect(callsOf("delete_session")).toEqual([{ id: "payment" }]);
    expect(within(list()).queryByRole("button", { name: "Payment terms" })).toBeNull();
    expect(shownInPane()).toMatch(/Delivery rates/);
    expect(row("Delivery rates")).toHaveAttribute("aria-current", "true");
    // Focus is not left nowhere: the row that took its place has it.
    expect(row("Delivery rates")).toHaveFocus();
    // With the toast up, F6 goes row → pane → the toast's Undo → row.
    const undo = screen.getByRole("button", { name: "Undo" });
    await key(row("Delivery rates"), "F6");
    const open = within(pane()!).getByRole("button", { name: "Open full page" });
    expect(open).toHaveFocus();
    await key(open, "F6");
    expect(undo).toHaveFocus();
    await key(undo, "F6");
    expect(row("Delivery rates")).toHaveFocus();
    // On the full page the pane is not on screen: F6 is the toast's.
    await press(row("Delivery rates"), 0);
    expect(fullPage()).toBeInTheDocument();
    const back = fullPage()!;
    back.focus();
    await key(back, "F6");
    expect(screen.getByRole("button", { name: "Undo" })).toHaveFocus();
  });

  it("another place empties the pane; Unread keeps a recording read in the pane until then", async () => {
    let seq = 0;
    const at = (scope: LibraryScope) => ({ scope, seq: ++seq });
    const unread: LibraryScope = { kind: "view", view: "unread" };
    const { rerender } = render(<LibraryV2 previewPane scopeRequest={at(unread)} />);
    await act(flushAsync);
    expect(rowIds()).toEqual(["delivery"]);
    await press(row("Delivery rates"));
    await wait(PANE_OPENED_MS);
    expect(callsOf("session_opened")).toEqual([{ id: "delivery" }]);
    // Read (its dot gone), but still in Unread: the list doesn't move under the person reading it.
    expect(rowIds()).toEqual(["delivery"]);
    expect(row("Delivery rates").closest("li")!.querySelector(".el-rec__unread")).toBeNull();
    rerender(<LibraryV2 previewPane scopeRequest={at({ kind: "view", view: "all" })} />);
    await act(flushAsync);
    expect(within(pane()!).getByText("Select a recording")).toBeInTheDocument();
    expect(document.querySelector("[aria-current]")).toBeNull();
    rerender(<LibraryV2 previewPane scopeRequest={at(unread)} />);
    await act(flushAsync);
    expect(screen.queryByRole("list", { name: "Recordings" })?.querySelector("[data-row-id]") ?? null).toBeNull();
  });

  it("Recently opened keeps its order while the pane is read, until the place changes", async () => {
    window.localStorage.setItem("echoledger-library-opened", JSON.stringify({ payment: NOW.getTime() - 1000, weekly: NOW.getTime() - 2000 }));
    let seq = 0;
    const all: LibraryScope = { kind: "view", view: "all" };
    const { rerender } = render(<LibraryV2 previewPane />);
    await act(flushAsync);
    sortItems();
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Recently opened" }));
    await act(flushAsync);
    const before = rowIds();
    expect(before.indexOf("delivery")).toBe(2);
    await press(row("Delivery rates"));
    await wait(PANE_OPENED_MS);
    expect(rowIds()).toEqual(before);
    rerender(<LibraryV2 previewPane scopeRequest={{ scope: { kind: "view", view: "needs" }, seq: ++seq }} />);
    await act(flushAsync);
    rerender(<LibraryV2 previewPane scopeRequest={{ scope: all, seq: ++seq }} />);
    await act(flushAsync);
    expect(rowIds()[0]).toBe("delivery");
  });

  it("while selecting, no row is marked current; the table and Trash have no pane", async () => {
    const { unmount } = render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Payment terms"));
    expect(row("Payment terms")).toHaveAttribute("aria-current", "true");
    await key(row("Payment terms"), "x");
    expect(selectionBar()).toBeInTheDocument();
    expect(document.querySelector(".el-rec--current, [aria-current]")).toBeNull();
    unmount();

    window.localStorage.setItem("echoledger-v2-library-layout", "table");
    const table = render(<LibraryV2 previewPane />);
    await act(flushAsync);
    expect(pane()).toBeNull();
    table.unmount();

    window.localStorage.removeItem("echoledger-v2-library-layout");
    render(<LibraryV2 previewPane scopeRequest={{ scope: { kind: "trash" }, seq: 1 }} />);
    await act(flushAsync);
    expect(pane()).toBeNull();
  });

  it("the current row is a neutral grey with a bar, never the selection's accent", () => {
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    const rules = [...css.matchAll(/([^{}]*\.el-rec--current[^{}]*)\{([^}]*)\}/g)].map((m) => m[2]);
    expect(rules.length).toBeGreaterThan(0);
    for (const body of rules) expect(body).not.toMatch(/accent|selected|brand/);
    expect(rules.join(" ")).toMatch(/--el-role-text-primary/);
  });

  it("a row's menu says Open full page beside the pane; the tabs drop their counts there", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    expect(document.querySelector(".el-lib-tabs__count")).toBeNull();
    // Still said to a screen reader with the tab's name.
    expect(screen.getByRole("tab", { name: /^All, 3$/ })).toBeInTheDocument();
    fireEvent.contextMenu(row("Weekly sync"));
    expect(screen.getByRole("menuitem", { name: "Open full page" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("menuitem", { name: "Open full page" }));
    await act(flushAsync);
    expect(fullPage()).toBeInTheDocument();
  });

  it("the menu bar's Recording menu is for the pane's recording when nothing is picked, else for the picked", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    expect(menuSnapshot().targets).toEqual([]);
    await press(row("Weekly sync"));
    expect(menuSnapshot().targets).toEqual(["weekly"]);
    act(() => row("Payment terms").focus());
    await key(row("Payment terms"), "x");
    expect(menuSnapshot().targets).toEqual(["payment"]);
  });

  it("the tabs with no room beside the pane go under More; one picked there takes a place in the row", async () => {
    vi.stubGlobal("ResizeObserver", class {
      observe() {}
      disconnect() {}
    });
    vi.spyOn(HTMLElement.prototype, "clientWidth", "get").mockImplementation(function (this: HTMLElement) {
      return this.classList.contains("el-lib-row2") ? 380 : 0;
    });
    vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
      const width = this.dataset.kind ? 110 : this.dataset.tabsMore !== undefined ? 64 : this.classList.contains("el-lib-row2__end") ? 80 : 0;
      return { width, height: 0, top: 0, left: 0, right: width, bottom: 0, x: 0, y: 0, toJSON: () => ({}) } as DOMRect;
    });
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    const tabs = () => within(screen.getByRole("tablist", { name: "Kinds of recording" })).getAllByRole("tab");
    expect(tabs()).toHaveLength(2);
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    const hidden = screen.getAllByRole("menuitem");
    expect(hidden.length).toBeGreaterThan(0);
    const name = hidden[0].textContent!.replace(/\d+$/, "");
    fireEvent.click(hidden[0]);
    await act(flushAsync);
    expect(tabs()).toHaveLength(2);
    expect(tabs()[1]).toHaveAttribute("aria-selected", "true");
    expect(tabs()[1].textContent).toContain(name);
  });

  it("with nothing in the list the pane says nothing", async () => {
    respond("library_list", []);
    respond("library_refresh", []);
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    expect(pane()).toBeInTheDocument();
    expect(within(pane()!).queryByText("Select a recording")).toBeNull();
  });

  it("Sort & display › Preview pane: Off puts the full page back, and is kept", async () => {
    const { unmount } = render(<LibraryV2 previewPane />);
    await act(flushAsync);
    expect(sortItems()).toEqual(expect.arrayContaining(["Right", "Off"]));
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Off" }));
    await act(flushAsync);
    expect(pane()).toBeNull();
    await press(row("Payment terms"));
    expect(fullPage()).toBeInTheDocument();
    unmount();

    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    expect(pane()).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Sort & display" }));
    expect(screen.getByRole("menuitemradio", { name: "Off" })).toHaveAttribute("aria-checked", "true");
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Right" }));
    await act(flushAsync);
    expect(pane()).toBeInTheDocument();
  });

  it("under 1280 px a click opens the full page, as before", async () => {
    setWidth(PREVIEW_FROM - 1);
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    expect(pane()).toBeNull();
    await press(row("Payment terms"));
    expect(fullPage()).toBeInTheDocument();
  });

  it("says Preview pane in Urdu (پیش منظر پینل), its Right as the left (بائیں): right to left the pane is on the left", async () => {
    await setLanguage("ur", { root: false });
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    expect(screen.getByRole("region", { name: "پیش منظر" })).toHaveTextContent("کوئی ریکارڈنگ چنیں");
    fireEvent.click(screen.getByRole("button", { name: "ترتیب اور انداز" }));
    const menu = screen.getByRole("menu");
    expect(menu).toHaveTextContent("پیش منظر پینل");
    expect(within(menu).getByRole("menuitemradio", { name: "بائیں" })).toHaveAttribute("aria-checked", "true");
  });
});
