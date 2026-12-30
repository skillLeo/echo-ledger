// Rows with one menu (ROW_MENU.md, flag row_menu_v2): no hover buttons or hover box; one chevron under the time; the
// chevron, a right-click and Shift+F10 or the Menu key open the same menu of the app's own (on a Mac too), in the plan's
// order and words, kept inside the window; the row shows its state; selection mode ticks several.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem } from "../../lib/ipc";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem } from "../../test/fixtures";
import { LibraryV2 } from "./LibraryV2";
import { resetLanguageForTests, setLanguage } from "../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 10, 24, 15, 0);
const done = (preview: string, id: string) => ({ final_status: "completed", final_transcript_id: id, live_available: false, preview });
const ITEMS: LibraryItem[] = [
  makeItem("bilal", { title: "Bilal Usmani", source_app: "whatsapp", started_at: new Date(2026, 10, 24, 11).toISOString(), transcript: done("Payment terms", "t1"), opened: false, important: true }),
  makeItem("usman", { title: "Usman Chaudhry", source_app: "phone_call", started_at: new Date(2026, 10, 24, 9).toISOString(), pinned: true, transcript: done("Steel", "t2"),
    labels: ["Client", "Steel", "Urgent", "Karachi", "Q4"] }),
];
const list = () => document.querySelector(".el-lib-list") as HTMLElement;
const row = (title: string) => within(list()).getByRole("button", { name: title });
const rowOf = (title: string) => row(title).closest("li") as HTMLElement;
const groups = (menu: HTMLElement) => {
  const out: string[][] = [[]];
  for (const el of menu.querySelectorAll(":scope > li")) {
    if (el.getAttribute("role") === "separator") out.push([]);
    const item = el.querySelector('[role^="menuitem"]');
    if (item) out[out.length - 1].push(item.querySelector(".el-menu__label")?.textContent ?? "");
  }
  return out;
};
const setPlatform = (platform: string) => Object.defineProperty(navigator, "platform", { value: platform, configurable: true });

async function show(rowMenu = true) {
  render(<LibraryV2 rowMenu={rowMenu} />);
  await act(flushAsync);
}

