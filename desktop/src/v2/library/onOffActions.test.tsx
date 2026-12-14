// PIN-01 (docs/PLAN_BUGS_PILL.md 6): an on/off action says and draws what a press will do. A pinned recording offers
// "Unpin" with the pin slashed (its hover button and tooltip, the right-click menu, the recording page's menu, the
// selection bar's ⋮); an unpinned one "Pin" with the plain pin. The same for Mark as important ↔ Not important (the
// star slashed), Mark as unread ↔ Mark as read, and Keep forever ↔ Delete with plan.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem } from "../../lib/ipc";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem } from "../../test/fixtures";
import { LibraryV2 } from "./LibraryV2";
import { resetLanguageForTests, setLanguage, t } from "../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 10, 24, 15, 0);
const done = (preview: string, id: string) => ({ final_status: "completed", final_transcript_id: id, live_available: false, preview });
const ITEMS: LibraryItem[] = [
  makeItem("bilal", { title: "Bilal Qureshi", source_app: "whatsapp", started_at: new Date(2026, 10, 24, 11).toISOString(), transcript: done("Payment terms", "t1") }),
  makeItem("usman", {
    title: "Usman Chaudhry", source_app: "phone_call", started_at: new Date(2026, 10, 24, 9).toISOString(), transcript: done("Steel", "t2"),
    pinned: true, important: true, keep: true,
  }),
];
const row = (title: string) => within(screen.getByRole("list", { name: "Recordings" })).getByRole("button", { name: title });
/** The glyph's slash (Lucide's "off" icons): the line corner to corner. */
const slashed = (el: Element) => !!el.querySelector('svg path[d="m2 2 20 20"]');
/** An item of an open menu by its words, and what it draws. */
const item = (menu: HTMLElement, words: string) => within(menu).getByRole("menuitem", { name: new RegExp(`^${words}`) });
const labels = (menu: HTMLElement) => [...menu.querySelectorAll('[role^="menuitem"]')].map((m) => m.querySelector(".el-menu__label")?.textContent);

async function show() {
  render(<LibraryV2 />);
  await act(flushAsync);
}

