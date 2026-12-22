// UX-21: one list of actions (actions.json) and its registry. Every menu sends an action id and the registry runs it;
// a menu showing a label, a shortcut or an action that isn't in the file fails here, and so do two actions with one
// shortcut.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, describe, expect, it, vi } from "vitest";
import { prettyShortcut } from "../../lib/format";
import { DURING_CALLS, DURING_CALLS_LINE, SHORTCUT_ACTIONS } from "../../lib/settingsRegistry";
import * as Icons from "../components/icons";
import list from "./actions.json";
import {
  ACTIONS, CONDITIONS, MAC_SYSTEM, accelerator, actionIcon, actionLabel, ariaKeys, available, checkMenu, findAction, macTitle, matchesShortcut, menuItems, menuShortcut, nativeItems, registerAction, runAction,
  shortcutClashes, shortcutOf,
  type ActionContext,
} from "./registry";

const mac: ActionContext = { platform: "macos" };
const win: ActionContext = { platform: "windows" };

describe("the action list (actions.json)", () => {
  it("has every command once: ids unique, each with a label in sentence case", () => {
    const ids = list.actions.map((a) => a.id);
    expect(new Set(ids).size).toBe(ids.length);
    expect(ids.length).toBeGreaterThan(100);
    for (const a of ACTIONS) {
      expect(a.id, a.id).toMatch(/^(app|file|edit|view|go|recording|live|window|help|account|place|label|trash|player|speaker|text|activity|project)\.[a-z][A-Za-z0-9]*$/);
      // Sentence case: a capital first, no Title Case words after it but names the file keeps (EchoLedger, Live Assist…).
      // A label may start with one ("Call Assistant"): the names come out first, then its first letter.
      const rest = list.titleCase.keep.reduce((text, name) => text.split(name).join(""), a.label).slice(1);
      expect(a.label[0], a.label).toBe(a.label[0].toLocaleUpperCase());
      expect(rest.match(/\b[A-Z][a-z]+/g) ?? [], a.label).toEqual([]);
    }
  });

  it("Trash is a place, named with its capital in every label and question (Move to Trash, Empty Trash…)", () => {
    const of = (id: string) => ACTIONS.find((a) => a.id === id)!;
    expect(of("recording.moveToTrash").label).toBe("Move to Trash");
    expect(of("trash.empty").label).toBe("Empty Trash…");
    expect(of("trash.empty").confirm).toBe("Empty the Trash? Its recordings can't be brought back.");
    expect(of("recording.deleteNow").confirm).toBe("Delete immediately? It can't be brought back from the Trash.");
    for (const a of ACTIONS) expect(`${a.label} ${a.confirm ?? ""}`, a.id).not.toMatch(/\btrash\b/);
  });

  it("Pause recording has the pause glyph, and Resume (its paused state) the play glyph, as Stop has its square", () => {
    const glyph = (paused: boolean) => menuItems(["live.pauseRecording"], { platform: "windows", state: { recording: true, paused } })[0].icon;
    expect(glyph(false)).toBe(Icons.PauseIcon);
    expect(glyph(true)).toBe(Icons.PlayIcon);
    expect(menuItems(["live.stopRecording"], { platform: "windows", state: { recording: true } })[0].icon).toBe(Icons.StopIcon);
  });

  it("a system-wide command's keys are the person's (Settings › Shortcuts) as a menu shows keys; none when cleared", () => {
    const keys = (platform: "macos" | "windows", captureScreenShortcut?: string) =>
      menuItems(["live.captureScreen"], { platform, state: { recording: true, screensOn: true, ...(captureScreenShortcut === undefined ? {} : { captureScreenShortcut }) } })[0].shortcut;
    expect(keys("macos", "Control+Alt+Super+P")).toBe("⌃⌥⌘P");
    expect(keys("macos", "CommandOrControl+Shift+Alt+P")).toBe("⌥⇧⌘P");
    expect(keys("windows", "CommandOrControl+Alt+Shift+P")).toBe("Ctrl+Alt+Shift+P");
    expect(keys("macos", "")).toBeUndefined();
    // Until the settings are read: the file's.
    expect(keys("macos")).toBe("⌃⌥⌘M");
    expect(keys("windows")).toBe("Ctrl+Alt+Shift+M");
    expect(menuShortcut("CommandOrControl+Period", "macos")).toBe("⌘.");
    expect(menuShortcut("Control+Alt+Super+KeyM", "macos")).toBe("⌃⌥⌘M");
  });

  it("Capture screen now has the pill's camera, and is greyed while the recording is paused (Record now is, while recording)", () => {
    const capture = (paused: boolean) => menuItems(["live.captureScreen"], { platform: "windows", state: { recording: true, screensOn: true, paused } })[0];
    expect(capture(false).icon).toBe(Icons.CameraIcon);
    expect(capture(false).disabled).toBeFalsy();
    expect(capture(true).disabled).toBe(true);
  });

  it("uses only known icons, conditions and kinds", () => {
    for (const a of ACTIONS) {
      if (a.icon) expect(Object.keys(Icons), `${a.id}: ${a.icon}`).toContain(a.icon);
      if (a.state?.onIcon) expect(Object.keys(Icons), `${a.id}: ${a.state.onIcon}`).toContain(a.state.onIcon);
      for (const c of a.when) expect(Object.keys(CONDITIONS), `${a.id}: ${c}`).toContain(c);
      expect(["none", "one", "many", "oneOrMany"], a.id).toContain(a.appliesTo);
      // "…" means it asks for more before it acts; a destructive one that asks says what.
      if (a.destructive && a.label.endsWith("…")) expect(a.confirm, a.id).toBeTruthy();
    }
  });

  it("the global shortcuts show the core's default keys (shortcuts.rs); the Call Assistant's say they work during calls only", () => {
    const rust = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "..", "..", "src-tauri", "src", "shortcuts.rs"), "utf8");
    /** A default's keys on a Mac and elsewhere: `if cfg!(target_os = "macos") { "…" } else { "…" }`, or one for both. */
    const defaults = (name: string): [string, string] => {
      const value = new RegExp(`pub const ${name}: &str = (.+);`).exec(rust)?.[1] ?? "";
      const both = /^"([^"]+)"$/.exec(value)?.[1];
      const split = /^if cfg!\(target_os = "macos"\) \{ "([^"]+)" \} else \{ "([^"]+)" \}$/.exec(value);
      return both ? [both, both] : [split?.[1] ?? "", split?.[2] ?? ""];
    };
    // Each global action that shows keys, with the core's default it shows (and its Settings row, by that row's name).
    const KEYS: Readonly<Record<string, readonly [string, string | null]>> = {
      "live.captureScreen": ["CAPTURE_KEYS", "capture_screen"],
      "live.toggleRecording": ["STOP_KEYS", null],
      "live.helpNow": ["HELP_KEYS", "help_now"],
      "live.lookAtScreen": ["LOOK_KEYS", "look_at_screen"],
    };
    const shown = ACTIONS.filter((a) => a.global && (a.mac || a.win));
    expect(shown.map((a) => a.id).sort()).toEqual(Object.keys(KEYS).sort());
    const titles = new Map(SHORTCUT_ACTIONS);
    for (const a of shown) {
      const [constant, row] = KEYS[a.id];
      const [macKeys, winKeys] = defaults(constant);
      expect([macKeys, winKeys].every(Boolean), `${a.id}: ${constant}`).toBe(true);
      expect(a.mac, a.id).toBe(prettyShortcut(macKeys, "macos"));
      expect(a.win, a.id).toBe(prettyShortcut(winKeys, "windows").split(" + ").join("+"));
      if (row) expect(a.label, a.id).toBe(titles.get(row));
    }
    // ⌃⌥H and ⌃⌥⌘L on a Mac, Ctrl+Alt+H and Ctrl+Alt+Shift+L on Windows.
    expect([findAction("live.helpNow")?.mac, findAction("live.helpNow")?.win, findAction("live.lookAtScreen")?.mac, findAction("live.lookAtScreen")?.win]).toEqual(["⌃⌥H", "Ctrl+Alt+H", "⌃⌥⌘L", "Ctrl+Alt+Shift+L"]);
    // The Call Assistant's keys (shortcuts.rs DURING_CALLS, Settings' DURING_CALLS) carry Settings' line; nothing else has a note.
    expect(rust).toContain("pub const DURING_CALLS: [Action; 2] = [Action::HelpNow, Action::LookAtScreen];");
    expect([...DURING_CALLS].sort()).toEqual(["help_now", "look_at_screen"]);
    expect(ACTIONS.filter((a) => a.note).map((a) => [a.id, a.note])).toEqual([["live.helpNow", DURING_CALLS_LINE], ["live.lookAtScreen", DURING_CALLS_LINE]]);
  });

  it("no two actions share a shortcut, on a Mac or on Windows, and none takes one macOS keeps for itself", () => {
    expect(shortcutClashes()).toEqual([]);
    for (const a of ACTIONS) {
      if (a.native) continue;
      for (const keys of [a.mac, ...a.macAlso]) if (keys) expect(MAC_SYSTEM, `${a.id}: ${keys}`).not.toContain(keys);
    }
  });

  it("finds a clash when there is one", () => {
    expect(shortcutClashes([
      { id: "a", mac: "⌘N", win: "Ctrl+N" }, { id: "b", mac: "⌘N", win: null }, { id: "c", mac: null, win: "Ctrl+N" },
    ])).toEqual(["mac ⌘N: a, b", "windows Ctrl+N: a, c"]);
  });

  it("the plan's shortcut changes (decision 12): ⌘N new recording, ⇧⌘N voice note, ⇧⌘E export, ⌘R sync now, ⌘. stop", () => {
    expect(shortcutOf("file.newRecording", "macos")).toBe("⌘N");
    expect(shortcutOf("file.newVoiceNote", "macos")).toBe("⇧⌘N");
    expect(shortcutOf("file.export", "macos")).toBe("⇧⌘E");
    expect(shortcutOf("file.syncNow", "macos")).toBe("⌘R");
    expect(shortcutOf("file.syncNow", "windows")).toBe("Ctrl+R");
    expect(shortcutOf("live.stopRecording", "macos")).toBe("⌘.");
    // ⇧⌘R and ⇧⌘V are gone.
    expect(ACTIONS.filter((a) => a.mac === "⇧⌘R" || a.mac === "⇧⌘V")).toEqual([]);
  });
});