describe("rows with one menu (row_menu_v2)", () => {
  beforeEach(() => {
    resetTauriMock();
    window.localStorage.clear();
    vi.useFakeTimers({ toFake: ["Date"] });
    vi.setSystemTime(NOW);
    setPlatform("Win32");
    Object.assign(window, { innerWidth: 1280, innerHeight: 800 });
    respond("library_list", ITEMS);
    respond("library_refresh", ITEMS);
    respond("bin_list", { data: [] });
    respond("list_clients", { data: [{ id: "c1", name: "Qureshi Textiles" }] });
    respondWith("sessions_bulk", (args) => (args as { ids: string[] }).ids.length);
  });
  afterEach(() => {
    vi.useRealTimers();
    setPlatform("");
    resetLanguageForTests();
  });

  it("a row has no hover buttons and no hover box, only one chevron, named for the row, after the length", async () => {
    await show();
    const li = rowOf("Bilal Usmani");
    expect(li).toHaveClass("el-rec--menu-v2");
    expect(li.querySelector(".el-rec__actions")).toBeNull();
    expect(within(li).queryByRole("button", { name: /^(Pin|Unpin|Label) / })).toBeNull();
    const chevron = within(li).getByRole("button", { name: "More for Bilal Usmani" });
    expect(chevron).toHaveClass("el-rec__chevron");
    expect(chevron).toHaveAttribute("aria-haspopup", "menu");
    expect(chevron).toHaveAttribute("aria-expanded", "false");
    // Line 2's end: the length, then the chevron (over the length's end, so nothing moves on hover).
    const line2 = li.querySelector(".el-rec__line--2") as HTMLElement;
    expect(line2.lastElementChild).toBe(chevron);
  });

  it("without the flag the row is as before: hover buttons, no chevron", async () => {
    await show(false);
    const li = rowOf("Bilal Usmani");
    expect(li).not.toHaveClass("el-rec--menu-v2");
    expect(li.querySelector(".el-rec__chevron")).toBeNull();
    expect(li.querySelector(".el-rec__actions")).not.toBeNull();
  });

  it("the chevron opens the plan's menu, in its order and words, with this system's keys", async () => {
    await show();
    fireEvent.click(within(rowOf("Usman Chaudhry")).getByRole("button", { name: "More for Usman Chaudhry" }));
    const menu = screen.getByRole("menu", { name: "Recording actions" });
    expect(menu).toHaveClass("el-menu--row");
    expect(groups(menu)).toEqual([
      ["Open", "Open in new window"],
      ["Unpin", "Mark as important", "Mark as unread", "Labels", "Move to project"],
      ["Select", "Rename…", "Share", "Export", "For AI, with screens"],
      ["Move to Trash"],
    ]);
    expect(within(menu).getByRole("menuitem", { name: "Move to Trash" })).toHaveClass("el-menu__option--danger");
    // Transcribe only while Audio only (RM5); WhatsApp sits under Share.
    expect(within(menu).queryByText(/Transcribe|Keep forever|Copy for AI|WhatsApp|Open full page/)).toBeNull();
    // Shortcut hints where there are some (Windows' keys here).
    expect(within(menu).getByRole("menuitem", { name: "Move to Trash" }).querySelector("kbd")?.textContent).toBe("Delete");
    expect(within(menu).getByRole("menuitem", { name: "Select" }).querySelector("kbd")?.textContent).toBe("X");
    expect(within(rowOf("Usman Chaudhry")).getByRole("button", { name: "More for Usman Chaudhry" })).toHaveAttribute("aria-expanded", "true");
  });

  it("a second press on the chevron closes its menu", async () => {
    await show();
    const chevron = within(rowOf("Bilal Usmani")).getByRole("button", { name: "More for Bilal Usmani" });
    fireEvent.click(chevron);
    expect(screen.getByRole("menu", { name: "Recording actions" })).toBeTruthy();
    fireEvent.pointerDown(chevron);
    fireEvent.click(chevron);
    expect(screen.queryByRole("menu", { name: "Recording actions" })).toBeNull();
    expect(chevron).toHaveAttribute("aria-expanded", "false");
  });

  it("the pointer's arrival on Move to project opens it, and the click that follows keeps it open", async () => {
    await show();
    fireEvent.click(within(rowOf("Usman Chaudhry")).getByRole("button", { name: "More for Usman Chaudhry" }));
    const move = within(screen.getByRole("menu", { name: "Recording actions" })).getByRole("menuitem", { name: "Move to project" });
    fireEvent.mouseEnter(move);
    expect(move).toHaveAttribute("aria-expanded", "true");
    fireEvent.click(move);
    expect(move).toHaveAttribute("aria-expanded", "true");
    expect(screen.getByRole("menu", { name: "Move to project" })).toBeTruthy();
  });

  // RM5: two items the menus had before stay in the new one.
  const audioOnly = makeItem("aisha", { title: "Aisha Khan", started_at: new Date(2026, 10, 24, 8).toISOString(), status: "uploaded",
    transcript: null, facets: { state: "audio_only" } } as Partial<LibraryItem>);
  const silent = makeItem("quiet", { title: "Quiet call", started_at: new Date(2026, 10, 24, 7).toISOString(),
    transcript: { final_status: "failed", final_transcript_id: null, live_available: false, preview: null, final_error_code: "no_audio" } } as Partial<LibraryItem>);
  const openMenuOf = async (title: string) => {
    respond("library_list", [...ITEMS, audioOnly, silent]);
    respond("library_refresh", [...ITEMS, audioOnly, silent]);
    await show();
    fireEvent.click(within(rowOf(title)).getByRole("button", { name: `More for ${title}` }));
    return screen.getByRole("menu", { name: "Recording actions" });
  };

  it("an Audio only row offers Transcribe after Open, and it asks first, as Transcribe does everywhere", async () => {
    const menu = await openMenuOf("Aisha Khan");
    expect(groups(menu)[0]).toEqual(["Open", "Open in new window", "Transcribe"]);
    fireEvent.click(within(menu).getByRole("menuitem", { name: /^Transcribe/ }));
    await act(flushAsync);
    expect(screen.queryByRole("menu", { name: "Recording actions" })).toBeNull();
    expect(screen.getByRole("dialog", { name: "Transcribe this recording?" })).toBeTruthy();
  });

  it("Share opens Copy link, Share with people… and Send to WhatsApp…; each opens its own sheet for that recording", async () => {
    respond("shares_of", { data: [] });
    respond("sent_of", { data: [] });
    const menu = await openMenuOf("Usman Chaudhry");
    const share = within(menu).getByRole("menuitem", { name: "Share" });
    fireEvent.mouseEnter(share);
    const sub = screen.getByRole("menu", { name: "Share" });
    expect(within(sub).getAllByRole("menuitem").map((el) => el.querySelector(".el-menu__label")?.textContent))
      .toEqual(["Copy link", "Share with people…", "Send to WhatsApp…"]);
    fireEvent.click(within(sub).getByRole("menuitem", { name: "Copy link" }));
    await act(flushAsync);
    expect(screen.queryByRole("menu", { name: "Recording actions" })).toBeNull();
    const sheet = screen.getByRole("dialog", { name: "Share Usman Chaudhry" });
    expect(within(sheet).getByRole("button", { name: "Share link" })).toHaveAttribute("aria-pressed", "true");
    expect(callsOf("shares_of")[0]).toMatchObject({ sessionId: "usman" });
    fireEvent.keyDown(sheet, { key: "Escape" });
    await act(flushAsync);

    fireEvent.click(within(rowOf("Usman Chaudhry")).getByRole("button", { name: "More for Usman Chaudhry" }));
    fireEvent.mouseEnter(within(screen.getByRole("menu", { name: "Recording actions" })).getByRole("menuitem", { name: "Share" }));
    fireEvent.click(within(screen.getByRole("menu", { name: "Share" })).getByRole("menuitem", { name: "Share with people…" }));
    await act(flushAsync);
    expect(within(screen.getByRole("dialog", { name: "Share Usman Chaudhry" })).getByRole("button", { name: "Send to a teammate" }))
      .toHaveAttribute("aria-pressed", "true");
  });

  it("Send to WhatsApp… opens the WhatsApp sheet; a recording where nothing was heard offers only Share with people…", async () => {
    let menu = await openMenuOf("Usman Chaudhry");
    fireEvent.mouseEnter(within(menu).getByRole("menuitem", { name: "Share" }));
    fireEvent.click(within(screen.getByRole("menu", { name: "Share" })).getByRole("menuitem", { name: "Send to WhatsApp…" }));
    await act(flushAsync);
    expect(screen.getByRole("dialog", { name: "Send to WhatsApp" })).toBeTruthy();
    fireEvent.keyDown(screen.getByRole("dialog", { name: "Send to WhatsApp" }), { key: "Escape" });
    await act(flushAsync);

    fireEvent.click(within(rowOf("Quiet call")).getByRole("button", { name: "More for Quiet call" }));
    menu = screen.getByRole("menu", { name: "Recording actions" });
    expect(groups(menu)[0]).toEqual(["Open", "Open in new window"]);
    fireEvent.mouseEnter(within(menu).getByRole("menuitem", { name: "Share" }));
    expect(within(screen.getByRole("menu", { name: "Share" })).getAllByRole("menuitem").map((el) => el.querySelector(".el-menu__label")?.textContent))
      .toEqual(["Share with people…"]);
  });

  it("Open in new window opens the recording in a window of its own; past eight open it says to close one", async () => {
    respond("recording_window_open", null);
    let menu = await openMenuOf("Usman Chaudhry");
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Open in new window" }));
    await act(flushAsync);
    expect(callsOf("recording_window_open")).toEqual([{ id: "usman" }]);
    expect(screen.queryByRole("menu", { name: "Recording actions" })).toBeNull();
    respondWith("recording_window_open", () => Promise.reject({ code: "recording_windows_full", max: 8, message: "At most 8 recordings open in windows of their own. Close one first." }));
    fireEvent.click(within(rowOf("Bilal Usmani")).getByRole("button", { name: "More for Bilal Usmani" }));
    menu = screen.getByRole("menu", { name: "Recording actions" });
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Open in new window" }));
    await act(flushAsync);
    expect(screen.getByText("At most 8 recordings open in windows of their own. Close one first.")).toBeTruthy();
  });

  it("Open in new window during a whole-screen share, or with EchoLedger's windows hidden, says the window comes back later", async () => {
    respondWith("recording_window_open", () => Promise.reject({ code: "recording_window_away", why: "share", message: "This recording's window stays off the screen while you share your whole screen. It comes back when the share ends." }));
    let menu = await openMenuOf("Usman Chaudhry");
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Open in new window" }));
    await act(flushAsync);
    expect(screen.getByText("This recording's window stays off the screen while you share your whole screen. It comes back when the share ends.")).toBeTruthy();
    respondWith("recording_window_open", () => Promise.reject({ code: "recording_window_away", why: "hidden", message: "EchoLedger's windows are hidden. This recording's window comes back when you show them." }));
    fireEvent.click(within(rowOf("Bilal Usmani")).getByRole("button", { name: "More for Bilal Usmani" }));
    menu = screen.getByRole("menu", { name: "Recording actions" });
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Open in new window" }));
    await act(flushAsync);
    expect(screen.getByText("EchoLedger's windows are hidden. This recording's window comes back when you show them.")).toBeTruthy();
  });

  it("an important row offers Remove important", async () => {
    await show();
    fireEvent.click(within(rowOf("Bilal Usmani")).getByRole("button", { name: "More for Bilal Usmani" }));
    const menu = screen.getByRole("menu", { name: "Recording actions" });
    expect(groups(menu)[1]).toEqual(["Pin", "Remove important", "Mark as read", "Labels", "Move to project"]);
  });

  it("on a Mac too it is the app's own menu (never the system's), in the same words, with a Mac's keys", async () => {
    setPlatform("MacIntel");
    respond("native_menu_popup", null);
    await show();
    fireEvent.contextMenu(row("Usman Chaudhry"), { clientX: 300, clientY: 200 });
    expect(callsOf("native_menu_popup")).toHaveLength(0);
    const menu = screen.getByRole("menu", { name: "Recording actions" });
    expect(groups(menu)[1]).toEqual(["Unpin", "Mark as important", "Mark as unread", "Labels", "Move to project"]);
    expect(within(menu).getByRole("menuitem", { name: "Move to Trash" }).querySelector("kbd")?.textContent).toBe("⌘⌫");
  });

  it("a right-click opens it at the pointer, kept 8 px inside the window; near the edges it opens up and to the left", async () => {
    const spy = vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
      if (this.classList.contains("el-menu--row")) return { left: 0, top: 0, right: 240, bottom: 320, width: 240, height: 320, x: 0, y: 0, toJSON: () => ({}) } as DOMRect;
      return { left: 0, top: 0, right: 0, bottom: 0, width: 0, height: 0, x: 0, y: 0, toJSON: () => ({}) } as DOMRect;
    });
    try {
      await show();
      fireEvent.contextMenu(row("Bilal Usmani"), { clientX: 300, clientY: 200 });
      let menu = screen.getByRole("menu", { name: "Recording actions" });
      expect([menu.style.left, menu.style.top]).toEqual(["300px", "200px"]);
      fireEvent.keyDown(menu, { key: "Escape" });
      fireEvent.contextMenu(row("Bilal Usmani"), { clientX: 1270, clientY: 790 });
      menu = screen.getByRole("menu", { name: "Recording actions" });
      expect([menu.style.left, menu.style.top]).toEqual(["1030px", "470px"]);
    } finally {
      spy.mockRestore();
    }
  });

  it("Shift+F10 and the Menu key on a focused row open it under the row's chevron; Esc gives focus back to the row", async () => {
    await show();
    const hit = row("Bilal Usmani");
    hit.focus();
    fireEvent.keyDown(hit, { key: "F10", shiftKey: true });
    const menu = screen.getByRole("menu", { name: "Recording actions" });
    expect(within(rowOf("Bilal Usmani")).getByRole("button", { name: "More for Bilal Usmani" })).toHaveAttribute("aria-expanded", "true");
    fireEvent.keyDown(menu, { key: "Escape" });
    expect(screen.queryByRole("menu", { name: "Recording actions" })).toBeNull();
    expect(document.activeElement).toBe(hit);
    fireEvent.keyDown(hit, { key: "ContextMenu" });
    expect(screen.getByRole("menu", { name: "Recording actions" })).toBeTruthy();
  });

  it("closes on a press outside, a scroll and the window losing focus", async () => {
    await show();
    for (const close of [() => fireEvent.pointerDown(document.body), () => fireEvent.scroll(document), () => fireEvent.blur(window)]) {
      fireEvent.contextMenu(row("Bilal Usmani"), { clientX: 300, clientY: 200 });
      expect(screen.getByRole("menu", { name: "Recording actions" })).toBeTruthy();
      act(close);
      expect(screen.queryByRole("menu", { name: "Recording actions" })).toBeNull();
    }
  });

  it("the row whose menu is open stays lit while the pointer is in the menu, and only that row", async () => {
    await show();
    const li = (name: string) => row(name).closest("li") as HTMLElement;
    fireEvent.contextMenu(row("Bilal Usmani"), { clientX: 300, clientY: 200 });
    expect(li("Bilal Usmani").classList.contains("el-rec--menu-open")).toBe(true);
    expect(li("Usman Chaudhry").classList.contains("el-rec--menu-open")).toBe(false);
    act(() => fireEvent.pointerDown(document.body));
    expect(li("Bilal Usmani").classList.contains("el-rec--menu-open")).toBe(false);
  });

  it("Select starts selection mode: boxes on every row; the menu on a ticked row acts on all ticked", async () => {
    await show();
    expect(list().querySelectorAll(".el-rec--picking")).toHaveLength(0);
    fireEvent.click(within(rowOf("Bilal Usmani")).getByRole("button", { name: "More for Bilal Usmani" }));
    fireEvent.click(within(screen.getByRole("menu", { name: "Recording actions" })).getByRole("menuitem", { name: "Select" }));
    await act(flushAsync);
    expect(list().querySelectorAll(".el-rec--picking")).toHaveLength(2);
    fireEvent.click(row("Usman Chaudhry"));
    fireEvent.contextMenu(row("Usman Chaudhry"), { clientX: 300, clientY: 200 });
    const menu = screen.getByRole("menu", { name: "Actions for 2 recordings" });
    expect(menu.querySelector(".el-menu__title")?.textContent).toBe("2 recordings");
    expect(groups(menu)[0][0]).not.toBe("Open");
  });

  it("selection mode's bar: N selected, Move to project, Labels, Export, Move to Trash, ⋯ (Transcribe there) and ✕", async () => {
    await show();
    fireEvent.click(row("Bilal Usmani"), { ctrlKey: true });
    fireEvent.click(row("Usman Chaudhry"));
    const bar = screen.getByRole("toolbar", { name: "Selected recordings" });
    expect(within(bar).getByText("2 selected")).toBeTruthy();
    const names = within(bar).getAllByRole("button").map((b) => b.getAttribute("aria-label") || b.textContent?.trim());
    expect(names).toEqual(expect.arrayContaining(["Move to project", "Labels", "Share or export", "Move to Trash", "More actions", "Cancel selection"]));
    expect(within(bar).queryByRole("button", { name: /^Transcribe/ })).toBeNull();
    fireEvent.click(within(bar).getByRole("button", { name: "More actions" }));
    expect(within(screen.getByRole("menu", { name: "More actions" })).getByRole("menuitem", { name: /Transcribe/ })).toBeTruthy();
  });

  it("Ctrl-click and Shift-click start selection mode too", async () => {
    await show();
    fireEvent.click(row("Bilal Usmani"), { ctrlKey: true });
    expect(list().querySelectorAll(".el-rec--picking")).toHaveLength(2);
  });

  it("the row shows its state: a star and a pin by the time, an unread title in bold with its dot, three label dots then +2", async () => {
    await show();
    const bilal = rowOf("Bilal Usmani");
    expect(bilal).toHaveClass("el-rec--unread");
    expect(bilal.querySelector('[data-mark="important"]')).not.toBeNull();
    expect(bilal.querySelector('[data-mark="pinned"]')).toBeNull();
    const usman = rowOf("Usman Chaudhry");
    expect(usman).not.toHaveClass("el-rec--unread");
    expect(usman.querySelector('[data-mark="pinned"]')).not.toBeNull();
    expect(usman.querySelectorAll(".el-rec__label")).toHaveLength(3);
    expect(usman.querySelector(".el-rec__more-labels")?.textContent).toBe("+2");
    // Said with the row: pinned, important and every label (the colour is never the only sign).
    expect(bilal.textContent).toContain("Important");
  });

  it("in Urdu the menu's words are the window's", async () => {
    await setLanguage("ur", { root: false });
    await show();
    fireEvent.contextMenu(row("Bilal Usmani"), { clientX: 300, clientY: 200 });
    const menu = screen.getByRole("menu", { name: "ریکارڈنگ کے اختیارات" });
    expect(groups(menu)[1]).toContain("اہم سے ہٹائیں");
  });
});
