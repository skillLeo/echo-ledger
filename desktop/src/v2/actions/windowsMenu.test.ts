// PARITY 46: Windows' one menu with every command: the Mac menu bar's menus and items in one button's menu, Windows'
// words and keys, the Mac's app menu spread over File and Help, macOS's own items out, the window's own commands its own.
import { afterEach, describe, expect, it, vi } from "vitest";
import type { MenuItem } from "../components/Menu";
import { registerAction, type ActionContext } from "./registry";
import { menuBarActions } from "./menuBar";
import { FIELD_COMMANDS, MAC_ONLY, windowsLayout, windowsMenuItems, type WindowsOwn } from "./windowsMenu";

const win: ActionContext = { platform: "windows" };
const offs: (() => void)[] = [];
afterEach(() => offs.splice(0).forEach((off) => off()));

function ownSpy(canEdit = false): WindowsOwn & { calls: string[] } {
  const calls: string[] = [];
  return {
    calls,
    minimize: () => calls.push("minimize"),
    toggleMaximize: () => calls.push("maximize"),
    toggleFullScreen: () => calls.push("fullscreen"),
    close: () => calls.push("close"),
    quit: () => calls.push("quit"),
    edit: (command) => calls.push(`edit:${command}`),
    canEdit: () => canEdit,
  };
}

const menu = (items: readonly MenuItem[], label: string) => items.find((m) => m.label === label)!;
const labels = (items: readonly MenuItem[]) => items.map((i) => `${i.separator ? "— " : ""}${i.label}`);
function walk(items: readonly MenuItem[], out: MenuItem[] = []): MenuItem[] {
  for (const item of items) {
    out.push(item);
    if (item.items) walk(item.items, out);
  }
  return out;
}
const byAction = (items: readonly MenuItem[], action: string) => walk(items).find((i) => i.action === action && i.choice === undefined)!;

describe("Windows' menu (PARITY 46)", () => {
  it("has the Mac's menus but its app menu, in the same order", () => {
    expect(windowsMenuItems(win, ownSpy()).map((m) => m.label)).toEqual(["File", "Edit", "View", "Go", "Recording", "Live", "Window", "Help"]);
  });

  it("has every command of the Mac's menu bar but macOS's own, on either side of its flags", () => {
    const recent = { "file.openRecent": [{ value: "r1", label: "Call with Omar" }] };
    const sides = [win, { ...win, state: { assistantNames: true, privacyV2: true, sidebarCustom: true } }];
    const shown = new Set(sides.flatMap((ctx) => walk(windowsMenuItems(ctx, ownSpy(), recent))).map((i) => i.action).filter(Boolean));
    const missing = menuBarActions().filter((id) => !MAC_ONLY.has(id) && !shown.has(id));
    expect(missing).toEqual([]);
    expect([...MAC_ONLY].filter((id) => shown.has(id))).toEqual([]);
  });

  it("puts the app menu's commands where Windows has them: Settings, Account and Quit at File's end, About at Help's", () => {
    const items = windowsMenuItems(win, ownSpy());
    expect(labels(menu(items, "File").items!).slice(-4)).toEqual(["— Settings…", "Account & plan…", "— Close window", "Quit EchoLedger"]);
    expect(labels(menu(items, "Help").items!).slice(-2)).toEqual(["— Check for updates…", "About EchoLedger"]);
    expect(labels(menu(items, "Window").items!)).toEqual(["Minimize", "Maximize", "— Show recording pill", "Show captions window", "Show Live Assist card"]);
  });

  it("shows Windows' keys and words, and no icons", () => {
    const items = windowsMenuItems(win, ownSpy());
    expect(walk(items).filter((i) => i.icon)).toEqual([]);
    expect(byAction(items, "app.settings").shortcut).toBe("Ctrl+,");
    expect(byAction(items, "edit.copy").shortcut).toBe("Ctrl+C");
    expect(byAction(items, "view.fullScreen").shortcut).toBe("F11");
    expect(byAction(items, "file.closeWindow").shortcut).toBe("Ctrl+W");
  });

  it("greys what nothing answers now, never hides it, and runs what something answers through the registry", () => {
    const ran: ActionContext[] = [];
    expect(byAction(windowsMenuItems(win, ownSpy()), "go.trash").disabled).toBe(true);
    offs.push(registerAction("go.trash", (ctx) => ran.push(ctx)));
    const trash = byAction(windowsMenuItems(win, ownSpy()), "go.trash");
    expect(trash.disabled).toBeUndefined();
    trash.onPick!();
    expect(ran).toHaveLength(1);
    expect(ran[0].platform).toBe("windows");
  });

  it("runs a choice with its value", () => {
    const ran: (string | undefined)[] = [];
    offs.push(registerAction("view.sortBy", (ctx) => ran.push(ctx.value)));
    const sort = byAction(windowsMenuItems(win, ownSpy(), { "view.sortBy": [{ value: "newest", label: "Newest first", checked: true }, { value: "oldest", label: "Oldest first" }] }), "view.sortBy");
    expect(sort.items!.map((c) => [c.label, !!c.checked])).toEqual([["Newest first", true], ["Oldest first", false]]);
    sort.items![1].onPick!();
    expect(ran).toEqual(["oldest"]);
  });

  it("does the window's own commands itself: minimize, maximize, full screen, close and quit", () => {
    const own = ownSpy();
    const items = windowsMenuItems(win, own);
    for (const id of ["window.minimize", "window.zoom", "view.fullScreen", "file.closeWindow", "app.quit"]) {
      expect(byAction(items, id).disabled).toBeUndefined();
      byAction(items, id).onPick!();
    }
    expect(own.calls).toEqual(["minimize", "maximize", "fullscreen", "close", "quit"]);
  });

  it("runs the edit commands on the field that had the focus, greyed when there was none", () => {
    expect(byAction(windowsMenuItems(win, ownSpy(false)), "edit.paste").disabled).toBe(true);
    const own = ownSpy(true);
    const items = windowsMenuItems(win, own);
    for (const id of Object.keys(FIELD_COMMANDS)) byAction(items, id).onPick!();
    expect(own.calls).toEqual(["edit:undo", "edit:redo", "edit:cut", "edit:copy", "edit:paste", "edit:selectAll"]);
  });

  it("never starts, ends or doubles a line once macOS's own items are out", () => {
    expect(windowsLayout("Window", ["window.minimize", "-", "window.pill", "-", "window.bringAllToFront"])).toEqual(["window.minimize", "-", "window.pill"]);
    expect(windowsLayout("Edit", ["edit.undo", "-", "edit.pasteMatchStyle", "-", "edit.selectAll"])).toEqual(["edit.undo", "-", "edit.selectAll"]);
    for (const m of windowsMenuItems(win, ownSpy())) {
      expect(m.items![0].separator).toBeUndefined();
    }
  });

  it("follows the assistant's names: Call once they are on", () => {
    expect(windowsMenuItems({ ...win, state: { assistantNames: true } }, ownSpy()).map((m) => m.label)).toContain("Call");
  });

  it("puts nothing of a pick through the core: no menu bar is drawn on Windows", async () => {
    const ipc = await import("../../lib/ipc");
    const set = vi.spyOn(ipc.api, "appMenuSet");
    windowsMenuItems(win, ownSpy());
    expect(set).not.toHaveBeenCalled();
  });
});
