// New project in the redesigned Projects (flag projects_v2, PROJECTS_REDESIGN.md 4): the name, the colour the name gives
// (shown while typing) or the one picked, an icon (Settings' own) or its initials, one line, Auto-file; Create project always ready, an empty name said under
// the field; Enter creates it. The colour and the line only where the server keeps them (2.0.0-cd).
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { NewProjectDialogV2 } from "./NewProjectDialog";
import { defaultColorToken } from "./looks";
import { PROJECT_ICONS } from "../labels/labelIcons";

afterEach(cleanup);

const show = (over: Partial<Parameters<typeof NewProjectDialogV2>[0]> = {}) => {
  // A 2.0.0-cd server keeps the colour and the line (looks); today's doesn't (the last test).
  const props = { rules: true, looks: true, onSubmit: vi.fn(async () => true), onClose: vi.fn(), ...over };
  render(<NewProjectDialogV2 {...props} />);
  return props;
};
const preview = () => document.querySelector(".el-pv2-settings__looks > .el-project-icon")!;

describe("New project (projects_v2)", () => {
  it("Create project is never greyed out: with no name it says so under the field and makes nothing", async () => {
    const p = show();
    const create = screen.getByRole("button", { name: "Create project" });
    expect(create).toBeEnabled();
    expect(screen.getByRole("textbox", { name: "Name" })).toHaveFocus();
    await act(async () => { fireEvent.click(create); });
    expect(screen.getByText("Give the project a name.")).toBeInTheDocument();
    expect(screen.getByRole("textbox", { name: "Name" })).toHaveAttribute("aria-invalid", "true");
    expect(p.onSubmit).not.toHaveBeenCalled();
  });

  it("the mark follows the name as it is typed: its initials on the colour the name gives, until one is picked", () => {
    show();
    fireEvent.change(screen.getByRole("textbox", { name: "Name" }), { target: { value: "Qureshi Textiles" } });
    expect(preview()).toHaveTextContent("QT");
    expect(defaultColorToken("Qureshi Textiles")).toBe("red");
    expect(preview()).toHaveClass("el-project-icon--red");
    expect(screen.getByRole("radio", { name: "Red" })).toHaveAttribute("aria-checked", "true");
    fireEvent.click(screen.getByRole("radio", { name: "Teal" }));
    fireEvent.change(screen.getByRole("textbox", { name: "Name" }), { target: { value: "Acme" } });
    expect(preview()).toHaveClass("el-project-icon--teal");
  });

  it("Enter in a field creates it with its line, its colour only when picked, and the contact to file calls from", async () => {
    const p = show();
    fireEvent.change(screen.getByRole("textbox", { name: "Name" }), { target: { value: "  Lagos Traders " } });
    fireEvent.change(screen.getByRole("textbox", { name: "What is this project?" }), { target: { value: " Palm oil imports " } });
    fireEvent.change(screen.getByRole("textbox", { name: "Auto-file calls from" }), { target: { value: " +234 803 555 0101 " } });
    await act(async () => { fireEvent.keyDown(screen.getByRole("textbox", { name: "Auto-file calls from" }), { key: "Enter" }); });
    expect(p.onSubmit).toHaveBeenCalledWith({ name: "Lagos Traders", description: "Palm oil imports", colorToken: null, icon: null, autoFileFrom: "+234 803 555 0101" });
    cleanup();
    const q = show({ rules: false });
    expect(screen.queryByRole("textbox", { name: "Auto-file calls from" })).toBeNull();
    fireEvent.change(screen.getByRole("textbox", { name: "Name" }), { target: { value: "Acme" } });
    fireEvent.click(screen.getByRole("radio", { name: "Green" }));
    await act(async () => { fireEvent.click(screen.getByRole("button", { name: "Create project" })); });
    expect(q.onSubmit).toHaveBeenCalledWith({ name: "Acme", description: null, colorToken: "green", icon: null, autoFileFrom: null });
  });

  it("on a server that doesn't keep them (before 2.0.0-cd) neither the colour nor the line is offered or sent", async () => {
    const p = show({ looks: false });
    expect(screen.queryByRole("radiogroup", { name: "Colour" })).toBeNull();
    expect(screen.queryByRole("textbox", { name: "What is this project?" })).toBeNull();
    expect(screen.queryByRole("radiogroup", { name: "Icon" })).toBeNull();
    fireEvent.change(screen.getByRole("textbox", { name: "Name" }), { target: { value: "Qureshi Textiles" } });
    // The mark still shows the initials on the colour the name gives.
    expect(preview()).toHaveClass("el-project-icon--red");
    await act(async () => { fireEvent.click(screen.getByRole("button", { name: "Create project" })); });
    expect(p.onSubmit).toHaveBeenCalledWith({ name: "Qureshi Textiles", description: null, colorToken: null, icon: null, autoFileFrom: null });
  });

  it("offers Settings' icons, starting on No icon (its initials on the colour); the one picked is drawn and sent", async () => {
    const p = show({ rules: false });
    const icons = within(screen.getByRole("radiogroup", { name: "Icon" })).getAllByRole("radio");
    expect(icons).toHaveLength(PROJECT_ICONS.length + 1);
    expect(icons[0]).toHaveAccessibleName("No icon");
    expect(icons[0]).toHaveAttribute("aria-checked", "true");
    fireEvent.change(screen.getByRole("textbox", { name: "Name" }), { target: { value: "Acme" } });
    expect(preview()).toHaveTextContent("A");
    fireEvent.click(icons[1]);
    expect(preview().querySelector("svg")).not.toBeNull();
    expect(preview().querySelector(".el-project-icon__letters")).toBeNull();
    await act(async () => { fireEvent.click(screen.getByRole("button", { name: "Create project" })); });
    expect(p.onSubmit).toHaveBeenCalledWith({ name: "Acme", description: null, colorToken: null, icon: PROJECT_ICONS[0], autoFileFrom: null });
  });

  it("a refused create keeps the dialog open to try again; Cancel closes it", async () => {
    const p = show({ onSubmit: vi.fn(async () => false) });
    fireEvent.change(screen.getByRole("textbox", { name: "Name" }), { target: { value: "Acme" } });
    await act(async () => { fireEvent.click(screen.getByRole("button", { name: "Create project" })); });
    expect(screen.getByRole("button", { name: "Create project" })).toBeEnabled();
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    expect(p.onClose).toHaveBeenCalledTimes(1);
  });
});
