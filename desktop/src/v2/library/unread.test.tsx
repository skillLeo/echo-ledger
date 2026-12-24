// UX-22's Mark as unread on the desktop (contract 2.0.0-t, DELETE /api/sessions/{id}/opened through the core's
// session_unopen): the menu says Mark as unread while a recording is read and Mark as read once every one picked is
// unread, as the web does; the row's dot and the Unread count follow at once, before any sync; the open recording
// answers ⇧⌘U / Ctrl+Shift+U too; and a refusal is said, with the dot put back as it was.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem } from "../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem } from "../../test/fixtures";
import { LibraryV2 } from "./LibraryV2";
import { runAction } from "../actions/registry";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 10, 24, 15, 0);
const done = (preview: string, id: string) => ({ final_status: "completed", final_transcript_id: id, live_available: false, preview });
const ITEMS: LibraryItem[] = [
  makeItem("bilal", { title: "Bilal Usmani", source_app: "whatsapp", started_at: new Date(2026, 10, 24, 11).toISOString(), opened: true, transcript: done("Payment terms", "t1") }),
  makeItem("usman", { title: "Usman Chaudhry", source_app: "phone_call", started_at: new Date(2026, 10, 24, 9).toISOString(), opened: false, transcript: done("Steel", "t2") }),
];
const list = () => screen.getByRole("list", { name: "Recordings" });
const row = (title: string) => within(list()).getByRole("button", { name: title });
const dotOf = (title: string) => row(title).closest("li")!.querySelector(".el-rec__unread");
const menuWords = () => [...screen.getByRole("menu", { name: "Recording actions" }).querySelectorAll('[role^="menuitem"]')].map((m) => m.querySelector(".el-menu__label")?.textContent);
const unreadCount = (onItems: ReturnType<typeof vi.fn>) => {
  const [items, read] = onItems.mock.calls.at(-1) as [LibraryItem[], ReadonlySet<string>];
  return items.filter((i) => i.opened === false && !read.has(i.id)).length;
};
const setPlatform = (platform: string) => Object.defineProperty(navigator, "platform", { value: platform, configurable: true });

