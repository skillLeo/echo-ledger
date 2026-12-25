// The label editor's icon picker (LABELS.md 3, contract 2.0.0-ce "Icons and colours"): search over names and English
// and Urdu words, No icon first, Recent, the groups in the list's order, one tab stop with the arrow keys, the icon in
// the chip, and Recent kept on this computer. Only the icons this app draws are offered: a few stand in here.
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { ListItem } from "../../lib/ipc";
import { flushAsync, resetTauriMock } from "../../test/tauri";
import type { LabelFields } from "./LabelEditor";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const DRAWN = vi.hoisted(() => ["flame", "clock-hour-4", "progress", "circle-check", "briefcase", "user", "phone"]);
vi.mock("./labelIcons", async (importOriginal) => {
  const real = await importOriginal<typeof import("./labelIcons")>();
  const { CheckIcon } = await import("../components/icons");
  const drawn = new Set(DRAWN);
  const labelIcon = (name: string | null | undefined) => (name && drawn.has(name) ? CheckIcon : null);
  const recentIcons = () => (JSON.parse(window.localStorage.getItem("echoledger-label-icons-recent") ?? "[]") as string[]).filter((n) => drawn.has(n));
  return {
    ...real, labelIcon, recentIcons,
    drawnIcons: () => real.ICON_GROUPS.flatMap((g) => g.icons).filter((i) => drawn.has(i.name)),
  };
});

// The test setup has drawn the components already (with the real list, which draws none): the editor, the chip and
// the words are loaded again here, so they use the icons above.
let LabelEditor: typeof import("./LabelEditor").LabelEditor;
let setLanguage: typeof import("../../i18n").setLanguage;
beforeAll(async () => {
  vi.resetModules();
  ({ LabelEditor } = await import("./LabelEditor"));
  ({ setLanguage } = await import("../../i18n"));
});

const LISTS: ListItem[] = [{ key: "urgent", name: "Urgent", color: "#e15f56", icon: "flame", position: 0, count: 3 }];

const open = (label: ListItem | null = null) => {
  const onSave = vi.fn<(f: LabelFields) => Promise<void>>(async () => undefined);
  render(<LabelEditor label={label} lists={LISTS} reserved={[]} onClose={() => undefined} onSave={onSave} />);
  const dialog = screen.getByRole("dialog");
  const picker = within(dialog).getByRole("radiogroup", { name: "Icon" });
  const choices = () => within(picker).getAllByRole("radio").map((r) => r.getAttribute("aria-label"));
  const groups = () => within(picker).queryAllByRole("region").map((g) => g.getAttribute("aria-label"));
  return { dialog, picker, onSave, choices, groups };
};

describe("the icon picker", () => {
  beforeEach(() => {
    resetTauriMock();
    window.localStorage.clear();
  });
  afterEach(async () => {
    await act(() => setLanguage("en", { root: false }));
  });

  it("No icon first, then the groups in the list's order with the icons this app draws; a new label has none", () => {
    const { dialog, choices, groups } = open();
    expect(groups()).toEqual(["Status", "Work", "People", "Calls & chat"]);
    expect(choices()).toEqual(["No icon", "urgent", "pending", "in progress", "done", "work", "person", "call"]);
    expect(within(dialog).getByRole("radio", { name: "No icon" })).toHaveAttribute("aria-checked", "true");
  });

  it("choosing one shows it in the chip and saves it; Recent lists it first next time", async () => {
    const { dialog, onSave } = open();
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Calls" } });
    fireEvent.click(within(dialog).getByRole("radio", { name: "call" }));
    expect(within(dialog).getByRole("radio", { name: "call" })).toHaveAttribute("aria-checked", "true");
    const chip = within(dialog).getByRole("group", { name: "Preview" }).querySelector(".el-label-chip")!;
    expect(chip.querySelector(".el-label-chip__icon")).not.toBeNull();
    expect(chip.querySelector(".el-label-dot")).toBeNull();
    fireEvent.click(within(dialog).getByRole("button", { name: "Create" }));
    await act(flushAsync);
    expect(onSave).toHaveBeenLastCalledWith({ name: "Calls", color: "#dc6718", icon: "phone" });
  });

  it("Recent (kept on this computer, only icons drawn here) comes before the groups", () => {
    window.localStorage.setItem("echoledger-label-icons-recent", JSON.stringify(["phone", "not-drawn", "flame"]));
    const { groups, picker } = open();
    expect(groups()).toEqual(["Recent", "Status", "Work", "People", "Calls & chat"]);
    expect(within(within(picker).getByRole("region", { name: "Recent" })).getAllByRole("radio").map((r) => r.getAttribute("aria-label"))).toEqual(["call", "urgent"]);
  });

  it("editing starts on the label's icon; No icon takes it off (null)", async () => {
    const { dialog, onSave } = open(LISTS[0]);
    expect(within(dialog).getByRole("radio", { name: "urgent" })).toHaveAttribute("aria-checked", "true");
    fireEvent.click(within(dialog).getByRole("radio", { name: "No icon" }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await act(flushAsync);
    expect(onSave).toHaveBeenLastCalledWith({ name: "Urgent", color: "#e15f56", icon: null });
  });

  it("search finds icons by name and by English or Urdu words; nothing found says so", () => {
    const { dialog, choices, groups } = open();
    const search = within(dialog).getByRole("searchbox", { name: "Search icons" });
    fireEvent.change(search, { target: { value: "client" } });
    expect(groups()).toEqual(["Matches"]);
    expect(choices()).toEqual(["person"]);
    fireEvent.change(search, { target: { value: "clock" } });
    expect(choices()).toEqual(["pending"]);
    fireEvent.change(search, { target: { value: "مکمل" } });
    expect(choices()).toEqual(["done"]);
    fireEvent.change(search, { target: { value: "zebra" } });
    expect(within(dialog).getByText("No icon matches")).toBeInTheDocument();
  });

  it("is one tab stop: the chosen icon; the arrow keys move along (mirrored right to left), Home and End go to the ends", () => {
    const { picker } = open(LISTS[0]);
    const radios = () => within(picker).getAllByRole("radio");
    expect(radios().filter((r) => r.tabIndex === 0).map((r) => r.getAttribute("aria-label"))).toEqual(["urgent"]);
    fireEvent.keyDown(radios()[1], { key: "ArrowRight" });
    expect(document.activeElement).toBe(radios()[2]);
    fireEvent.keyDown(radios()[2], { key: "End" });
    expect(document.activeElement).toBe(radios().at(-1));
    fireEvent.keyDown(radios().at(-1)!, { key: "Home" });
    expect(document.activeElement).toBe(radios()[0]);
    picker.style.direction = "rtl";
    fireEvent.keyDown(radios()[2], { key: "ArrowLeft" });
    expect(document.activeElement).toBe(radios()[3]);
  });

  it("in Urdu its groups and icons are named in Urdu", async () => {
    await act(() => setLanguage("ur", { root: false }));
    const ur = (await import("../../i18n/ur.json")).default as Record<string, string>;
    render(<LabelEditor lists={LISTS} reserved={[]} onClose={() => undefined} onSave={async () => undefined} />);
    const picker = screen.getByRole("radiogroup", { name: ur.Icon });
    expect(within(picker).getAllByRole("region").map((g) => g.getAttribute("aria-label"))).toEqual([ur.Status, ur.Work, ur.People, ur["Calls & chat"]]);
    expect(within(picker).getByRole("radio", { name: "زیر التوا" })).toBeInTheDocument();
    expect(within(picker).getByRole("radio", { name: ur["No icon"] })).toBeInTheDocument();
  });
});
