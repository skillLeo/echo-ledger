// PARITY 45: Windows' keys for the menu bar's Settings…, Keyboard shortcuts, full screen, Close window and Find next and
// previous, which a Mac's menu bar answers itself.
import { afterEach, describe, expect, it, vi } from "vitest";
import { registerAction, shortcutOf } from "./registry";
import { listenToWindowsMenuKeys, windowCommands, windowsMenuKey, WINDOWS_MENU_KEYS } from "./windowsKeys";

const press = (init: KeyboardEventInit) => {
  const e = new KeyboardEvent("keydown", { bubbles: true, cancelable: true, ...init });
  document.body.dispatchEvent(e);
  return e;
};

describe("the menu bar's keys on Windows", () => {
  const stops: (() => void)[] = [];
  afterEach(() => {
    stops.splice(0).forEach((stop) => stop());
    document.body.innerHTML = "";
  });

  it("are the Windows keys actions.json gives those commands", () => {
    expect(WINDOWS_MENU_KEYS.map((id) => shortcutOf(id, "windows"))).toEqual(["Ctrl+,", "Ctrl+/", "F11", "Ctrl+W", "F3", "Shift+F3"]);
    const key = (init: KeyboardEventInit) => windowsMenuKey(new KeyboardEvent("keydown", init));
    expect(key({ key: ",", code: "Comma", ctrlKey: true })).toBe("app.settings");
    expect(key({ key: "/", code: "Slash", ctrlKey: true })).toBe("help.shortcuts");
    expect(key({ key: "F11", code: "F11" })).toBe("view.fullScreen");
    expect(key({ key: "w", code: "KeyW", ctrlKey: true })).toBe("file.closeWindow");
    // An Urdu layout's letter at W's place.
    expect(key({ key: "ط", code: "KeyW", ctrlKey: true })).toBe("file.closeWindow");
    expect(key({ key: "F3", code: "F3" })).toBe("edit.findNext");
    expect(key({ key: "F3", code: "F3", shiftKey: true })).toBe("edit.findPrevious");
    // Other modifiers make other keys.
    expect(key({ key: "w", code: "KeyW", ctrlKey: true, shiftKey: true })).toBeNull();
    expect(key({ key: "F11", code: "F11", altKey: true })).toBeNull();
    expect(key({ key: ",", code: "Comma" })).toBeNull();
  });

  it("run the window's own commands and the registered ones, on Windows only", () => {
    let platform: "windows" | "macos" = "windows";
    const own = { "app.settings": vi.fn(), "view.fullScreen": vi.fn(), "file.closeWindow": vi.fn() };
    const shortcuts = vi.fn();
    stops.push(registerAction("help.shortcuts", shortcuts));
    stops.push(listenToWindowsMenuKeys(() => platform, own));
    expect(press({ key: ",", code: "Comma", ctrlKey: true }).defaultPrevented).toBe(true);
    expect(own["app.settings"]).toHaveBeenCalledTimes(1);
    press({ key: "F11", code: "F11" });
    expect(own["view.fullScreen"]).toHaveBeenCalledTimes(1);
    press({ key: "w", code: "KeyW", ctrlKey: true });
    expect(own["file.closeWindow"]).toHaveBeenCalledTimes(1);
    press({ key: "/", code: "Slash", ctrlKey: true });
    expect(shortcuts).toHaveBeenCalledTimes(1);
    // Held down: once a press (Find next steps on: transcriptTools.test.tsx).
    press({ key: "w", code: "KeyW", ctrlKey: true, repeat: true });
    press({ key: "/", code: "Slash", ctrlKey: true, repeat: true });
    expect(own["file.closeWindow"]).toHaveBeenCalledTimes(1);
    expect(shortcuts).toHaveBeenCalledTimes(1);
    // A Mac's menu bar has these keys (⌘, ⌘W…): the window leaves Ctrl's alone there.
    platform = "macos";
    expect(press({ key: ",", code: "Comma", ctrlKey: true }).defaultPrevented).toBe(false);
    press({ key: "F11", code: "F11" });
    expect(own["app.settings"]).toHaveBeenCalledTimes(1);
    expect(own["view.fullScreen"]).toHaveBeenCalledTimes(1);
  });

  it("leave a key a page took, a command nothing answers, and keys behind a dialog", () => {
    const own = { "app.settings": vi.fn() };
    stops.push(listenToWindowsMenuKeys(() => "windows", own));
    // A page's own listener took it first.
    const took = (e: KeyboardEvent) => e.preventDefault();
    document.body.addEventListener("keydown", took);
    press({ key: ",", code: "Comma", ctrlKey: true });
    document.body.removeEventListener("keydown", took);
    expect(own["app.settings"]).not.toHaveBeenCalled();
    // Find next with no Find open: the key stays the web view's.
    expect(press({ key: "F3", code: "F3" }).defaultPrevented).toBe(false);
    // Nothing opens behind a dialog.
    document.body.innerHTML = '<div role="dialog" aria-modal="true"></div>';
    press({ key: ",", code: "Comma", ctrlKey: true });
    expect(own["app.settings"]).not.toHaveBeenCalled();
    document.body.innerHTML = "";
    press({ key: ",", code: "Comma", ctrlKey: true });
    expect(own["app.settings"]).toHaveBeenCalledTimes(1);
  });

  it("full screen turns on and off; Close window is the window's close; a window not allowed them is left as it is", async () => {
    let full = false;
    const win = { isFullscreen: vi.fn(async () => full), setFullscreen: vi.fn(async (on: boolean) => { full = on; }), close: vi.fn(async () => undefined) };
    const run = windowCommands(() => win);
    run["view.fullScreen"]();
    await vi.waitFor(() => expect(full).toBe(true));
    run["view.fullScreen"]();
    await vi.waitFor(() => expect(full).toBe(false));
    run["file.closeWindow"]();
    expect(win.close).toHaveBeenCalledTimes(1);
    // The core's answer without the permission: nothing thrown, nothing changed.
    const refused = { isFullscreen: async () => false, setFullscreen: vi.fn(async () => { throw new Error("not allowed"); }), close: vi.fn(async () => { throw new Error("not allowed"); }) };
    const quiet = windowCommands(() => refused);
    quiet["view.fullScreen"]();
    quiet["file.closeWindow"]();
    await vi.waitFor(() => expect(refused.setFullscreen).toHaveBeenCalledWith(true));
  });
});
