// PARITY 46: Windows' one menu with every command. Windows has no menu bar, so the Mac's (menuBar.ts MENU_BAR) is one
// button's menu at the start of the title row (shell/AppMenu.tsx): File, Edit, View, Go, Recording, Call, Window and
// Help, each a sub-menu with the bar's items in the bar's order, the same words, ticks and greying, and Windows' keys
// (actions.json `win`). The Mac's own app menu has no place on Windows: its Settings… and Account & plan… go to File's
// end, before Close window and Quit; Check for updates… and About to Help's end. macOS's own items that mean nothing on
// Windows are left out (MAC_ONLY). The others the window does itself (WindowsOwn): Close window, Minimize, Maximize,
// full screen and Quit as the title row's buttons and the tray's Quit do, and Undo, Redo, Cut, Copy, Paste and Select
// all on the field that had the focus when the menu opened. Every other pick runs as the menu bar's does
// (menuState.ts runPick): through the registry with the focused page's state, selection and kind. An item nothing
// answers now is greyed, never hidden (3b).
import { t } from "../../i18n";
import type { MenuItem } from "../components/Menu";
import { LINE, MENU_BAR, menuTitleWords, type Layout, type MenuChoices } from "./menuBar";
import { CONDITIONS, actionLabel, available, canRun, findAction, keysOf, menuShortcut, namesIn, personKeys, runAction, type ActionContext } from "./registry";

/** macOS's own items with no meaning on Windows: not in its menu. */
export const MAC_ONLY: ReadonlySet<string> = new Set([
  "app.services", "app.hide", "app.hideOthers", "app.showAll", "window.bringAllToFront", "edit.useSelectionForFind", "edit.pasteMatchStyle",
]);

/** The Mac's app menu's items, where Windows has them: File's end and Help's end. */
const FILE_END: readonly Layout[] = [LINE, "app.settings", "app.accountPlan", LINE, "file.closeWindow", "app.quit"];
const HELP_END: readonly Layout[] = [LINE, "app.checkUpdates", "app.about"];
/** Moved to File's end (FILE_END). */
const MOVED: ReadonlySet<string> = new Set(["file.closeWindow"]);

/** Windows' own word where the Mac's means something else (Zoom is Maximize on Windows). */
const WINDOWS_WORDS: Readonly<Partial<Record<string, string>>> = { "window.zoom": "Maximize" };

/** The edit commands the window runs on the field that had the focus, by the browser command each is. */
export const FIELD_COMMANDS: Readonly<Partial<Record<string, string>>> = {
  "edit.undo": "undo", "edit.redo": "redo", "edit.cut": "cut", "edit.copy": "copy", "edit.paste": "paste", "edit.selectAll": "selectAll",
};

/** What the window does itself: the window's buttons, the tray's Quit, and the focused field's edit commands. */
export type WindowsOwn = {
  minimize(): void;
  toggleMaximize(): void;
  toggleFullScreen(): void;
  close(): void;
  quit(): void;
  /** Runs an edit command (FIELD_COMMANDS) on the field that had the focus; false when there was none. */
  edit(command: string): void;
  /** Whether an edit command can run now: a field had the focus (Copy: or some words are selected). */
  canEdit(command: string): boolean;
};

const OWN_ACTIONS: Readonly<Partial<Record<string, (own: WindowsOwn) => void>>> = {
  "window.minimize": (own) => own.minimize(),
  "window.zoom": (own) => own.toggleMaximize(),
  "view.fullScreen": (own) => own.toggleFullScreen(),
  "file.closeWindow": (own) => own.close(),
  "app.quit": (own) => own.quit(),
};

/** The layout of one of the Mac's menus as Windows has it (pure): the Mac's own items out, the app menu's in. */
export function windowsLayout(title: string, items: readonly Layout[]): Layout[] {
  const kept = items.filter((l) => typeof l !== "string" || (!MAC_ONLY.has(l) && !MOVED.has(l)));
  const all = [...kept, ...(title === "File" ? FILE_END : title === "Help" ? HELP_END : [])];
  // No line first, last or twice in a row once items are gone.
  return all.filter((l, i) => l !== LINE || (i > 0 && i < all.length - 1 && all[i - 1] !== LINE));
}

