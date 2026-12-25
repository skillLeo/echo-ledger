// The label editor (LABELS.md 3, flag labels_v2) and what its Create, Save, Delete and Undo send (contract 2.0.0-ce):
// the name's rules, the 12 presets and grey with a custom colour, the chip as it will look, Enter to save, the server's
// refusal in the dialog, only what changed sent, the delete question with its count, and Undo where the server allows it.
// The icon picker has its own tests (iconPicker.test.tsx); the drawings come from the shared list (labelIcons.test.ts).
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { ListItem } from "../../lib/ipc";
import { callsOf, fail, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { setLanguage } from "../../i18n";
import { LABEL_NAME_MAX, LabelEditor, labelNameProblem, nextPreset, type LabelFields } from "./LabelEditor";
import { deleteLabel, deleteQuestion, restoreLabel, saveLabel } from "./labelActions";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const LISTS: ListItem[] = [
  { key: "urgent", name: "Urgent", color: "#e15f56", icon: "flame", position: 0, count: 3 },
  { key: "pending", name: "Pending", color: "#b3820f", icon: "clock-hour-4", position: 1, count: 12 },
  { key: "mine", name: "Mine", color: "#123456", icon: null, position: 2, count: 0 },
];
const PRESETS = ["Red", "Orange", "Amber", "Yellow", "Lime", "Green", "Teal", "Cyan", "Blue", "Indigo", "Purple", "Pink", "Grey"];

const open = (props: Partial<Parameters<typeof LabelEditor>[0]> = {}) => {
  const onSave = vi.fn<(f: LabelFields) => Promise<void>>(async () => undefined);
  const onClose = vi.fn();
  render(<LabelEditor lists={LISTS} reserved={["All recordings", "Unread"]} onClose={onClose} onSave={onSave} {...props} />);
  const dialog = screen.getByRole("dialog");
  return { dialog, onSave, onClose, name: () => within(dialog).getByLabelText("Name") as HTMLInputElement };
};
const chip = (dialog: HTMLElement) => within(dialog).getByRole("group", { name: "Preview" }).querySelector(".el-label-chip")!;

describe("the label's name", () => {
  it("is required, at most 30 characters for a new name, and unique in any letter case; a view's name is refused", () => {
    expect(labelNameProblem("  ", LISTS, [], null)).toBe("Give the label a name.");
    expect(labelNameProblem("x".repeat(LABEL_NAME_MAX), LISTS, [], null)).toBeNull();
    expect(labelNameProblem("x".repeat(LABEL_NAME_MAX + 1), LISTS, [], null)).toBe("Use at most 30 characters.");
    expect(labelNameProblem("PENDING", LISTS, [], null)).toBe("You already have a label called Pending.");
    expect(labelNameProblem("unread", LISTS, ["Unread"], null)).toBe("unread is one of the Library's views. Choose another name.");
    // Its own name, in other capitals, is fine; an older name longer than 30 may stay as it is.
    expect(labelNameProblem("pending", LISTS, [], "Pending")).toBeNull();
    const long = "A name made before the limit came in";
    expect(labelNameProblem(long, LISTS, [], long)).toBeNull();
    // Characters, not UTF-16 units: 30 Urdu letters with marks or emoji count as written.
    expect(labelNameProblem("😀".repeat(30), LISTS, [], null)).toBeNull();
  });

  it("a new label starts with the first preset no label has (grey last), else the least used", () => {
    expect(nextPreset([])).toBe("red");
    expect(nextPreset(LISTS)).toBe("orange");
    const everyOne = ["#e15f56", "#dc6718", "#b3820f", "#c9a00c", "#6d9b1e", "#2d9a63", "#26978f", "#1d93b8", "#458cde", "#5f6bd9", "#9159d6", "#d7609c"];
    expect(nextPreset([...everyOne, ...everyOne.slice(1)].map((color) => ({ color })))).toBe("red");
  });
});

describe("the label editor", () => {
  beforeEach(() => {
    resetTauriMock();
    window.localStorage.clear();
  });
  afterEach(async () => {
    await act(() => setLanguage("en", { root: false }));
  });

  it("offers the 12 presets and grey, then a custom colour; a new label starts on the next free preset", () => {
    const { dialog } = open();
    expect(dialog).toHaveAccessibleName("New label");
    const radios = within(within(dialog).getByRole("radiogroup", { name: "Colour" })).getAllByRole("radio");
    expect(radios.map((r) => r.getAttribute("aria-label"))).toEqual([...PRESETS, "Custom colour"]);
    expect(within(dialog).getByRole("radio", { name: "Orange" })).toHaveAttribute("aria-checked", "true");
    // The icon picker offers No icon (chosen to start, so the chip shows the dot) and every icon of the shared list.
    const icons = within(within(dialog).getByRole("radiogroup", { name: "Icon" })).getAllByRole("radio");
    expect(icons).toHaveLength(1 + 201);
    expect(icons[0]).toHaveAccessibleName("No icon");
    expect(icons[0]).toHaveAttribute("aria-checked", "true");
    expect(chip(dialog).querySelector(".el-label-dot")).not.toBeNull();
  });

  it("the chip shows the name and colour as they are typed and chosen (the hint while the name is empty)", () => {
    const { dialog, name } = open();
    expect(chip(dialog)).toHaveTextContent("Label name");
    fireEvent.change(name(), { target: { value: "Suppliers" } });
    expect(chip(dialog)).toHaveTextContent("Suppliers");
    expect(chip(dialog).className).toContain("el-label--orange");
    fireEvent.click(within(dialog).getByRole("radio", { name: "Purple" }));
    expect(chip(dialog).className).toContain("el-label--purple");
    expect(within(dialog).getByRole("radio", { name: "Purple" })).toHaveAttribute("aria-checked", "true");
  });

  it("Create (or Enter in the form) sends the trimmed name, the colour as stored and no icon; a refusal shows in the dialog", async () => {
    const { dialog, name, onSave } = open();
    fireEvent.change(name(), { target: { value: "  Big   clients " } });
    fireEvent.click(within(dialog).getByRole("radio", { name: "Teal" }));
    fireEvent.submit(dialog.querySelector("form")!);
    await act(flushAsync);
    expect(onSave).toHaveBeenLastCalledWith({ name: "Big clients", color: "#26978f", icon: null });
    onSave.mockRejectedValueOnce(new Error("You have 100 labels, the most there can be."));
    fireEvent.click(within(dialog).getByRole("button", { name: "Create" }));
    await act(flushAsync);
    expect(onSave).toHaveBeenCalledTimes(2);
    expect(within(dialog).getByText("You have 100 labels, the most there can be.")).toBeInTheDocument();
    // Typing again clears it.
    fireEvent.change(name(), { target: { value: "Big clients 2" } });
    expect(within(dialog).queryByText("You have 100 labels, the most there can be.")).toBeNull();
  });

  it("a bad name is said under the field and nothing is saved", async () => {
    const { dialog, name, onSave } = open();
    fireEvent.click(within(dialog).getByRole("button", { name: "Create" }));
    await act(flushAsync);
    expect(name()).toHaveAccessibleDescription(expect.stringContaining("Give the label a name."));
    fireEvent.change(name(), { target: { value: "urgent" } });
    expect(name()).toHaveAccessibleDescription(expect.stringContaining("You already have a label called Urgent."));
    fireEvent.click(within(dialog).getByRole("button", { name: "Create" }));
    await act(flushAsync);
    expect(onSave).not.toHaveBeenCalled();
    expect(name()).toHaveAttribute("maxLength", String(LABEL_NAME_MAX));
  });

  it("a custom colour takes # and 6 hex digits (typed or picked), is drawn with its own shades, and is sent in lower case", async () => {
    const { dialog, name, onSave } = open();
    fireEvent.change(name(), { target: { value: "Own" } });
    fireEvent.click(within(dialog).getByRole("radio", { name: "Custom colour" }));
    const code = within(dialog).getByLabelText("Colour code") as HTMLInputElement;
    expect(code).toHaveAttribute("dir", "ltr");
    // It starts on the colour that was chosen.
    expect(code.value).toBe("#DC6718");
    fireEvent.change(code, { target: { value: "#12" } });
    expect(code).toHaveAccessibleDescription(expect.stringContaining("Type the colour as # and 6 digits or letters."));
    fireEvent.click(within(dialog).getByRole("button", { name: "Create" }));
    await act(flushAsync);
    expect(onSave).not.toHaveBeenCalled();
    fireEvent.change(code, { target: { value: "0A7B3C" } });
    expect(chip(dialog).className).toContain("el-label--own");
    expect((chip(dialog) as HTMLElement).style.getPropertyValue("--label-own-light-text")).toMatch(/^#[0-9A-F]{6}$/i);
    fireEvent.change(within(dialog).getByLabelText("Pick a colour"), { target: { value: "#aa00ff" } });
    expect(code.value).toBe("#AA00FF");
    fireEvent.click(within(dialog).getByRole("button", { name: "Create" }));
    await act(flushAsync);
    expect(onSave).toHaveBeenLastCalledWith({ name: "Own", color: "#aa00ff", icon: null });
  });

  it("editing starts from the label: its name, its colour (a custom one in the code field), Save", async () => {
    const { dialog, name, onSave } = open({ label: LISTS[2] });
    expect(dialog).toHaveAccessibleName("Edit label");
    expect(name().value).toBe("Mine");
    expect(within(dialog).getByRole("radio", { name: "Custom colour" })).toHaveAttribute("aria-checked", "true");
    expect((within(dialog).getByLabelText("Colour code") as HTMLInputElement).value).toBe("#123456");
    fireEvent.click(within(dialog).getByRole("radio", { name: "Green" }));
    expect(within(dialog).queryByLabelText("Colour code")).toBeNull();
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await act(flushAsync);
    expect(onSave).toHaveBeenLastCalledWith({ name: "Mine", color: "#2d9a63", icon: null });
  });

  it("every word is the window's language, and an Urdu name reads right to left", async () => {
    await act(() => setLanguage("ur", { root: false }));
    const { dialog } = open();
    const ur = (await import("../../i18n/ur.json")).default as Record<string, string>;
    const name = () => within(dialog).getByLabelText(ur.Name);
    expect(dialog).toHaveAccessibleName(ur["New label"]);
    for (const en of ["Custom colour", "Purple", "Indigo", "Cyan", "Lime", "Yellow"]) {
      expect(ur[en], en).toBeTruthy();
      expect(within(dialog).getByRole("radio", { name: ur[en] })).toBeInTheDocument();
    }
    fireEvent.change(name(), { target: { value: "زیر التوا" } });
    expect(name()).toHaveAttribute("dir", "rtl");
  });
});

describe("what Create, Save, Delete and Undo send", () => {
  beforeEach(() => {
    resetTauriMock();
    window.localStorage.clear();
  });

  it("a new label goes at the end; a change sends only what changed, and says whether recordings' labels changed", async () => {
    respond("list_create", { key: "new", name: "New", color: "#26978f", icon: null, position: 3, count: 0 });
    const made = await saveLabel({ name: "New", color: "#26978f", icon: null }, null, LISTS);
    expect(callsOf("list_create")).toEqual([{ name: "New", color: "#26978f", icon: null }]);
    expect(made.row.map((l) => l.key)).toEqual(["urgent", "pending", "mine", "new"]);

    // Nothing changed: nothing sent.
    expect((await saveLabel({ name: "Urgent", color: "#e15f56", icon: "flame" }, LISTS[0], LISTS)).saved).toBeNull();
    expect(callsOf("list_update")).toEqual([]);

    respond("list_update", { ...LISTS[0], icon: null });
    const iconOff = await saveLabel({ name: "Urgent", color: "#e15f56", icon: null }, LISTS[0], LISTS);
    // The icon taken off goes as "" (the core sends null to the server).
    expect(callsOf("list_update").at(-1)).toEqual({ key: "urgent", name: null, color: null, icon: "" });
    expect(iconOff.relabelled).toBe(false);

    respond("list_update", { ...LISTS[1], name: "Waiting", key: "waiting" });
    const renamed = await saveLabel({ name: "Waiting", color: "#b3820f", icon: "clock-hour-4" }, LISTS[1], LISTS);
    expect(callsOf("list_update").at(-1)).toEqual({ key: "pending", name: "Waiting", color: null });
    expect(renamed.relabelled).toBe(true);
    expect(renamed.row.map((l) => l.key)).toEqual(["urgent", "waiting", "mine"]);
  });

  it("the Delete question says how many recordings it is on, and that they stay", () => {
    expect(deleteQuestion(LISTS[1], 12)).toEqual({
      title: "Delete “Pending”?",
      body: "It's on 12 recordings. The recordings stay; only the label is removed.",
    });
    expect(deleteQuestion(LISTS[1], 1).body).toBe("It's on 1 recording. The recording stays; only the label is removed.");
    expect(deleteQuestion(LISTS[2], 0).body).toBe("It isn't on any recording.");
  });

  it("Undo is offered only when the server says until when; it brings the label back and reads the row again", async () => {
    respond("list_delete", { changed: 12, restore_until: "2026-12-25T10:01:00Z" });
    expect(await deleteLabel(LISTS[1])).toEqual({ undoable: true });
    respond("list_delete", { changed: 12 });
    expect(await deleteLabel(LISTS[1])).toEqual({ undoable: false });
    // A count alone, from an older core: no Undo.
    respond("list_delete", 12);
    expect(await deleteLabel(LISTS[1])).toEqual({ undoable: false });

    respond("list_restore", { data: LISTS[1], changed: 12 });
    respond("lists_get", LISTS);
    const back = await restoreLabel(LISTS[1], [LISTS[0], LISTS[2]]);
    expect(callsOf("list_restore")).toEqual([{ key: "pending" }]);
    expect(back.row.map((l) => l.key)).toEqual(["urgent", "pending", "mine"]);

    fail("list_restore", "It's too late to undo that.");
    await expect(restoreLabel(LISTS[1], LISTS)).rejects.toThrow("It's too late to undo that.");
  });
});

describe("how the label colours are drawn (v2.css)", () => {
  const css = readFileSync(join(__dirname, "../styles/v2.css"), "utf8");
  const dark = (rule: string) => css.includes(`:root[data-theme="dark"] ${rule}`) && css.includes(`:root:not([data-theme="light"]) ${rule}`);

  it("yellow's dot is ringed in its text shade and its icon takes that shade, as the tokens test allows it under 3:1", () => {
    expect(css).toContain(".el-label--yellow.el-label-dot, .el-label--yellow .el-label-dot { box-shadow: inset 0 0 0 var(--el-border-hairline) var(--label-text); }");
    expect(css).toContain(".el-label-icon.el-label--yellow { color: var(--label-text); }");
    // The dark theme's yellow is bright: its check in the picker takes the dark fill.
    expect(dark(".el-colour-picker__dot.el-label--yellow { color: var(--label-fill); }")).toBe(true);
  });

  it("the editor lays the colours out in two rows of seven, and its preview keeps a panel in the dark theme", () => {
    expect(css).toContain(".el-label-editor .el-colour-picker__options { display: grid; grid-template-columns: repeat(7, max-content); }");
    expect(PRESETS.length + 1).toBe(14);
    expect(dark(".el-label-editor__preview { background: var(--el-role-bg-surface); }")).toBe(true);
  });

  it("in Urdu a toast's action is drawn as its link (Nastaliq has no bold to tell it apart)", () => {
    expect(css).toMatch(/:lang\(ur\) \.el-toast__action\.el-button--quiet \{ text-decoration: underline;/);
  });
});
