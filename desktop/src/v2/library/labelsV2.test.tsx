// Labels v2 on the rows (flag labels_v2, contract 2.0.0-ce): the row menu's Labels list shows each label's mark, has a
// search field and offers Create label “name” for a name no label has; ticking leaves it open; L on a row and selection
// mode's Labels open the same list; the rows show labels as chips (mark and name), three then "+N".
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem, ListItem } from "../../lib/ipc";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem } from "../../test/fixtures";
import { LibraryV2 } from "./LibraryV2";
import { searched } from "../components/Menu";
import { resetLanguageForTests, setLanguage } from "../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 10, 24, 15, 0);
const done = (preview: string, id: string) => ({ final_status: "completed", final_transcript_id: id, live_available: false, preview });
const ITEMS: LibraryItem[] = [
  makeItem("bilal", { title: "Bilal Usmani", source_app: "whatsapp", started_at: new Date(2026, 10, 24, 11).toISOString(), transcript: done("Payment terms", "t1"), labels: ["Steel"] }),
  makeItem("usman", { title: "Usman Chaudhry", source_app: "phone_call", started_at: new Date(2026, 10, 24, 9).toISOString(), transcript: done("Steel", "t2"),
    labels: ["Client", "Steel", "Urgent", "Karachi", "Q4"] }),
];
const list = (key: string, name: string, color: string | null, position: number, icon: string | null = null): ListItem => ({ key, name, color, position, count: 1, icon });
const LISTS: ListItem[] = [
  list("client", "Client", "#e15f56", 0, "flame"), list("steel", "Steel", "#458cde", 1), list("urgent", "Urgent", "#dc6718", 2),
  list("karachi", "Karachi", "#2d9a63", 3), list("q4", "Q4", null, 4),
];
const rows = () => document.querySelector(".el-lib-list") as HTMLElement;
const row = (title: string) => within(rows()).getByRole("button", { name: title });
const rowOf = (title: string) => row(title).closest("li") as HTMLElement;
const choices = (menu: HTMLElement) => within(menu).queryAllByRole("menuitemcheckbox").map((m) => m.textContent);

async function show(labels = true) {
  render(<LibraryV2 rowMenu labelsV2={labels} />);
  await act(flushAsync);
}
/** The row's menu, then its Labels list. */
async function labelsOf(title: string) {
  fireEvent.click(within(rowOf(title)).getByRole("button", { name: `More for ${title}` }));
  fireEvent.click(within(screen.getByRole("menu", { name: "Recording actions" })).getByRole("menuitem", { name: "Labels" }));
  await act(flushAsync);
  return screen.getByRole("menu", { name: "Labels" });
}