describe("Mark as unread (UX-22, contract 2.0.0-t)", () => {
  beforeEach(() => {
    resetTauriMock();
    window.localStorage.clear();
    vi.useFakeTimers({ toFake: ["Date"] });
    vi.setSystemTime(NOW);
    setPlatform("Win32");
    respond("library_list", ITEMS);
    respond("library_refresh", ITEMS);
    respond("bin_list", { data: [] });
    respond("list_clients", { data: [] });
    respond("session_unopen", null);
    respond("session_opened", null);
    // A server before 2.0.0-y (the core's null for the bulk route): one request per recording, as these cases were
    // written; the cases for many below answer the bulk route.
    respond("sessions_unopened", null);
    respond("sessions_opened", null);
    respondWith("sessions_bulk", (args) => (args as { ids: string[] }).ids.length);
  });
  afterEach(() => {
    vi.useRealTimers();
    setPlatform("");
  });

  it("a read recording: Mark as unread, and its dot and the Unread count come back at once, before any sync", async () => {
    const onItems = vi.fn();
    render(<LibraryV2 onItems={onItems} />);
    await act(flushAsync);
    expect(dotOf("Bilal Usmani")).toBeNull();
    expect(dotOf("Usman Chaudhry")).not.toBeNull();
    expect(dotOf("Usman Chaudhry")).toHaveAccessibleName("Not opened yet");
    expect(unreadCount(onItems)).toBe(1);

    fireEvent.contextMenu(row("Bilal Usmani"), { clientX: 40, clientY: 60 });
    expect(menuWords()).toContain("Mark as unread");
    // The key it answers is shown, as every key the Library answers.
    expect(screen.getByRole("menuitem", { name: /Mark as unread/ })).toHaveTextContent("Ctrl+Shift+U");
    fireEvent.click(screen.getByRole("menuitem", { name: /Mark as unread/ }));
    expect(dotOf("Bilal Usmani")).not.toBeNull();
    expect(unreadCount(onItems)).toBe(2);
    await act(flushAsync);
    expect(callsOf("session_unopen")).toEqual([{ id: "bilal" }]);
    expect(callsOf("library_refresh").length).toBeLessThanOrEqual(1);
  });

  it("every one picked unread: Mark as read; the dots go", async () => {
    render(<LibraryV2 />);
    await act(flushAsync);
    fireEvent.contextMenu(row("Usman Chaudhry"), { clientX: 40, clientY: 60 });
    expect(menuWords()).toContain("Mark as read");
    expect(menuWords()).not.toContain("Mark as unread");
    fireEvent.click(screen.getByRole("menuitem", { name: /Mark as read/ }));
    expect(dotOf("Usman Chaudhry")).toBeNull();
    await act(flushAsync);
    expect(callsOf("session_opened")).toEqual([{ id: "usman" }]);
    expect(callsOf("session_unopen")).toEqual([]);
  });

  it("Ctrl+Shift+U on the focused row, and on the recording open now", async () => {
    respond("session_detail", {});
    render(<LibraryV2 />);
    await act(flushAsync);
    row("Bilal Usmani").focus();
    fireEvent.keyDown(row("Bilal Usmani"), { key: "U", ctrlKey: true, shiftKey: true });
    await act(flushAsync);
    expect(callsOf("session_unopen")).toEqual([{ id: "bilal" }]);
    expect(dotOf("Bilal Usmani")).not.toBeNull();

    // Open Usman's (it reads it), then mark the open one unread.
    fireEvent.click(row("Usman Chaudhry"));
    await act(flushAsync);
    expect(callsOf("session_opened")).toEqual([{ id: "usman" }]);
    fireEvent.keyDown(document.body, { key: "U", ctrlKey: true, shiftKey: true });
    await act(flushAsync);
    expect(callsOf("session_unopen")).toEqual([{ id: "bilal" }, { id: "usman" }]);
  });

  it("a refusal (an older server) is said, and the dot is put back as it was", async () => {
    fail("session_unopen", "Mark as unread needs a newer EchoLedger server. Ask the person who runs it to update.");
    render(<LibraryV2 />);
    await act(flushAsync);
    fireEvent.contextMenu(row("Bilal Usmani"), { clientX: 40, clientY: 60 });
    fireEvent.click(screen.getByRole("menuitem", { name: /Mark as unread/ }));
    await act(flushAsync);
    expect(dotOf("Bilal Usmani")).toBeNull();
    expect(screen.getByText(/Mark as unread needs a newer EchoLedger server/)).toBeInTheDocument();
  });

  it("a sync that lands while the server is asked, with the copy from before, never takes the dot away again", async () => {
    let answer: () => void = () => undefined;
    respondWith("session_unopen", () => new Promise<null>((resolve) => { answer = () => resolve(null); }));
    render(<LibraryV2 />);
    await act(flushAsync);
    fireEvent.contextMenu(row("Bilal Usmani"), { clientX: 40, clientY: 60 });
    fireEvent.click(screen.getByRole("menuitem", { name: /Mark as unread/ }));
    expect(dotOf("Bilal Usmani")).not.toBeNull();
    // The saved Library read again before the mark is written: Bilal still opened in it.
    await emitEvent("library:updated", 0);
    await act(flushAsync);
    expect(dotOf("Bilal Usmani")).toBeNull();
    await act(async () => { answer(); await flushAsync(); });
    expect(dotOf("Bilal Usmani")).not.toBeNull();
    expect(screen.getByText("Marked 1 recording as unread")).toBeInTheDocument();
  });

  it("a failure partway: what the server took stays, the rest is put back, and it says how many", async () => {
    respond("library_list", ITEMS.map((i) => ({ ...i, opened: true })));
    respond("library_refresh", ITEMS.map((i) => ({ ...i, opened: true })));
    respondWith("session_unopen", (args) => ((args as { id: string }).id === "usman" ? Promise.reject("The server did not answer.") : Promise.resolve(null)));
    render(<LibraryV2 />);
    await act(flushAsync);
    fireEvent.click(row("Bilal Usmani"), { ctrlKey: true });
    fireEvent.click(row("Usman Chaudhry"), { ctrlKey: true });
    fireEvent.contextMenu(row("Usman Chaudhry"), { clientX: 40, clientY: 60 });
    fireEvent.click(screen.getByRole("menuitem", { name: /Mark as unread/ }));
    await act(flushAsync);
    expect(callsOf("session_unopen").map((c) => c.id)).toEqual(["bilal", "usman"]);
    expect(dotOf("Bilal Usmani")).not.toBeNull();
    expect(dotOf("Usman Chaudhry")).toBeNull();
    expect(screen.getByText(/1 of 2 marked as unread/)).toBeInTheDocument();
  });

  // Contract 2.0.0-y: one request per 200 ids (POST or DELETE /api/sessions/opened through the core's sessions_opened
  // and sessions_unopened); an older server's answer (anything but a 200 with done: null from the core, or an error)
  // gets one request per recording, as above.
  // 450 rows drawn, picked and redrawn take 15 to 40 s here with every Call Assistant flag on, and more in the combined
  // build: the cap of 200 needs more than 400 rows to show its third request, so these tests get their own time.
  const MANY_ROWS_MS = 150_000;
  const many = Array.from({ length: 450 }, (_, n) => makeItem(`r${n}`, { title: `Call ${n}`, source_app: "zoom", started_at: new Date(2026, 10, 24, 8).toISOString(), opened: true, transcript: done("Hello", `t${n}`) }));
  const allDone = (args: unknown) => ({ done: (args as { ids: string[] }).ids, not_found: [] });
  const bar = () => screen.getByRole("toolbar", { name: "Selected recordings" });

  it("450 picked, Ctrl+Shift+U: three requests (200, 200, 50), not 450; the dots and the Unread count follow", async () => {
    respond("library_list", many);
    respond("library_refresh", many);
    respondWith("sessions_unopened", allDone);
    const onItems = vi.fn();
    render(<LibraryV2 onItems={onItems} />);
    await act(flushAsync);
    fireEvent.keyDown(document.body, { key: "a", ctrlKey: true });
    expect(within(bar()).getByRole("heading")).toHaveTextContent("450 selected");
    fireEvent.keyDown(document.body, { key: "U", ctrlKey: true, shiftKey: true });
    await act(flushAsync);
    const sent = callsOf("sessions_unopened").map((c) => c.ids as string[]);
    expect(sent.map((ids) => ids.length)).toEqual([200, 200, 50]);
    expect(sent.flat()).toEqual(many.map((i) => i.id));
    expect(callsOf("session_unopen")).toEqual([]);
    expect(unreadCount(onItems)).toBe(450);
    expect(screen.getByText("Marked 450 recordings as unread")).toBeInTheDocument();
  }, MANY_ROWS_MS);

  it("Mark all as read: one request per 200, and it says so once the answers are in", async () => {
    const unread = many.map((i) => ({ ...i, opened: false }));
    respond("library_list", unread);
    respond("library_refresh", unread);
    let answer: () => void = () => undefined;
    const waiting = new Promise<void>((resolve) => { answer = resolve; });
    respondWith("sessions_opened", async (args) => { await waiting; return allDone(args); });
    const onItems = vi.fn();
    render(<LibraryV2 onItems={onItems} />);
    await act(flushAsync);
    act(() => { runAction("view.markAllRead", { platform: "windows", kind: "place" }); });
    expect(unreadCount(onItems)).toBe(0);
    await act(flushAsync);
    expect(screen.queryByText("Marked 450 recordings as read")).toBeNull();
    await act(async () => { answer(); await flushAsync(); await flushAsync(); });
    expect(callsOf("sessions_opened").map((c) => (c.ids as string[]).length)).toEqual([200, 200, 50]);
    expect(callsOf("session_opened")).toEqual([]);
    expect(screen.getByText("Marked 450 recordings as read")).toBeInTheDocument();
  }, MANY_ROWS_MS);

  it("an id the server doesn't find leaves the selection quietly, as it was; the rest is marked", async () => {
    respond("library_list", ITEMS.map((i) => ({ ...i, opened: true })));
    respond("library_refresh", ITEMS.map((i) => ({ ...i, opened: true })));
    respondWith("sessions_unopened", () => ({ done: ["bilal"], not_found: ["usman"] }));
    const onItems = vi.fn();
    render(<LibraryV2 onItems={onItems} />);
    await act(flushAsync);
    fireEvent.click(row("Bilal Usmani"), { ctrlKey: true });
    fireEvent.click(row("Usman Chaudhry"), { ctrlKey: true });
    fireEvent.click(within(bar()).getByRole("button", { name: "More actions" }));
    const synced = callsOf("library_refresh").length;
    fireEvent.click(within(screen.getByRole("menu", { name: "More actions" })).getByRole("menuitem", { name: /Mark as unread/ }));
    await act(flushAsync);
    expect(callsOf("sessions_unopened")).toEqual([{ ids: ["bilal", "usman"] }]);
    // The Library is synced again for the one not found.
    expect(callsOf("library_refresh").length).toBeGreaterThan(synced);
    expect(within(bar()).getByRole("heading")).toHaveTextContent("1 selected");
    expect(row("Bilal Usmani")).toHaveAttribute("aria-pressed", "true");
    expect(row("Usman Chaudhry")).toHaveAttribute("aria-pressed", "false");
    expect(dotOf("Bilal Usmani")).not.toBeNull();
    expect(unreadCount(onItems)).toBe(1);
    // Usman's goes back as it was (read), and no problem is said.
    expect(dotOf("Usman Chaudhry")).toBeNull();
    expect(screen.getByText("Marked 1 recording as unread")).toBeInTheDocument();
    expect(screen.queryByText(/marked as unread ·/)).toBeNull();
  });

  it("an older server (the core's null: 405, 404, 403 on DELETE, no done): one request per recording, as before", async () => {
    respond("library_list", ITEMS.map((i) => ({ ...i, opened: true })));
    respond("library_refresh", ITEMS.map((i) => ({ ...i, opened: true })));
    render(<LibraryV2 />);
    await act(flushAsync);
    fireEvent.click(row("Bilal Usmani"), { ctrlKey: true });
    fireEvent.click(row("Usman Chaudhry"), { ctrlKey: true });
    fireEvent.keyDown(document.body, { key: "U", ctrlKey: true, shiftKey: true });
    await act(flushAsync);
    expect(callsOf("sessions_unopened")).toEqual([{ ids: ["bilal", "usman"] }]);
    expect(callsOf("session_unopen").map((c) => c.id)).toEqual(["bilal", "usman"]);
    expect(screen.getByText("Marked 2 recordings as unread")).toBeInTheDocument();
  });

  it("the server down, busy or out of reach: never one request per recording; the dots go back and it says why", async () => {
    respond("library_list", ITEMS.map((i) => ({ ...i, opened: true })));
    respond("library_refresh", ITEMS.map((i) => ({ ...i, opened: true })));
    fail("sessions_unopened", "The server is busy. Try again in a minute.");
    render(<LibraryV2 />);
    await act(flushAsync);
    fireEvent.click(row("Bilal Usmani"), { ctrlKey: true });
    fireEvent.click(row("Usman Chaudhry"), { ctrlKey: true });
    fireEvent.keyDown(document.body, { key: "U", ctrlKey: true, shiftKey: true });
    await act(flushAsync);
    expect(callsOf("sessions_unopened")).toEqual([{ ids: ["bilal", "usman"] }]);
    expect(callsOf("session_unopen")).toEqual([]);
    expect(dotOf("Bilal Usmani")).toBeNull();
    expect(dotOf("Usman Chaudhry")).toBeNull();
    expect(screen.getByText("The server is busy. Try again in a minute.")).toBeInTheDocument();
  });

  it("an older server and 450 picked: one by one for the first 200 only; those leave the selection, the rest stays picked, and it says so", async () => {
    respond("library_list", many);
    respond("library_refresh", many);
    const onItems = vi.fn();
    render(<LibraryV2 onItems={onItems} />);
    await act(flushAsync);
    fireEvent.keyDown(document.body, { key: "a", ctrlKey: true });
    fireEvent.keyDown(document.body, { key: "U", ctrlKey: true, shiftKey: true });
    await act(flushAsync);
    expect(callsOf("sessions_unopened").map((c) => (c.ids as string[]).length)).toEqual([200], "asked once");
    expect(callsOf("session_unopen").map((c) => c.id)).toEqual(many.slice(0, 200).map((i) => i.id));
    expect(unreadCount(onItems)).toBe(200);
    expect(screen.getByText("Marked 200 recordings as unread · The other 250 recordings are still selected")).toBeInTheDocument();
    expect(within(bar()).getByRole("heading")).toHaveTextContent("250 selected");
    expect(row("Call 0")).toHaveAttribute("aria-pressed", "false");
    expect(row("Call 200")).toHaveAttribute("aria-pressed", "true");
  }, MANY_ROWS_MS);

  it("the first 200 taken at once and the next answered as an older server: one by one for the next 200, the cap the same", async () => {
    respond("library_list", many);
    respond("library_refresh", many);
    let asked = 0;
    respondWith("sessions_unopened", (args) => (asked++ === 0 ? allDone(args) : null));
    const onItems = vi.fn();
    render(<LibraryV2 onItems={onItems} />);
    await act(flushAsync);
    fireEvent.keyDown(document.body, { key: "a", ctrlKey: true });
    fireEvent.keyDown(document.body, { key: "U", ctrlKey: true, shiftKey: true });
    await act(flushAsync);
    expect(callsOf("sessions_unopened").map((c) => (c.ids as string[]).length)).toEqual([200, 200], "the third chunk is not asked for many again");
    expect(callsOf("session_unopen").map((c) => c.id)).toEqual(many.slice(200, 400).map((i) => i.id));
    expect(unreadCount(onItems)).toBe(400);
    expect(screen.getByText("Marked 400 recordings as unread · The other 50 recordings are still selected")).toBeInTheDocument();
    expect(within(bar()).getByRole("heading")).toHaveTextContent("50 selected");
  }, MANY_ROWS_MS);

  it("one by one and one fails partway: what was done stays marked, the rest goes back, and it says how many of 450", async () => {
    respond("library_list", many);
    respond("library_refresh", many);
    let asked = 0;
    respondWith("sessions_unopened", (args) => (asked++ === 0 ? allDone(args) : null));
    respondWith("session_unopen", (args) => ((args as { id: string }).id === "r300" ? Promise.reject("The server did not answer.") : Promise.resolve(null)));
    const onItems = vi.fn();
    render(<LibraryV2 onItems={onItems} />);
    await act(flushAsync);
    fireEvent.keyDown(document.body, { key: "a", ctrlKey: true });
    fireEvent.keyDown(document.body, { key: "U", ctrlKey: true, shiftKey: true });
    await act(flushAsync);
    expect(callsOf("session_unopen").map((c) => c.id)).toEqual(many.slice(200, 301).map((i) => i.id));
    const [shown, read] = onItems.mock.calls.at(-1) as [LibraryItem[], ReadonlySet<string>];
    const unreadIds = shown.filter((i) => i.opened === false && !read.has(i.id)).map((i) => i.id);
    expect(unreadIds).toEqual(many.slice(0, 300).map((i) => i.id));
    expect(screen.getByText(/^300 of 450 marked as unread · /)).toBeInTheDocument();
  }, MANY_ROWS_MS);

  it("450 picked: the selection bar's More and a right-click still offer Mark as unread, one request per 200", async () => {
    respond("library_list", many);
    respond("library_refresh", many);
    respondWith("sessions_unopened", allDone);
    render(<LibraryV2 />);
    await act(flushAsync);
    fireEvent.keyDown(document.body, { key: "a", ctrlKey: true });
    expect(bar()).toHaveTextContent("Over 200: only Mark as read or unread. Unselect 250 for the rest");
    fireEvent.click(within(bar()).getByRole("button", { name: "More actions" }));
    const more = screen.getByRole("menu", { name: "More actions" });
    expect(within(more).getAllByRole("menuitem").map((m) => m.querySelector(".el-menu__label")?.textContent ?? m.textContent)).toEqual(["Mark as unread", "Over 200: only Mark as read or unread. Unselect 250 for the rest"]);
    fireEvent.click(within(more).getByRole("menuitem", { name: /^Mark as unread/ }));
    await act(flushAsync);
    expect(callsOf("sessions_unopened").map((c) => (c.ids as string[]).length)).toEqual([200, 200, 50]);
    expect(screen.getByText("Marked 450 recordings as unread")).toBeInTheDocument();

    // Every one unread now: a right-click on a picked row offers Mark as read, above the limit's line.
    respondWith("sessions_opened", allDone);
    fireEvent.contextMenu(row("Call 0"), { clientX: 40, clientY: 60 });
    const menu = screen.getByRole("menu", { name: "Actions for 450 recordings" });
    expect(within(menu).getAllByRole("menuitem").map((m) => m.querySelector(".el-menu__label")?.textContent ?? m.textContent)).toEqual(["Mark as read", "Over 200: only Mark as read or unread. Unselect 250 for the rest"]);
    fireEvent.click(within(menu).getByRole("menuitem", { name: /^Mark as read/ }));
    await act(flushAsync);
    expect(callsOf("sessions_opened").map((c) => (c.ids as string[]).length)).toEqual([200, 200, 50]);
  }, MANY_ROWS_MS);

  it("every one the server doesn't find: they leave the selection, the Library is synced so they drop out, and it says so", async () => {
    // Both went to the bin on another device: the server doesn't find them, and the next sync leaves them out.
    let gone = false;
    respond("library_list", ITEMS.map((i) => ({ ...i, opened: true })));
    respondWith("library_refresh", () => (gone ? [] : ITEMS.map((i) => ({ ...i, opened: true }))));
    respondWith("sessions_unopened", (args) => {
      gone = true;
      return { done: [], not_found: (args as { ids: string[] }).ids };
    });
    render(<LibraryV2 />);
    await act(flushAsync);
    fireEvent.click(row("Bilal Usmani"), { ctrlKey: true });
    fireEvent.click(row("Usman Chaudhry"), { ctrlKey: true });
    const synced = callsOf("library_refresh").length;
    fireEvent.keyDown(document.body, { key: "U", ctrlKey: true, shiftKey: true });
    await act(flushAsync);
    expect(callsOf("library_refresh").length).toBeGreaterThan(synced);
    expect(screen.queryByRole("button", { name: "Bilal Usmani" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Usman Chaudhry" })).toBeNull();
    expect(screen.queryByRole("toolbar", { name: "Selected recordings" })).toBeNull();
    expect(screen.getByText("2 recordings are no longer in your Library")).toBeInTheDocument();
  });
});
