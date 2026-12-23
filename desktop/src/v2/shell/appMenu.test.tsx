// PARITY 46: Windows' menu button at the start of the title row: every command of the Mac's menu bar in one menu, opened
// by a press, by Alt alone or by F10; its edit commands act on the field that had the focus; Quit is the tray's Quit.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { AppMenu, isTextField, listenToMenuKeys } from "./AppMenu";
import { TitleRow } from "./TitleRow";
import { callsOf, resetTauriMock } from "../../test/tauri";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
const win = vi.hoisted(() => ({ minimize: vi.fn(async () => undefined), toggleMaximize: vi.fn(async () => undefined), close: vi.fn(async () => undefined) }));
vi.mock("@tauri-apps/api/window", () => ({
  getCurrentWindow: () => ({ ...win, isFullscreen: async () => false, setFullscreen: async () => undefined }),
}));

const flush = async () => { for (let i = 0; i < 5; i++) await Promise.resolve(); };
const tap = (key: string, init: KeyboardEventInit = {}) => {
  fireEvent.keyDown(window, { key, ...init });
  fireEvent.keyUp(window, { key, ...init });
};
const openMenu = () => screen.queryByRole("menu", { name: "Menu" });

beforeEach(() => resetTauriMock());
afterEach(() => vi.restoreAllMocks());

describe("Windows' menu (PARITY 46)", () => {
  it("is a button named Menu that opens every menu of the Mac's bar", () => {
    render(<AppMenu />);
    const button = screen.getByRole("button", { name: "Menu" });
    expect(button).toHaveAttribute("title", "Menu (Alt)");
    expect(button).toHaveAttribute("aria-keyshortcuts", "Alt F10");
    fireEvent.click(button);
    const items = within(openMenu()!).getAllByRole("menuitem").map((el) => el.textContent);
    expect(items).toEqual(["File", "Edit", "View", "Go", "Recording", "Live", "Window", "Help"]);
  });

  it("opens on Alt pressed and let go alone, and on F10, never on Alt with another key", () => {
    render(<AppMenu />);
    fireEvent.keyDown(window, { key: "Alt", altKey: true });
    fireEvent.keyDown(window, { key: "ArrowLeft", altKey: true });
    fireEvent.keyUp(window, { key: "Alt" });
    tap("F10", { shiftKey: true });
    fireEvent.keyDown(window, { key: "Control", ctrlKey: true });
    fireEvent.keyDown(window, { key: "Alt", ctrlKey: true, altKey: true });
    fireEvent.keyUp(window, { key: "Alt", ctrlKey: true });
    expect(openMenu()).toBeNull();
    tap("Alt", { altKey: true });
    expect(openMenu()).not.toBeNull();
    expect(document.activeElement?.textContent).toBe("File");
    fireEvent.keyDown(document.activeElement!, { key: "Escape" });
    expect(openMenu()).toBeNull();
    tap("F10");
    expect(openMenu()).not.toBeNull();
  });

  it("opens nothing behind a dialog", () => {
    const stop = listenToMenuKeys(() => { throw new Error("opened"); });
    const dialog = document.createElement("div");
    dialog.setAttribute("aria-modal", "true");
    document.body.append(dialog);
    expect(() => { tap("Alt", { altKey: true }); tap("F10"); }).not.toThrow();
    dialog.remove();
    stop();
  });

  it("gives the focus back to the field it was opened from, and runs its edit commands there", () => {
    const exec = vi.fn(() => true);
    Object.defineProperty(document, "execCommand", { value: exec, configurable: true });
    render(<><input aria-label="Notes" defaultValue="Invoice due Friday" /><AppMenu /></>);
    const field = screen.getByRole("textbox", { name: "Notes" });
    field.focus();
    tap("Alt", { altKey: true });
    fireEvent.keyDown(document.activeElement!, { key: "Escape" });
    expect(document.activeElement).toBe(field);

    tap("Alt", { altKey: true });
    fireEvent.click(within(openMenu()!).getByRole("menuitem", { name: "Edit" }));
    const selectAll = screen.getByRole("menuitem", { name: /^Select all/ });
    expect(selectAll).not.toHaveAttribute("aria-disabled", "true");
    fireEvent.click(selectAll);
    expect(document.activeElement).toBe(field);
    expect(exec).toHaveBeenCalledWith("selectAll");
  });

  it("greys the edit commands when no field had the focus", () => {
    render(<><button type="button">Elsewhere</button><AppMenu /></>);
    screen.getByRole("button", { name: "Elsewhere" }).focus();
    fireEvent.click(screen.getByRole("button", { name: "Menu" }));
    fireEvent.click(within(openMenu()!).getByRole("menuitem", { name: "Edit" }));
    expect(screen.getByRole("menuitem", { name: /^Paste/ })).toHaveAttribute("aria-disabled", "true");
  });

  it("quits as the tray's Quit does, and minimizes the window itself", async () => {
    render(<AppMenu />);
    fireEvent.click(screen.getByRole("button", { name: "Menu" }));
    fireEvent.click(within(openMenu()!).getByRole("menuitem", { name: "File" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Quit EchoLedger" }));
    await act(flush);
    expect(callsOf("app_quit")).toHaveLength(1);
    fireEvent.click(screen.getByRole("button", { name: "Menu" }));
    fireEvent.click(within(openMenu()!).getByRole("menuitem", { name: "Window" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Minimize" }));
    expect(win.minimize).toHaveBeenCalled();
  });

  it("sits first in the title row", () => {
    render(<TitleRow place="library" title={null} toggle={null} back={null} forward={null} onEverything={() => undefined} menu={<AppMenu />} />);
    const row = screen.getByTestId("title-row");
    expect(within(row).getAllByRole("button")[0]).toHaveAccessibleName("Menu");
  });

  it("knows a text field from a button", () => {
    const input = document.createElement("input");
    const box = document.createElement("input");
    box.type = "checkbox";
    expect([isTextField(input), isTextField(box), isTextField(document.createElement("textarea")), isTextField(document.createElement("button"))]).toEqual([true, false, true, false]);
  });
});