describe("the labels", () => {
  it("Mac menus use Title Case made from the sentence; Windows, the web and the phone keep the sentence", () => {
    expect(macTitle("Move to trash")).toBe("Move to Trash");
    expect(macTitle("Save audio only")).toBe("Save Audio Only");
    expect(macTitle("Hide from screen shares")).toBe("Hide from Screen Shares");
    expect(macTitle("Search everything…")).toBe("Search Everything…");
    expect(macTitle("Start EchoLedger dictation")).toBe("Start EchoLedger Dictation");
    expect(macTitle("Ask about this recording")).toBe("Ask About This Recording");
    expect(macTitle("Auto-record calls & meetings")).toBe("Auto-record Calls & Meetings");
    expect(macTitle("Show Live Assist card")).toBe("Show Live Assist Card");
    expect(macTitle("Account & plan…")).toBe("Account & Plan…");
    expect(macTitle("For 15 minutes")).toBe("For 15 Minutes");
    expect(actionLabel("recording.moveToTrash", mac)).toBe("Move to Trash");
    expect(actionLabel("recording.moveToTrash", win)).toBe("Move to Trash");
  });

  it("labels follow the app's state: Pin ↔ Unpin, Mark as Unread ↔ Mark as Read, Hide ↔ Show Sidebar, Undo <what>", () => {
    expect(actionLabel("recording.pin", { ...mac, state: { pinned: false } })).toBe("Pin");
    expect(actionLabel("recording.pin", { ...mac, state: { pinned: true } })).toBe("Unpin");
    expect(actionLabel("recording.unread", { ...mac, state: { unread: true } })).toBe("Mark as Read");
    expect(actionLabel("view.sidebar", { ...mac, state: { sidebarHidden: true } })).toBe("Show Sidebar");
    expect(actionLabel("view.sidebar", { ...win, state: { sidebarHidden: false } })).toBe("Hide sidebar");
    expect(actionLabel("recording.transcribe", { ...mac, state: { hasTranscript: true } })).toBe("Transcribe Again…");
    expect(actionLabel("edit.undo", { ...mac, state: { undoWhat: "Move to trash" } })).toBe("Undo Move to Trash");
    expect(actionLabel("edit.undo", mac)).toBe("Undo");
  });

  it("PIN-01: an on/off action says and draws what it will do (Unpin with the slashed pin, Not important, Mark as read, Delete with plan)", () => {
    const ids = ["recording.pin", "recording.important", "recording.unread", "recording.keepForever"];
    const shown = (state: ActionContext["state"]) => menuItems(ids, { ...win, targets: ["r1"], state }).map((i) => [i.label, i.icon, i.checked]);
    expect(shown({})).toEqual([
      ["Pin", Icons.PinIcon, undefined], ["Mark as important", Icons.StarIcon, undefined], ["Mark as unread", Icons.MailIcon, undefined], ["Keep forever", Icons.KeepIcon, undefined],
    ]);
    // On: the other words and the glyph slashed (an open envelope for Mark as read); an action, never a tick.
    expect(shown({ pinned: true, important: true, unread: true, keptForever: true })).toEqual([
      ["Unpin", Icons.PinOffIcon, undefined], ["Not important", Icons.StarOffIcon, undefined], ["Mark as read", Icons.MailOpenIcon, undefined],
      ["Delete with plan", Icons.KeepOffIcon, undefined],
    ]);
    expect(actionIcon("project.pin", { ...win, state: { pinned: true } })).toBe(Icons.PinOffIcon);
    expect(actionIcon("project.pin", win)).toBe(Icons.PinIcon);
    expect(actionLabel("recording.important", { ...mac, state: { important: true } })).toBe("Not Important");
    expect(actionLabel("recording.keepForever", { ...mac, state: { keptForever: true } })).toBe("Delete with Plan");
  });

  it("an unknown id is an error, never a silent label", () => {
    expect(() => actionLabel("file.nope", mac)).toThrow(/not in actions.json/);
    expect(findAction("file.nope")).toBeUndefined();
  });

  it("aria-keyshortcuts in the names assistive tools read", () => {
    expect(ariaKeys("⇧⌘N")).toBe("Shift+Meta+N");
    expect(ariaKeys("⌃⌘S")).toBe("Control+Meta+S");
    expect(ariaKeys("⌥⌘⌫")).toBe("Alt+Meta+Backspace");
    expect(ariaKeys("Ctrl+Shift+E")).toBe("Control+Shift+E");
    expect(ariaKeys("⌘.")).toBe("Meta+.");
  });
});