describe("labels v2 on the rows (labels_v2)", () => {
  beforeEach(() => {
    resetTauriMock();
    window.localStorage.clear();
    vi.useFakeTimers({ toFake: ["Date"] });
    vi.setSystemTime(NOW);
    Object.defineProperty(navigator, "platform", { value: "Win32", configurable: true });
    Object.assign(window, { innerWidth: 1280, innerHeight: 800 });
    respond("library_list", ITEMS);
    respond("library_refresh", ITEMS);
    respond("bin_list", { data: [] });
    respond("lists_get", LISTS);
    respond("list_clients", { data: [] });
    respondWith("sessions_bulk", (args) => (args as { ids: string[] }).ids.length);
  });
  afterEach(() => {
    vi.useRealTimers();
    Object.defineProperty(navigator, "platform", { value: "", configurable: true });
    resetLanguageForTests();
  });

  it("the Labels list has a search field first (focused), each label with its mark, ticks for those the recording carries", async () => {
    await show();
    const menu = await labelsOf("Bilal Usmani");
    const field = within(menu).getByRole("textbox", { name: "Search labels" });
    expect(document.activeElement).toBe(field);
    expect(choices(menu)).toEqual(["Client", "Steel", "Urgent", "Karachi", "Q4"]);
    expect(within(menu).getByRole("menuitemcheckbox", { name: "Steel" })).toHaveAttribute("aria-checked", "true");
    expect(within(menu).getByRole("menuitemcheckbox", { name: "Client" })).toHaveAttribute("aria-checked", "false");
    // Each label's mark in its colour (the dot while this app has no drawing for its icon), hidden from screen readers.
    const mark = within(menu).getByRole("menuitemcheckbox", { name: "Steel" }).querySelector(".el-menu__mark");
    expect(mark).toHaveAttribute("aria-hidden", "true");
    expect(mark?.querySelector(".el-label-dot.el-label--blue")).not.toBeNull();
    expect(within(menu).getByRole("menuitem", { name: "New label…" })).toBeTruthy();
  });

  it("typing keeps the labels that match (capitals ignored), and a name no label has offers Create label “name”", async () => {
    await show();
    const menu = await labelsOf("Bilal Usmani");
    const field = within(menu).getByRole("textbox", { name: "Search labels" });
    fireEvent.change(field, { target: { value: "KAR" } });
    expect(choices(menu)).toEqual(["Karachi"]);
    expect(within(menu).queryByRole("menuitem", { name: "New label…" })).toBeNull();
    fireEvent.change(field, { target: { value: "Lahore" } });
    expect(choices(menu)).toEqual([]);
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Create label “Lahore”" }));
    await act(flushAsync);
    // The new-label dialog, its name filled in; the menu is closed.
    expect(screen.queryByRole("menu")).toBeNull();
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getByRole("textbox")).toHaveValue("Lahore");
  });

  it("ticking a label labels the recording and leaves the list open for the next", async () => {
    await show();
    const menu = await labelsOf("Bilal Usmani");
    fireEvent.click(within(menu).getByRole("menuitemcheckbox", { name: "Karachi" }));
    await act(flushAsync);
    expect(callsOf("sessions_bulk").at(-1)).toMatchObject({ ids: ["bilal"], action: "label", label: "Karachi" });
    expect(screen.getByRole("menu", { name: "Labels" })).toBeTruthy();
  });

  it("keys in the field: ↓ into the list and ↑ back, Enter ticks the first match, Esc empties it then closes the list; F types", async () => {
    await show();
    const menu = await labelsOf("Bilal Usmani");
    const field = within(menu).getByRole("textbox", { name: "Search labels" });
    fireEvent.keyDown(field, { key: "ArrowDown" });
    expect(document.activeElement).toBe(within(menu).getByRole("menuitemcheckbox", { name: "Client" }));
    fireEvent.keyDown(document.activeElement as HTMLElement, { key: "ArrowUp" });
    expect(document.activeElement).toBe(field);
    // A letter the Library answers on a row (F: filters) only types here.
    fireEvent.keyDown(field, { key: "f", code: "KeyF" });
    expect(screen.queryByRole("region", { name: "Filters" })).toBeNull();
    fireEvent.change(field, { target: { value: "urg" } });
    fireEvent.keyDown(field, { key: "Enter" });
    await act(flushAsync);
    expect(callsOf("sessions_bulk").at(-1)).toMatchObject({ ids: ["bilal"], action: "label", label: "Urgent" });
    fireEvent.keyDown(field, { key: "Escape" });
    expect(field).toHaveValue("");
    expect(screen.getByRole("menu", { name: "Labels" })).toBeTruthy();
    fireEvent.keyDown(field, { key: "Escape" });
    expect(screen.queryByRole("menu", { name: "Labels" })).toBeNull();
  });

  it("L on a focused row opens the Labels list on its own, under the row's chevron, the field focused", async () => {
    await show();
    row("Bilal Usmani").focus();
    fireEvent.keyDown(row("Bilal Usmani"), { key: "l", code: "KeyL" });
    await act(flushAsync);
    const menu = screen.getByRole("menu", { name: "Labels" });
    expect(menu).toHaveClass("el-menu--row");
    expect(choices(menu)).toEqual(["Client", "Steel", "Urgent", "Karachi", "Q4"]);
    expect(document.activeElement).toBe(within(menu).getByRole("textbox", { name: "Search labels" }));
    expect(rowOf("Bilal Usmani")).toHaveClass("el-rec--menu-open");
  });

  it("selection mode's Labels opens the list under the button for every ticked recording: ticked only when all carry it", async () => {
    await show();
    fireEvent.click(row("Bilal Usmani"), { ctrlKey: true });
    fireEvent.click(row("Usman Chaudhry"));
    await act(flushAsync);
    const button = screen.getByRole("button", { name: "Labels" });
    expect(button).toHaveAttribute("aria-haspopup", "menu");
    fireEvent.click(button);
    const menu = screen.getByRole("menu", { name: "Labels" });
    expect(menu.querySelector(".el-menu__title")?.textContent).toBe("2 recordings");
    expect(within(menu).getByRole("menuitemcheckbox", { name: "Steel" })).toHaveAttribute("aria-checked", "true");
    expect(within(menu).getByRole("menuitemcheckbox", { name: "Client" })).toHaveAttribute("aria-checked", "false");
    fireEvent.click(within(menu).getByRole("menuitemcheckbox", { name: "Client" }));
    await act(flushAsync);
    expect(callsOf("sessions_bulk").at(-1)).toMatchObject({ ids: ["bilal", "usman"], action: "label", label: "Client" });
  });

  it("a row's labels are chips: mark and name, three, then +2; each still named for what it does", async () => {
    await show();
    const chips = rowOf("Usman Chaudhry").querySelectorAll(".el-rec__label--chip");
    expect([...chips].map((c) => c.querySelector(".el-rec__label-name")?.textContent)).toEqual(["Client", "Steel", "Urgent"]);
    expect(chips[0]).toHaveAccessibleName("Show only label Client");
    expect(chips[1].querySelector(".el-label-dot.el-label--blue")).not.toBeNull();
    expect(rowOf("Usman Chaudhry").querySelector(".el-rec__more-labels")?.textContent).toBe("+2");
  });

  it("without labels_v2: dots on the rows, no search field, a pick closes the list, L does nothing", async () => {
    await show(false);
    expect(rowOf("Usman Chaudhry").querySelectorAll(".el-rec__label--chip")).toHaveLength(0);
    expect(rowOf("Usman Chaudhry").querySelectorAll(".el-rec__label .el-label-dot")).toHaveLength(3);
    const menu = await labelsOf("Bilal Usmani");
    expect(within(menu).queryByRole("textbox")).toBeNull();
    fireEvent.click(within(menu).getByRole("menuitemcheckbox", { name: "Karachi" }));
    await act(flushAsync);
    expect(screen.queryByRole("menu")).toBeNull();
    row("Bilal Usmani").focus();
    fireEvent.keyDown(row("Bilal Usmani"), { key: "l", code: "KeyL" });
    expect(screen.queryByRole("menu")).toBeNull();
  });

  it("in Urdu: the field's words and Create label are the window's", async () => {
    await setLanguage("ur", { root: false });
    await show();
    fireEvent.click(rowOf("Bilal Usmani").querySelector(".el-rec__chevron") as HTMLElement);
    const actions = screen.getByRole("menu");
    fireEvent.click(within(actions).getByRole("menuitem", { name: "لیبلز" }));
    await act(flushAsync);
    const menu = screen.getByRole("menu", { name: "لیبلز" });
    const field = within(menu).getByRole("textbox", { name: "لیبلز میں تلاش کریں" });
    fireEvent.change(field, { target: { value: "لاہور" } });
    // The typed name is set apart in its own direction (an isolate) inside the Urdu words.
    expect(within(menu).getByRole("menuitem", { name: "لیبل “\u2068لاہور\u2069” بنائیں" })).toBeTruthy();
  });
});

describe("a menu's search (searched)", () => {
  const items = [
    { label: "Résumé", choice: "resume" }, { label: "Clients", choice: "clients" }, { label: "New label…", separator: true },
  ];
  it("keeps choices whose words hold the query, accents and capitals ignored; nothing else", () => {
    expect(searched(items, { label: "Search" }, "resu").map((i) => i.label)).toEqual(["Résumé"]);
    expect(searched(items, { label: "Search" }, " CLI ").map((i) => i.label)).toEqual(["Clients"]);
    expect(searched(items, { label: "Search" }, "").map((i) => i.label)).toEqual(["Résumé", "Clients", "New label…"]);
  });
  it("offers create's item when none matches, or nothing without create", () => {
    expect(searched(items, { label: "Search", create: (q) => ({ label: `Create ${q}` }) }, "zzz").map((i) => i.label)).toEqual(["Create zzz"]);
    expect(searched(items, { label: "Search" }, "zzz")).toEqual([]);
  });
});
