// The sidebar's Labels with labels_v2 (LABELS.md 2–4, contract 2.0.0-ce): each label's mark, its menu with Edit label…
// (the editor) in place of Rename… and Colour ›, Delete saying how many recordings it is on with Undo where the server
// allows it, dragging to reorder, the empty state, and New label… from a recording opening the editor. Without the
// flag the section is as before (lists.test.tsx).
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { useState } from "react";
import type { LibraryItem, ListItem } from "../../lib/ipc";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem } from "../../test/fixtures";
import { LibraryV2 } from "./LibraryV2";
import { LibraryNav } from "./LibraryNav";
import { NewLabelFor } from "./lists";
import { CustomLabelColours } from "../components";
import { libraryViewCounts, prepare } from "./facets";
import { ALL_SCOPE, scopeKey, type LibraryScope } from "./scope";
import { resetSyncClock, syncLibrary } from "./syncClock";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const at = (day: number, hour: number) => new Date(2026, 10, day, hour).toISOString();
const ITEMS: LibraryItem[] = [
  makeItem("bilal", { title: "Bilal Usmani", started_at: at(17, 11), labels: ["Clients"], opened: false }),
  makeItem("ayesha", { title: "Ayesha call", started_at: at(17, 10), labels: ["clients", "Home"], opened: true }),
  makeItem("usman", { title: "Usman Chaudhry", started_at: at(17, 9), opened: false }),
];
const LISTS: ListItem[] = [
  { key: "clients", name: "Clients", color: "#26978f", icon: "user", position: 0, count: 2 },
  { key: "home", name: "Home", color: "#9159d6", icon: null, position: 1, count: 1 },
  { key: "family", name: "Family", color: "#123456", position: 2, count: 0 },
];

type Notice = { text: string; action?: { label: string; run: () => void } };

/** The sidebar and the Library as MainApp joins them with labels_v2 on; the toast's action is a button here. */
function App() {
  const [scope, setScope] = useState<LibraryScope>(ALL_SCOPE);
  const [request, setRequest] = useState<{ scope: LibraryScope; seq: number } | null>(null);
  const [seen, setSeen] = useState<{ items: readonly LibraryItem[]; read: ReadonlySet<string> } | null>(null);
  const [notice, setNotice] = useState<Notice | null>(null);
  const facts = seen ? prepare(seen.items, { read: seen.read }) : null;
  const labelCounts: Record<string, number> = {};
  for (const f of facts?.facts ?? []) for (const key of f.values.labels) labelCounts[key] = (labelCounts[key] ?? 0) + 1;
  const open = (next: LibraryScope) => {
    setScope(next);
    setRequest((r) => ({ scope: next, seq: (r?.seq ?? 0) + 1 }));
  };
  return (
    <CustomLabelColours.Provider value>
      <nav aria-label="Main">
        <LibraryNav labelsV2 current={scopeKey(scope)} counts={facts ? libraryViewCounts(facts.facts) : null} labelCounts={labelCounts} onScope={open}
          onNewView={() => undefined} say={(text, action) => setNotice({ text, action })} onLibraryChanged={() => void syncLibrary().catch(() => undefined)} />
      </nav>
      <div role="status" aria-label="Notices">
        {notice?.text}
        {notice?.action && <button type="button" onClick={() => { notice.action!.run(); setNotice(null); }}>{notice.action.label}</button>}
      </div>
      <LibraryV2 scopeRequest={request} onScope={setScope} onItems={(items, read) => setSeen({ items, read })} />
    </CustomLabelColours.Provider>
  );
}

const nav = () => within(screen.getByRole("navigation", { name: "Main" }));
const labels = () => within(nav().getByRole("list", { name: "Labels" }));
const labelRows = () => labels().getAllByRole("button").filter((b) => !b.className.includes("el-nav-row__more")).map((b) => b.getAttribute("aria-label") ?? b.textContent);
const label = (name: string) => labels().getByRole("button", { name: new RegExp(`^${name}, `) });
const menuItem = (name: string | RegExp) => screen.getByRole("menuitem", { name });
const menuItems = () => [...screen.getAllByRole("menu")[0].querySelectorAll(':scope > li [role^="menuitem"]')].map((i) => i.querySelector(".el-menu__label")?.textContent ?? i.textContent);
const notices = () => within(screen.getByRole("status", { name: "Notices" }));