/**
 * Windows' menu for this moment (pure but for the picks): the app's state in `ctx`, the sub-menus' choices from the
 * pages, the kinds of thing the focused page's commands are for, and what the window does itself.
 */
export function windowsMenuItems(ctx: ActionContext, own: WindowsOwn, choices: MenuChoices = {}, kinds: readonly string[] = []): MenuItem[] {
  const at: ActionContext = { ...ctx, platform: "windows" };
  const runs = (id: string) => kinds.some((kind) => canRun(id, kind)) || canRun(id, ctx.kind);
  const pick = (id: string, value?: string) => {
    const kind = kinds.find((k) => canRun(id, k)) ?? ctx.kind;
    void runAction(id, { ...at, ...(kind !== undefined ? { kind } : {}), ...(value !== undefined ? { value } : {}) });
  };
  const here = (l: Layout) => typeof l !== "object" || !l.only || (CONDITIONS[l.only]?.(ctx) ?? false);
  const leaf = (id: string): MenuItem => {
    const action = findAction(id);
    if (!action) throw new Error(`${id} is not in actions.json`);
    const field = FIELD_COMMANDS[id];
    const self = OWN_ACTIONS[id];
    const enabled = field ? own.canEdit(field) : self ? true : runs(id) && available(id, at);
    // A system-wide command's keys are the person's (none once cleared); the others the file's.
    const person = personKeys(id, at);
    const keys = person === undefined ? keysOf(action, "windows", namesIn(at)) : person && menuShortcut(person, "windows");
    return {
      // Words only, as in the Mac's bar: an icon on a few of a long menu's items reads as unfinished.
      action: id, label: WINDOWS_WORDS[id] ? t(WINDOWS_WORDS[id]) : actionLabel(id, at),
      shortcut: keys ?? undefined, danger: action.destructive || undefined, disabled: !enabled || undefined,
      checked: action.state?.check ? !!at.state?.[action.state.check] : undefined,
      onPick: field ? () => own.edit(field) : self ? () => self(own) : () => pick(id),
    };
  };
  const entries = (layouts: readonly Layout[]): MenuItem[] => {
    const out: MenuItem[] = [];
    let apart = false;
    // macOS's own items are out at every level (Find's Use selection for find too).
    for (const layout of layouts.filter((l) => here(l) && (typeof l !== "string" || !MAC_ONLY.has(l)))) {
      if (layout === LINE) {
        apart = out.length > 0;
        continue;
      }
      const item = entry(layout);
      out.push(apart ? { ...item, separator: true } : item);
      apart = false;
    }
    return out;
  };
  const entry = (layout: Layout): MenuItem => {
    if (typeof layout === "string") return leaf(layout);
    if (layout.item) return leaf(layout.item);
    const label = layout.title !== undefined ? menuTitleWords(layout.title) : layout.action ? actionLabel(layout.action, at) : "";
    if (layout.choices && layout.action) {
      const id = layout.action;
      const can = runs(id) && available(id, at);
      const items: MenuItem[] = (choices[id] ?? []).map((c) => ({
        action: id, choice: c.value, label: c.label, checked: !!c.checked, disabled: !can || undefined, onPick: () => pick(id, c.value),
      }));
      const after = items.length ? entries(layout.after ?? []) : [];
      const all = after.length ? [...items, { ...after[0], separator: true }, ...after.slice(1)] : items;
      return { label, action: id, items: all, disabled: !can || items.length === 0 || undefined };
    }
    return { label, ...(layout.action ? { action: layout.action } : {}), items: entries(layout.items ?? []) };
  };
  // The Mac's app menu (the first) is spread over File and Help.
  return MENU_BAR.slice(1).map((m) => ({ label: menuTitleWords(m.title === "Call" && !namesIn(ctx) ? "Live" : m.title), items: entries(windowsLayout(m.title, m.items)) }));
}
