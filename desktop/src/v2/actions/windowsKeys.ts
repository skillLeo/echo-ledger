// The menu bar's keys on Windows (PARITY 45). A Mac's menu bar answers its own keys: ⌘, (Settings…), ⌘/ (Keyboard
// shortcuts), ⌃⌘F (full screen), ⌘W (Close window), ⌘G and ⇧⌘G (Find next and previous): the system sends the pick
// (menu:action) or does it itself. Windows has no menu bar, so the main window answers those commands' Windows keys
// (actions.json `win`: Ctrl+, Ctrl+/ F11 Ctrl+W F3 Shift+F3) the same way, after every listener of the page: a key a page
// took is left alone. What a Mac's core or system does is the window's own here (`own`): Settings, full screen and Close
// window, as the avatar menu's Settings and the title row's Close do; the others run as the menu bar's pick would,
// through the registry with the focused page's state and selection (menuContext), and only where something answers them.
import { isConfirmOpen } from "../../lib/confirm";
import { menuContext } from "./menuState";
import { matchesShortcut, runAction, shortcutOf, type Platform } from "./registry";

/** The commands whose Windows keys the window answers (each has `win` keys in actions.json). */
export const WINDOWS_MENU_KEYS = ["app.settings", "help.shortcuts", "view.fullScreen", "file.closeWindow", "edit.findNext", "edit.findPrevious"] as const;
export type WindowsMenuKey = (typeof WINDOWS_MENU_KEYS)[number];

/** Held down, these step on (each repeat finds the next match); the others run once a press. */
const REPEATS: ReadonlySet<WindowsMenuKey> = new Set(["edit.findNext", "edit.findPrevious"]);

/** The command this press is the Windows keys of (pure), or null. */
export function windowsMenuKey(e: KeyboardEvent): WindowsMenuKey | null {
  for (const id of WINDOWS_MENU_KEYS) {
    const keys = shortcutOf(id, "windows");
    if (keys && matchesShortcut(e, keys)) return id;
  }
  return null;
}

/**
 * Listens on the window for those keys while the platform (read at each press) is Windows. Nothing runs behind a
 * question, a dialog or a sheet. Returns the function that stops listening.
 */
export function listenToWindowsMenuKeys(platform: () => Platform, own: Partial<Record<WindowsMenuKey, () => void>>, win: Window = window): () => void {
  const on = (e: KeyboardEvent) => {
    if (e.defaultPrevented || platform() !== "windows") return;
    const id = windowsMenuKey(e);
    if (!id || isConfirmOpen() || win.document.querySelector('[role="alertdialog"], [aria-modal="true"]')) return;
    const run = own[id];
    if (run) {
      e.preventDefault();
      if (!e.repeat || REPEATS.has(id)) run();
      return;
    }
    if (e.repeat && !REPEATS.has(id)) {
      e.preventDefault();
      return;
    }
    if (runAction(id, menuContext("windows", undefined, id))) e.preventDefault();
  };
  win.addEventListener("keydown", on);
  return () => win.removeEventListener("keydown", on);
}

/** What full screen and Close window need of the window (Tauri's getCurrentWindow()). */
export type OwnWindow = { isFullscreen(): Promise<boolean>; setFullscreen(on: boolean): Promise<void>; close(): Promise<void> };

/**
 * The window's own full screen and Close window, as a Mac's system does them for its menu bar: full screen turns on or
 * off (the title row steps aside meanwhile: titlebar.ts), and Close window is the title row's Close (the core then keeps
 * the app in the tray, asks or quits, as the person chose). A window the core has not allowed either is left as it is.
 */
export function windowCommands(win: () => OwnWindow): Pick<Record<WindowsMenuKey, () => void>, "view.fullScreen" | "file.closeWindow"> {
  return {
    "view.fullScreen": () => {
      const w = win();
      void w.isFullscreen().then((on) => w.setFullscreen(!on)).catch(() => undefined);
    },
    "file.closeWindow": () => void win().close().catch(() => undefined),
  };
}
