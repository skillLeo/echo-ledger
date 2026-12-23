// PARITY 46: Windows' menu button, at the start of the title row: ☰, named Menu, with every command of the Mac's menu
// bar (actions/windowsMenu.ts) in its sub-menus. Alt pressed and let go alone, or F10, opens it on its first menu, as a
// Windows menu bar does; Esc closes it and gives the focus back to where it was. Nothing opens behind a question, a
// dialog or a sheet. The menu is made when it opens, from the app's state then (menuState.ts), so its words, ticks and
// greying are those of that moment. Its edit commands act on the field that had the focus before it opened.
import { useEffect, useRef, useState } from "react";
import { getCurrentWindow } from "@tauri-apps/api/window";
import { Icons, Menu } from "../components";
import { api } from "../../lib/ipc";
import { isConfirmOpen } from "../../lib/confirm";
import { t } from "../../i18n";
import { menuContext, menuSnapshot } from "../actions/menuState";
import { windowsMenuItems, type WindowsOwn } from "../actions/windowsMenu";

/** A field the edit commands may act on (text, not a button or a box to tick). */
export function isTextField(el: Element | null): el is HTMLElement {
  if (!(el instanceof HTMLElement)) return false;
  if (el.isContentEditable || el instanceof HTMLTextAreaElement) return true;
  return el instanceof HTMLInputElement && !["button", "checkbox", "radio", "submit", "reset", "range", "color", "file", "image", "hidden"].includes(el.type);
}

/** The field that had the focus last (and its selection, for an editable block), while the focus is in the menu. */
type Remembered = { field: HTMLElement; range: Range | null };
let remembered: Remembered | null = null;

/** Follows the focus: a field is remembered, the menu keeps it, anything else forgets it. Returns the stop. */
export function followFields(doc: Document = document): () => void {
  const focusIn = (e: FocusEvent) => {
    const to = e.target instanceof Element ? e.target : null;
    if (isTextField(to)) remembered = { field: to, range: null };
    else if (!to?.closest("[data-app-menu], [role='menu']")) remembered = null;
  };
  // An editable block forgets its selection once the focus leaves: kept here to put back.
  const focusOut = (e: FocusEvent) => {
    if (!remembered || e.target !== remembered.field || !remembered.field.isContentEditable) return;
    const selection = doc.getSelection();
    remembered.range = selection && selection.rangeCount > 0 && remembered.field.contains(selection.anchorNode) ? selection.getRangeAt(0).cloneRange() : null;
  };
  doc.addEventListener("focusin", focusIn);
  doc.addEventListener("focusout", focusOut);
  return () => {
    doc.removeEventListener("focusin", focusIn);
    doc.removeEventListener("focusout", focusOut);
    remembered = null;
  };
}

/** Words selected in the page (not in a field) when the menu opened, for Copy. */
let selected: Range | null = null;

/** The window's own commands (windowsMenu.ts WindowsOwn): its buttons, the tray's Quit, the field's edit commands. */
export function windowsOwn(win: () => ReturnType<typeof getCurrentWindow> = getCurrentWindow, doc: Document = document): WindowsOwn {
  const back = () => {
    const now = remembered;
    if (!now) return null;
    now.field.focus({ preventScroll: true });
    if (now.range) {
      const selection = doc.getSelection();
      selection?.removeAllRanges();
      selection?.addRange(now.range);
    }
    return now.field;
  };
  return {
    minimize: () => void win().minimize().catch(() => undefined),
    toggleMaximize: () => void win().toggleMaximize().catch(() => undefined),
    toggleFullScreen: () => {
      const w = win();
      void w.isFullscreen().then((on) => w.setFullscreen(!on)).catch(() => undefined);
    },
    close: () => void win().close().catch(() => undefined),
    quit: () => void api.appQuit().catch(() => undefined),
    canEdit: (command) => {
      const field = remembered?.field;
      if (command === "copy" && !field) return !!selected;
      if (!field) return false;
      const fixed = (field instanceof HTMLInputElement || field instanceof HTMLTextAreaElement) && (field.readOnly || field.disabled);
      return !fixed || command === "copy" || command === "selectAll";
    },
    edit: (command) => {
      const field = back();
      if (!field && command === "copy" && selected) {
        const selection = doc.getSelection();
        selection?.removeAllRanges();
        selection?.addRange(selected);
      }
      if (command !== "paste") {
        doc.execCommand(command);
        return;
      }
      // The page may not paste by itself: the words are read from the clipboard and typed in, as one change (Undo).
      void navigator.clipboard?.readText().then((words) => {
        if (!words || !field) return;
        field.focus({ preventScroll: true });
        doc.execCommand("insertText", false, words);
      }).catch(() => undefined);
    },
  };
}

/** Something that keeps the window's keys: a question, a dialog, a sheet. */
const blocked = (doc: Document) => isConfirmOpen() || !!doc.querySelector('[role="alertdialog"], [aria-modal="true"]');

/**
 * Listens for Alt pressed and let go alone (not Alt+Tab, Alt+Space, AltGr or Alt with another key) and for F10, and
 * opens the menu then. Returns the stop.
 */
export function listenToMenuKeys(open: () => void, win: Window = window): () => void {
  let armed = false;
  const down = (e: KeyboardEvent) => {
    if (e.key === "Alt") {
      armed = !e.ctrlKey && !e.shiftKey && !e.metaKey && (!e.repeat || armed);
      return;
    }
    armed = false;
    if (e.key !== "F10" || e.altKey || e.ctrlKey || e.shiftKey || e.metaKey || e.defaultPrevented || blocked(win.document)) return;
    e.preventDefault();
    open();
  };
  const up = (e: KeyboardEvent) => {
    if (e.key !== "Alt") return;
    const go = armed;
    armed = false;
    if (!go || e.defaultPrevented || blocked(win.document)) return;
    e.preventDefault();
    open();
  };
  const reset = () => {
    armed = false;
  };
  win.addEventListener("keydown", down);
  win.addEventListener("keyup", up);
  win.addEventListener("pointerdown", reset);
  win.addEventListener("blur", reset);
  return () => {
    win.removeEventListener("keydown", down);
    win.removeEventListener("keyup", up);
    win.removeEventListener("pointerdown", reset);
    win.removeEventListener("blur", reset);
  };
}

export function AppMenu() {
  const [seq, setSeq] = useState(0);
  const own = useRef<WindowsOwn | null>(null);
  own.current ??= windowsOwn();
  useEffect(() => {
    const stopFields = followFields();
    const stopKeys = listenToMenuKeys(() => setSeq((n) => n + 1));
    return () => {
      stopFields();
      stopKeys();
    };
  }, []);
  const items = () => {
    const selection = document.getSelection();
    selected = selection && !selection.isCollapsed && !remembered ? selection.getRangeAt(0).cloneRange() : null;
    const now = menuSnapshot();
    const ctx = menuContext("windows");
    // While a field has the focus, Space and the arrow keys are the field's (greyed in the menu, as on a Mac).
    return windowsMenuItems({ ...ctx, state: { ...ctx.state, typing: !!remembered } }, own.current!, now.choices, now.kinds);
  };
  return (
    <div className="el-titlerow__menu" data-app-menu data-tauri-drag-region="false">
      <Menu label={t("Menu")} items={items} align="start" openSeq={seq} returnTo={() => remembered?.field}
        button={{ icon: Icons.MenuIcon, size: "sm", variant: "quiet", title: `${t("Menu")} (Alt)`, "aria-keyshortcuts": "Alt F10" }} />
    </div>
  );
}