describe("the sidebar's labels with labels_v2", () => {
  beforeEach(() => {
    resetTauriMock();
    resetSyncClock();
    window.localStorage.clear();
    respond("library_list", ITEMS);
    respond("library_refresh", ITEMS);
    respond("library_folder", []);
    respond("bin_list", { data: [] });
    respond("lists_get", LISTS);
    respondWith("sessions_bulk", (args) => (args as { ids: string[] }).ids.length);
  });
  afterEach(() => {
    document.documentElement.dir = "";
  });
  const show = async () => {
    render(<App />);
    await act(flushAsync);
  };

  it("each label has its mark in its colour (its icon, or its dot without one), its name and its count", async () => {
    await show();
    expect(labelRows()).toEqual(["Clients, 2", "Home, 1", "Family, 0"]);
    expect(label("Clients").querySelector(".el-label-icon.el-label--teal svg")).not.toBeNull();
    expect(label("Clients").querySelector(".el-label-dot")).toBeNull();
    expect(label("Home").querySelector(".el-label-dot.el-label--purple")).not.toBeNull();
    // A custom colour is drawn as chosen, with its shades.
    const own = label("Family").querySelector<HTMLElement>(".el-label-dot.el-label--own")!;
    expect(own).not.toBeNull();
    expect(own.style.getPropertyValue("--label-own-dark-dot")).toMatch(/^#[0-9A-F]{6}$/i);
    expect(labels().getByRole("button", { name: "More for Clients" })).toBeInTheDocument();
  });

  it("a label's menu has Edit label… in place of Rename… and Colour; Move up and down where it can go", async () => {
    await show();
    fireEvent.contextMenu(label("Clients"));
    expect(menuItems()).toEqual(["Show recordings", "Edit label…", "Move down", "Delete label…"]);
    fireEvent.keyDown(screen.getByRole("menu"), { key: "Escape" });
    fireEvent.click(labels().getByRole("button", { name: "More for Home" }));
    expect(menuItems()).toEqual(["Show recordings", "Edit label…", "Move up", "Move down", "Delete label…"]);
  });

  it("Edit label… opens the editor on the label; Save sends only what changed and the row shows it", async () => {
    respond("list_update", { ...LISTS[0], color: "#d7609c" });
    await show();
    fireEvent.contextMenu(label("Clients"));
    fireEvent.click(menuItem("Edit label…"));
    const dialog = screen.getByRole("dialog", { name: "Edit label" });
    expect(within(dialog).getByLabelText("Name")).toHaveValue("Clients");
    expect(within(dialog).getByRole("radio", { name: "Teal" })).toHaveAttribute("aria-checked", "true");
    fireEvent.click(within(dialog).getByRole("radio", { name: "Pink" }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await act(flushAsync);
    // Its icon (one this app doesn't draw yet) is kept: only the colour goes.
    expect(callsOf("list_update")).toEqual([{ key: "clients", name: null, color: "#d7609c" }]);
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(label("Clients").querySelector(".el-label--pink")).not.toBeNull();
    expect(notices().getByText("Saved")).toBeInTheDocument();
  });

  it("Delete says how many recordings it is on; Undo brings it back for as long as the server keeps it", async () => {
    respond("list_delete", { changed: 2, restore_until: "2026-12-25T10:01:00Z" });
    respond("list_restore", { data: LISTS[0], changed: 2 });
    await show();
    fireEvent.contextMenu(label("Clients"));
    fireEvent.click(menuItem("Delete label…"));
    const ask = screen.getByRole("alertdialog", { name: "Delete “Clients”?" });
    expect(ask).toHaveTextContent("It's on 2 recordings. The recordings stay; only the label is removed.");
    fireEvent.click(within(ask).getByRole("button", { name: "Delete" }));
    await act(flushAsync);
    expect(callsOf("list_delete")).toEqual([{ key: "clients" }]);
    expect(labelRows()).toEqual(["Home, 1", "Family, 0"]);
    expect(notices().getByText(/Clients deleted/)).toBeInTheDocument();
    fireEvent.click(notices().getByRole("button", { name: "Undo" }));
    await act(flushAsync);
    expect(callsOf("list_restore")).toEqual([{ key: "clients" }]);
    expect(labelRows()).toEqual(["Clients, 2", "Home, 1", "Family, 0"]);
    expect(notices().getByText("Clients is back")).toBeInTheDocument();
  });

  it("a server that can't bring a label back offers no Undo", async () => {
    respond("list_delete", { changed: 0 });
    await show();
    fireEvent.contextMenu(label("Family"));
    fireEvent.click(menuItem("Delete label…"));
    const ask = screen.getByRole("alertdialog", { name: "Delete “Family”?" });
    expect(ask).toHaveTextContent("It isn't on any recording.");
    fireEvent.click(within(ask).getByRole("button", { name: "Delete" }));
    await act(flushAsync);
    expect(notices().getByText(/Family deleted/)).toBeInTheDocument();
    expect(notices().queryByRole("button", { name: "Undo" })).toBeNull();
  });

  it("a label dragged to another place moves there; the press that ends the drag doesn't open it", async () => {
    respondWith("lists_order", (args) => (args as { keys: string[] }).keys.map((key) => LISTS.find((l) => l.key === key)!));
    await show();
    const rowOf = (name: string) => label(name).closest("li")!;
    const drag = (from: HTMLElement, to: HTMLElement) => {
      document.elementFromPoint = vi.fn(() => to) as typeof document.elementFromPoint;
      fireEvent.pointerDown(from, { button: 0, clientX: 10, clientY: 10, buttons: 1 });
      fireEvent.pointerMove(window, { clientX: 10, clientY: 40, buttons: 1 });
      expect(to).toHaveClass("el-nav-row--drop");
      fireEvent.pointerUp(window, { clientX: 10, clientY: 40 });
      fireEvent.click(from.querySelector("button")!);
    };
    drag(rowOf("Family"), rowOf("Clients"));
    await act(flushAsync);
    expect(callsOf("lists_order").at(-1)).toEqual({ keys: ["family", "clients", "home"] });
    expect(labelRows()).toEqual(["Family, 0", "Clients, 2", "Home, 1"]);
    expect(label("Family")).not.toHaveAttribute("aria-current");
    // Onto the end of the list: last.
    const end = labels().getAllByRole("listitem", { hidden: true }).at(-1)!;
    expect(end).toHaveClass("el-nav-row--end");
    drag(rowOf("Family"), end);
    await act(flushAsync);
    expect(callsOf("lists_order").at(-1)).toEqual({ keys: ["clients", "home", "family"] });
  });

  it("with no labels it says what they are for, and New label opens the editor; Create sends the name, colour and icon", async () => {
    respond("lists_get", []);
    respond("list_create", { key: "suppliers", name: "Suppliers", color: "#e15f56", icon: null, position: 0, count: 0 });
    await show();
    expect(nav().queryByRole("list", { name: "Labels" })).toBeNull();
    expect(nav().getByText("Labels help you sort recordings.")).toBeInTheDocument();
    const add = nav().getAllByRole("button", { name: "New label" });
    fireEvent.click(add.at(-1)!);
    const dialog = screen.getByRole("dialog", { name: "New label" });
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Suppliers" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create" }));
    await act(flushAsync);
    expect(callsOf("list_create")).toEqual([{ name: "Suppliers", color: "#e15f56", icon: null }]);
    expect(labelRows()).toEqual(["Suppliers, 0"]);
    expect(label("Suppliers")).toHaveAttribute("aria-current", "page");
  });

  it("New label… from a recording opens the editor with the typed name; the new label is then given to the recordings", async () => {
    respond("list_create", { key: "vip", name: "VIP", color: "#e15f56", icon: null, position: 3, count: 0 });
    const onMade = vi.fn();
    render(<NewLabelFor labelsV2 ids={["bilal"]} name="VIP" onClose={() => undefined} onMade={onMade} />);
    await act(flushAsync);
    const dialog = screen.getByRole("dialog", { name: "New label" });
    expect(within(dialog).getByLabelText("Name")).toHaveValue("VIP");
    fireEvent.click(within(dialog).getByRole("button", { name: "Create" }));
    await act(flushAsync);
    // Teal and purple are taken (and a custom colour): red is the first free preset.
    expect(callsOf("list_create")).toEqual([{ name: "VIP", color: "#e15f56", icon: null }]);
    expect(onMade).toHaveBeenCalledWith(expect.objectContaining({ key: "vip" }), ["bilal"]);
  });
});