describe("PIN-01: on/off actions say and draw what they will do", () => {
  beforeEach(() => {
    resetTauriMock();
    window.localStorage.clear();
    vi.useFakeTimers({ toFake: ["Date"] });
    vi.setSystemTime(NOW);
    Object.defineProperty(navigator, "platform", { value: "Win32", configurable: true });
    respond("library_list", ITEMS);
    respond("library_refresh", ITEMS);
    respond("bin_list", { data: [] });
    respond("list_clients", { data: [] });
    respond("session_detail", { playback_url: null });
    respond("transcript_detail", { id: "t2", kind: "final", provider: "x", status: "completed", language: "en", text: null, segments: [] });
    respondWith("sessions_bulk", (args) => (args as { ids: string[] }).ids.length);
  });
  afterEach(() => {
    vi.useRealTimers();
    resetLanguageForTests();
    Object.defineProperty(navigator, "platform", { value: "", configurable: true });
  });

  it("a row's hover button: Unpin with the slashed pin on a pinned recording, Pin with the plain pin on another", async () => {
    await show();
    const unpin = screen.getByRole("button", { name: "Unpin Usman Chaudhry" });
    expect(unpin).toHaveAttribute("title", "Unpin");
    expect(slashed(unpin)).toBe(true);
    const pin = screen.getByRole("button", { name: "Pin Bilal Qureshi" });
    expect(pin).toHaveAttribute("title", "Pin");
    expect(slashed(pin)).toBe(false);
    fireEvent.click(unpin);
    await act(flushAsync);
    expect(callsOf("sessions_bulk")).toEqual([{ ids: ["usman"], action: "unpin", clientId: null, label: null }]);
  });

  it("the right-click menu: Unpin and Not important slashed on a pinned, important one; Pin and Mark as important plain on another", async () => {
    await show();
    fireEvent.contextMenu(row("Usman Chaudhry"), { clientX: 40, clientY: 60 });
    let menu = screen.getByRole("menu", { name: "Recording actions" });
    expect(labels(menu)).toEqual(expect.arrayContaining(["Unpin", "Not important"]));
    expect(labels(menu)).not.toContain("Pin");
    expect(slashed(item(menu, "Unpin"))).toBe(true);
    expect(slashed(item(menu, "Not important"))).toBe(true);
    // An action, not a tick: Not important is a plain item.
    expect(within(menu).queryByRole("menuitemcheckbox", { name: /important/ })).toBeNull();
    fireEvent.click(item(menu, "Not important"));
    await act(flushAsync);
    expect(callsOf("sessions_bulk").at(-1)).toEqual({ ids: ["usman"], action: "unimportant", clientId: null, label: null });

    fireEvent.contextMenu(row("Bilal Qureshi"), { clientX: 40, clientY: 60 });
    menu = screen.getByRole("menu", { name: "Recording actions" });
    expect(slashed(item(menu, "Pin"))).toBe(false);
    expect(slashed(item(menu, "Mark as important"))).toBe(false);
  });

  it("the selection bar's ⋮: Unpin and Delete with plan slashed for a pinned, kept one, and no Pin or Keep forever", async () => {
    await show();
    fireEvent.click(row("Usman Chaudhry"), { metaKey: true });
    fireEvent.click(within(screen.getByRole("toolbar", { name: "Selected recordings" })).getByRole("button", { name: "More actions" }));
    const menu = screen.getByRole("menu", { name: "More actions" });
    expect(labels(menu)).toEqual(expect.arrayContaining(["Unpin", "Not important", "Delete with plan"]));
    expect(labels(menu)).not.toContain("Pin");
    expect(labels(menu)).not.toContain("Keep forever");
    expect(slashed(item(menu, "Unpin"))).toBe(true);
    expect(slashed(item(menu, "Not important"))).toBe(true);
    expect(slashed(item(menu, "Delete with plan"))).toBe(true);
    fireEvent.click(item(menu, "Delete with plan"));
    await act(flushAsync);
    expect(callsOf("sessions_bulk").at(-1)).toEqual({ ids: ["usman"], action: "unkeep", clientId: null, label: null });
  });

  it.each([
    ["Usman Chaudhry", "Unpin", "Delete with plan", true],
    ["Bilal Qureshi", "Pin", "Keep forever", false],
  ])("the recording page's menu for %s: %s and %s", async (title, pin, keep, off) => {
    await show();
    fireEvent.click(row(title));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Recording actions" }));
    const menu = screen.getByRole("menu", { name: "Recording actions" });
    expect(slashed(item(menu, pin))).toBe(off);
    expect(slashed(item(menu, keep))).toBe(off);
    expect(labels(menu)).not.toContain(off ? "Pin" : "Unpin");
    expect(labels(menu)).not.toContain(off ? "Keep forever" : "Delete with plan");
  });

  it("in Urdu: Not important is اب اہم نہیں, Mark as important اہم نشان لگائیں, Delete with plan as the phone says it", async () => {
    resetLanguageForTests();
    await setLanguage("ur", { root: false });
    await show();
    const row = (title: string) => within(document.querySelector(".el-lib-list") as HTMLElement).getByRole("button", { name: title });
    fireEvent.contextMenu(row("Usman Chaudhry"), { clientX: 40, clientY: 60 });
    let menu = screen.getByRole("menu");
    expect(labels(menu)).toEqual(expect.arrayContaining(["پن ہٹائیں", "اب اہم نہیں"]));
    expect(slashed(item(menu, "اب اہم نہیں"))).toBe(true);
    fireEvent.keyDown(menu, { key: "Escape" });
    fireEvent.contextMenu(row("Bilal Qureshi"), { clientX: 40, clientY: 60 });
    menu = screen.getByRole("menu");
    expect(labels(menu)).toContain("اہم نشان لگائیں");
    fireEvent.keyDown(menu, { key: "Escape" });
    fireEvent.click(row("Usman Chaudhry"), { metaKey: true });
    fireEvent.click(within(screen.getByRole("toolbar", { name: t("Selected recordings") })).getByRole("button", { name: t("More actions") }));
    const more = screen.getByRole("menu", { name: t("More actions") });
    expect(labels(more)).toEqual(expect.arrayContaining(["اب اہم نہیں", "پلان کے مطابق حذف ہونے دیں"]));
  });
  it("a mixed selection offers both Mark as important and Not important, in the bar's ⋮ and the right-click menu", async () => {
    await show();
    fireEvent.click(row("Usman Chaudhry"), { metaKey: true });
    fireEvent.click(row("Bilal Qureshi"), { metaKey: true });
    fireEvent.click(within(screen.getByRole("toolbar", { name: "Selected recordings" })).getByRole("button", { name: "More actions" }));
    let menu = screen.getByRole("menu", { name: "More actions" });
    expect(labels(menu)).toEqual(expect.arrayContaining(["Mark as important", "Not important", "Pin", "Unpin"]));
    expect(slashed(item(menu, "Not important"))).toBe(true);
    expect(slashed(item(menu, "Mark as important"))).toBe(false);
    fireEvent.click(item(menu, "Not important"));
    await act(flushAsync);
    const last = callsOf("sessions_bulk").at(-1) as { ids: string[]; action: string };
    expect(last.action).toBe("unimportant");
    expect([...last.ids].sort()).toEqual(["bilal", "usman"]);

    // Both still picked: a right-click on one of them is the selection's menu.
    fireEvent.contextMenu(row("Bilal Qureshi"), { clientX: 40, clientY: 60 });
    menu = screen.getByRole("menu", { name: "Actions for 2 recordings" });
    expect(labels(menu)).toEqual(expect.arrayContaining(["Mark as important", "Not important"]));
    fireEvent.click(item(menu, "Mark as important"));
    await act(flushAsync);
    expect((callsOf("sessions_bulk").at(-1) as { action: string }).action).toBe("important");
  });

  it.each([
    ["Usman Chaudhry", "Delete with plan", "unkeep", "Will be deleted with your plan"],
    ["Bilal Qureshi", "Keep forever", "keep", "Kept forever"],
  ])("the recording page's %s: %s sends %s and says %s", async (title, words, action, toast) => {
    await show();
    fireEvent.click(row(title));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Recording actions" }));
    fireEvent.click(item(screen.getByRole("menu", { name: "Recording actions" }), words));
    await act(flushAsync);
    expect(callsOf("sessions_bulk").at(-1)).toEqual({ ids: [title === "Usman Chaudhry" ? "usman" : "bilal"], action, clientId: null, label: null });
    expect(screen.getByRole("status", { name: "Notifications" })).toHaveTextContent(toast);
  });
});