describe("one code path: a menu sends the id, the registry runs it", () => {
  afterEach(() => vi.restoreAllMocks());

  it("runs what was registered for the id, with what it works on; greyed when its conditions don't hold", () => {
    const run = vi.fn();
    const stop = registerAction("recording.pin", run);
    runAction("recording.pin", { ...mac, targets: ["r1", "r2"] });
    expect(run).toHaveBeenCalledWith(expect.objectContaining({ targets: ["r1", "r2"] }));
    stop();
    runAction("recording.pin", mac);
    expect(run).toHaveBeenCalledTimes(1);
    // Conditions: Stop recording only while recording; Play not while typing; one-recording actions with one.
    expect(available("live.stopRecording", { ...mac, state: { recording: false } })).toBe(false);
    expect(available("live.stopRecording", { ...mac, state: { recording: true } })).toBe(true);
    expect(available("recording.playPause", { ...mac, state: { typing: true, hasAudio: true }, targets: ["r1"] })).toBe(false);
    expect(available("file.rename", { ...mac, targets: ["r1", "r2"] })).toBe(false);
    expect(available("file.rename", { ...mac, targets: ["r1"] })).toBe(true);
    expect(available("recording.moveToTrash", { ...mac, targets: [] })).toBe(false);
  });

  it("makes a menu from ids: the label, icon and shortcut from the file; Mac right-click menus show no shortcuts", () => {
    const items = menuItems(["file.newRecording", "file.newVoiceNote", "file.importAudio", "-", "live.autoRecord"], { ...mac, state: { autoRecord: true, canRecord: true } });
    expect(items.map((i) => [i.label, i.shortcut, i.checked, i.separator ?? false])).toEqual([
      ["Record Now", "⌘N", undefined, false], ["New Voice Note", "⇧⌘N", undefined, false], ["Import Audio Files…", "⌘O", undefined, false],
      ["Auto-record Calls & Meetings", undefined, true, true],
    ]);
    expect(items[0].action).toBe("file.newRecording");
    const context = menuItems(["recording.pin", "recording.moveToTrash"], { ...mac, targets: ["r1"], context: true });
    expect(context.map((i) => [i.label, i.shortcut, i.danger ?? false])).toEqual([["Pin", undefined, false], ["Move to Trash", undefined, true]]);
    // Right-click menus leave out what doesn't apply; the menu bar greys it.
    expect(menuItems(["file.rename"], { ...mac, targets: ["a", "b"], context: true })).toEqual([]);
    expect(menuItems(["file.rename"], { ...mac, targets: ["a", "b"] })[0].disabled).toBe(true);
    // Windows menus may show shortcuts in right-click menus.
    expect(menuItems(["recording.moveToTrash"], { ...win, targets: ["r1"], context: true })[0].shortcut).toBe("Delete");
  });

  it("a menu with a label, a shortcut or an action not in the file fails the check", () => {
    const good = menuItems(["file.newRecording", "file.importAudio"], mac);
    expect(checkMenu(good, "macos")).toEqual([]);
    expect(checkMenu([{ label: "Record now", onPick: () => undefined }], "macos")).toEqual(['"Record now": no action in actions.json']);
    expect(checkMenu([{ ...good[0], shortcut: "⇧⌘R" }], "macos")).toEqual(['"Record Now": shortcut ⇧⌘R, actions.json says ⌘N']);
    expect(checkMenu([{ ...good[0], label: "New Thing" }], "macos")).toEqual(['"New Thing": file.newRecording is "Record Now"']);
    expect(checkMenu([{ label: "x", action: "file.nope" }], "macos")).toEqual(['"x": file.nope is not in actions.json']);
  });

  it("native menus get Tauri's accelerators and send the same ids", () => {
    expect(accelerator("⇧⌘N")).toBe("Shift+CmdOrCtrl+N");
    expect(accelerator("⌘O")).toBe("CmdOrCtrl+O");
    expect(accelerator("⌘.")).toBe("CmdOrCtrl+.");
    expect(accelerator("⌥⌘⌫")).toBe("Alt+CmdOrCtrl+Backspace");
    expect(accelerator("Ctrl+Shift+N")).toBe("CmdOrCtrl+Shift+N");
    const items = menuItems(["file.newRecording", "-", "live.autoRecord"], { ...mac, state: { autoRecord: false } });
    expect(nativeItems(items)).toEqual([
      { action: "file.newRecording", label: "Record Now", accelerator: "CmdOrCtrl+N", enabled: true, checked: null },
      { action: null },
      // The core's menus take a single "&" for a mnemonic marker: "&&" draws one.
      { action: "live.autoRecord", label: "Auto-record Calls && Meetings", accelerator: null, enabled: true, checked: false },
    ]);
  });

  it("every label a system menu is given shows exactly as actions.json says it, its \"&\" too (REC-04)", () => {
    // The system takes a lone "&" for a mnemonic marker and drops it ("Auto-record Calls  Meetings"); "&&" shows one.
    const shown = (label: string) => label.replace(/&(&?)/g, "$1");
    expect(shown("Auto-record Calls & Meetings")).toBe("Auto-record Calls  Meetings");
    const withAmp = ACTIONS.filter((a) => a.label.includes("&"));
    expect(withAmp.map((a) => a.id)).toEqual(expect.arrayContaining(["live.autoRecord", "app.accountPlan", "help.setupHealth"]));
    for (const ctx of [mac, win]) {
      for (const a of ACTIONS) {
        for (const on of [false, true]) {
          const at: ActionContext = { ...ctx, state: a.state?.key ? { [a.state.key]: on } : a.state?.check ? { [a.state.check]: on } : {} };
          const [line] = nativeItems(menuItems([a.id], at));
          expect(shown(line.label!), a.id).toBe(actionLabel(a.id, at));
        }
      }
    }
    // Windows says actions.json's own words; a Mac the same in Title Case.
    for (const a of withAmp) {
      expect(shown(nativeItems(menuItems([a.id], win))[0].label!)).toBe(a.label);
      expect(shown(nativeItems(menuItems([a.id], mac))[0].label!).toLocaleLowerCase()).toBe(a.label.toLocaleLowerCase());
    }
  });

  it("a key press matches a command's shortcut on its platform", () => {
    const key = (key: string, mods: Partial<KeyboardEventInit> = {}) => new KeyboardEvent("keydown", { key, ...mods });
    expect(matchesShortcut(key("n", { metaKey: true }), "⌘N")).toBe(true);
    expect(matchesShortcut(key("N", { metaKey: true, shiftKey: true }), "⇧⌘N")).toBe(true);
    expect(matchesShortcut(key("n", { metaKey: true, shiftKey: true }), "⌘N")).toBe(false);
    expect(matchesShortcut(key(".", { metaKey: true }), "⌘.")).toBe(true);
    expect(matchesShortcut(key("n", { ctrlKey: true }), "⌘N")).toBe(false);
    expect(matchesShortcut(key("n", { ctrlKey: true, shiftKey: true }), "Ctrl+Shift+N")).toBe(true);
    expect(matchesShortcut(key("o", { ctrlKey: true }), "Ctrl+O")).toBe(true);
    expect(matchesShortcut(key(".", { ctrlKey: true }), "Ctrl+.")).toBe(true);
  });
});
