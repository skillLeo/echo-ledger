// UX-17 (v21_preview_pane, off until the owner approves): from 1280 px a row opens its recording beside the list, as in
// WhatsApp's desktop app and Mail; Enter or a double-click opens the full page; J and K walk the list and the pane
// follows; Sort & display › Preview pane: Right / Off, kept. With the flag off, under 1280 px, in the table or in Trash
// nothing changes: a row opens the full page as before.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem } from "../../lib/ipc";
import { callsOf, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import { LibraryV2, PREVIEW_FROM } from "./LibraryV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 10, 24, 15, 0);
const done = (id: string) => ({ final_status: "completed", final_transcript_id: id, live_available: false, preview: "Payment terms" });
const ITEMS: LibraryItem[] = [
  makeItem("bilal", { title: "Bilal Qureshi", source_app: "whatsapp", started_at: new Date(2026, 10, 24, 11).toISOString(), opened: true, transcript: done("t1") }),
  makeItem("usman", { title: "Usman Chaudhry", source_app: "phone_call", started_at: new Date(2026, 10, 24, 9).toISOString(), opened: false, transcript: done("t2") }),
  makeItem("sana", { title: "Sana Malik", source_app: "zoom", started_at: new Date(2026, 10, 24, 8).toISOString(), opened: true, transcript: done("t3") }),
];
const list = () => screen.getByRole("list", { name: "Recordings" });
const row = (title: string) => within(list()).getByRole("button", { name: title });
const pane = () => screen.queryByRole("region", { name: "Preview" });
const setWidth = (width: number) => {
  Object.defineProperty(window, "innerWidth", { value: width, configurable: true, writable: true });
  window.dispatchEvent(new Event("resize"));
};
/** A click as the mouse makes it (its count); Enter on a row is a click with none. */
const press = async (el: HTMLElement, count = 1) => {
  fireEvent.click(el, { detail: count });
  await act(flushAsync);
};
const sortItems = () => {
  fireEvent.click(screen.getByRole("button", { name: "Sort & display" }));
  return [...screen.getByRole("menu").querySelectorAll('[role="menuitemradio"]')].map((m) => m.textContent);
};
const fullPage = () => screen.queryByRole("button", { name: "Library" });

describe("the preview pane (UX-17)", () => {
  beforeEach(() => {
    resetTauriMock();
    window.localStorage.clear();
    vi.useFakeTimers({ toFake: ["Date"] });
    vi.setSystemTime(NOW);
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
    setWidth(1024);
    resetLanguageForTests();
  });

  it("with the flag off nothing changes: a click opens the full page, and Sort & display has no Preview pane", async () => {
    render(<LibraryV2 />);
    await act(flushAsync);
    expect(sortItems()).not.toContain("Right");
    fireEvent.keyDown(document.activeElement ?? document.body, { key: "Escape" });
    await press(row("Bilal Qureshi"));
    expect(pane()).toBeNull();
    expect(fullPage()).toBeInTheDocument();
    expect(screen.queryByRole("list", { name: "Recordings" })).toBeNull();
    expect(document.querySelector(".el-lib--preview, .el-rec--current, [aria-current]")).toBeNull();
  });

  it("a click shows the recording beside the list, marked as read, its row the current one; the list stays", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    expect(within(pane()!).getByText("Select a recording")).toBeInTheDocument();
    await press(row("Usman Chaudhry"));
    expect(within(pane()!).getByRole("heading", { level: 1, name: /Usman Chaudhry/ })).toBeInTheDocument();
    expect(list()).toBeInTheDocument();
    expect(fullPage()).toBeNull();
    expect(row("Usman Chaudhry")).toHaveAttribute("aria-current", "true");
    expect(row("Usman Chaudhry").closest("li")).toHaveClass("el-rec--current");
    expect(row("Bilal Qureshi")).not.toHaveAttribute("aria-current");
    expect(callsOf("session_opened")).toEqual([{ id: "usman" }]);
    expect(row("Usman Chaudhry").closest("li")!.querySelector(".el-rec__unread")).toBeNull();
    // In the pane: Open full page, not Back.
    expect(within(pane()!).getByRole("button", { name: "Open full page" })).toHaveAttribute("aria-keyshortcuts", "Enter");
  });

  it("Enter on a row, a double-click, or Open full page opens the full page", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Bilal Qureshi"), 0);
    expect(fullPage()).toBeInTheDocument();
    expect(pane()).toBeNull();
    fireEvent.click(fullPage()!);
    await act(flushAsync);

    await press(row("Sana Malik"), 1);
    expect(fullPage()).toBeNull();
    await press(row("Sana Malik"), 2);
    expect(fullPage()).toBeInTheDocument();
    fireEvent.click(fullPage()!);
    await act(flushAsync);

    await press(row("Usman Chaudhry"));
    fireEvent.click(within(pane()!).getByRole("button", { name: "Open full page" }));
    await act(flushAsync);
    expect(fullPage()).toBeInTheDocument();
    expect(screen.getByRole("heading", { level: 1, name: /Usman Chaudhry/ })).toBeInTheDocument();
  });

  it("J and K walk the list and the pane follows; in the pane they are the recording's, not the list's", async () => {
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    await press(row("Bilal Qureshi"));
    row("Bilal Qureshi").focus();
    fireEvent.keyDown(row("Bilal Qureshi"), { key: "j" });
    await act(flushAsync);
    expect(document.activeElement).toBe(row("Usman Chaudhry"));
    expect(within(pane()!).getByRole("heading", { level: 1, name: /Usman Chaudhry/ })).toBeInTheDocument();
    fireEvent.keyDown(row("Usman Chaudhry"), { key: "k" });
    await act(flushAsync);
    expect(within(pane()!).getByRole("heading", { level: 1, name: /Bilal Qureshi/ })).toBeInTheDocument();

    const open = within(pane()!).getByRole("button", { name: "Open full page" });
    open.focus();
    fireEvent.keyDown(open, { key: "j" });
    await act(flushAsync);
    expect(document.activeElement).toBe(open);
    expect(within(pane()!).getByRole("heading", { level: 1, name: /Bilal Qureshi/ })).toBeInTheDocument();
  });

  it("Sort & display › Preview pane: Off puts the full page back, and is kept", async () => {
    const { unmount } = render(<LibraryV2 previewPane />);
    await act(flushAsync);
    expect(sortItems()).toEqual(expect.arrayContaining(["Right", "Off"]));
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Off" }));
    await act(flushAsync);
    expect(pane()).toBeNull();
    await press(row("Bilal Qureshi"));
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
    await press(row("Bilal Qureshi"));
    expect(fullPage()).toBeInTheDocument();
  });

  it("says Preview pane in Urdu, its Right as the left (بائیں): right to left the pane is on the left", async () => {
    await setLanguage("ur", { root: false });
    render(<LibraryV2 previewPane />);
    await act(flushAsync);
    expect(screen.getByRole("region", { name: "پیش منظر" })).toHaveTextContent("کوئی ریکارڈنگ چنیں");
    fireEvent.click(screen.getByRole("button", { name: "ترتیب اور انداز" }));
    const menu = screen.getByRole("menu");
    expect(menu).toHaveTextContent("پیش منظر کا حصہ");
    expect(within(menu).getByRole("menuitemradio", { name: "بائیں" })).toHaveAttribute("aria-checked", "true");
  });
});
