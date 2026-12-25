// Settings › Labels (LABELS.md 1–4, flag labels_v2, contract 2.0.0-ce): the labels with their mark, name and how many
// recordings each is on; Edit and Delete (with its count and Undo); New label; the suggested labels added only where
// missing; and the page offered only with labels_v2 in the redesigned Settings.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { ListItem } from "../../../lib/ipc";
import { SETTINGS } from "../../../lib/settingsRegistry";
import { settingsAvailability } from "../../../views/main/SettingsView";
import { callsOf, fail, flushAsync, resetTauriMock, respond } from "../../../test/tauri";
import { LabelsPageV2 } from "./LabelsV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../../test/tauri")).eventModule);

const DEFAULTS: ListItem[] = [
  { key: "urgent", name: "Urgent", color: "#e15f56", icon: "flame", position: 0, count: 0 },
  { key: "pending", name: "Pending", color: "#b3820f", icon: "clock-hour-4", position: 1, count: 12 },
  { key: "in progress", name: "In progress", color: "#458cde", icon: "progress", position: 2, count: 0 },
  { key: "follow up", name: "Follow up", color: "#9159d6", icon: "arrow-back-up", position: 3, count: 1 },
  { key: "done", name: "Done", color: "#2d9a63", icon: "circle-check", position: 4, count: 0 },
];

const show = async () => {
  render(<LabelsPageV2 />);
  await act(flushAsync);
};
const rows = () => within(screen.getByRole("list", { name: "Your labels" })).getAllByRole("listitem");
const toast = () => screen.getByRole("status");

describe("Settings › Labels", () => {
  beforeEach(() => {
    resetTauriMock();
    window.localStorage.clear();
    respond("lists_get", DEFAULTS);
  });

  it("lists each label with its mark, its name and how many recordings it is on, and a note on the order", async () => {
    await show();
    expect(rows().map((r) => r.textContent)).toEqual([
      expect.stringContaining("Urgent0 recordings"), expect.stringContaining("Pending12 recordings"), expect.stringContaining("In progress0 recordings"),
      expect.stringContaining("Follow up1 recording"), expect.stringContaining("Done0 recordings"),
    ]);
    expect(rows()[3].querySelector(".el-label--purple")).not.toBeNull();
    expect(screen.getByText("Drag labels in the sidebar to change their order.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Edit Pending" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Delete Pending" })).toBeInTheDocument();
  });

  it("with none, it says what labels are for and adds the suggested ones", async () => {
    respond("lists_get", []);
    respond("lists_defaults", { data: DEFAULTS, added: DEFAULTS.map((l) => l.key) });
    await show();
    expect(screen.queryByRole("list", { name: "Your labels" })).toBeNull();
    expect(screen.getByText("Labels help you sort recordings.")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Add suggested labels" }));
    await act(flushAsync);
    expect(callsOf("lists_defaults")).toHaveLength(1);
    expect(rows()).toHaveLength(5);
    expect(toast()).toHaveTextContent("5 suggested labels added");
  });

  it("Restore default labels adds only the missing ones, and says when there were none to add", async () => {
    respond("lists_defaults", { data: DEFAULTS, added: [] });
    await show();
    // What it does, in whole sentences: the labels you have stay as they are.
    expect(screen.getByText(/where you don't have them\. Labels you already have stay as they are\.$/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Restore default labels" }));
    await act(flushAsync);
    expect(toast()).toHaveTextContent("You already have every suggested label.");
    // An older server says so in its own words.
    fail("lists_defaults", "Suggested labels need a newer server.");
    fireEvent.click(screen.getByRole("button", { name: "Restore default labels" }));
    await act(flushAsync);
    expect(toast()).toHaveTextContent("Suggested labels need a newer server.");
  });

  it("Edit opens the editor on the label; Save sends what changed and the row shows it", async () => {
    respond("list_update", { ...DEFAULTS[1], name: "Waiting", key: "waiting" });
    await show();
    fireEvent.click(screen.getByRole("button", { name: "Edit Pending" }));
    const dialog = screen.getByRole("dialog", { name: "Edit label" });
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Waiting" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await act(flushAsync);
    expect(callsOf("list_update")).toEqual([{ key: "pending", name: "Waiting", color: null }]);
    expect(rows()[1]).toHaveTextContent("Waiting");
    expect(toast()).toHaveTextContent("Saved");
  });

  it("New label makes one at the end", async () => {
    respond("list_create", { key: "vip", name: "VIP", color: "#dc6718", icon: null, position: 5, count: 0 });
    await show();
    fireEvent.click(screen.getByRole("button", { name: "New label" }));
    const dialog = screen.getByRole("dialog", { name: "New label" });
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "VIP" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create" }));
    await act(flushAsync);
    expect(callsOf("list_create")).toEqual([{ name: "VIP", color: "#dc6718", icon: null }]);
    expect(rows().at(-1)).toHaveTextContent("VIP");
    expect(toast()).toHaveTextContent("VIP added");
  });

  it("Delete asks with the count; the recordings stay; Undo brings the label back", async () => {
    respond("list_delete", { changed: 12, restore_until: "2026-12-25T10:01:00Z" });
    respond("list_restore", { data: DEFAULTS[1], changed: 12 });
    await show();
    fireEvent.click(screen.getByRole("button", { name: "Delete Pending" }));
    const ask = screen.getByRole("alertdialog", { name: "Delete “Pending”?" });
    expect(ask).toHaveAccessibleDescription("It's on 12 recordings. The recordings stay; only the label is removed.");
    fireEvent.click(within(ask).getByRole("button", { name: "Delete" }));
    await act(flushAsync);
    expect(callsOf("list_delete")).toEqual([{ key: "pending" }]);
    expect(rows()).toHaveLength(4);
    expect(toast()).toHaveTextContent("Pending deleted");
    fireEvent.click(within(toast()).getByRole("button", { name: "Undo" }));
    await act(flushAsync);
    expect(callsOf("list_restore")).toEqual([{ key: "pending" }]);
    expect(rows().map((r) => r.textContent?.split(/\d/)[0])).toContain("Pending");
    expect(toast()).toHaveTextContent("Pending is back");
  });

  it("is offered only with labels_v2", () => {
    const labels = SETTINGS.find((e) => e.id === "labels")!;
    expect(labels).toMatchObject({ kind: "page", page: null, requires: { labelsV2: true } });
    expect(settingsAvailability({ platform: "macos", account: true } as never)(labels)).toBe(false);
    expect(settingsAvailability({ platform: "macos", account: true, labelsV2: true } as never)(labels)).toBe(true);
  });
});
