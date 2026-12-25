// FIX-05 (PLAN_V2_1_POLISH 3b): the Mac menu bar, made from the action list. The standard menus in the standard order,
// always the same items (greyed, never hidden, when they can't run), the state's words and ticks, macOS's own items
// for the standard commands, the Window and Help menus set as the app's.
import { afterEach, describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { ACTIONS, CONDITIONS, actionLabel, registerAction, runAction, shortcutClashes, shortcutOf, type ActionContext } from "./registry";
import { NAMED_KEYED_PLACES } from "../shell/NavRail";
import { CORE_RUNS, MENU_BAR, menuBarModel, menuBarProblems, type NativeEntry } from "./menuBar";
import { assistantMenuState, shareMenuState, type AssistantNow } from "./menuState";
import { setPeopleNames } from "../../lib/placeNames";

const mac: ActionContext = { platform: "macos" };
const offs: (() => void)[] = [];
afterEach(() => offs.splice(0).forEach((off) => off()));
const labels = (entries: readonly NativeEntry[]): string[] => entries.map((e) => (e.kind === "separator" ? "—" : e.kind === "native" ? `[${e.native}]` : e.label));
const menu = (title: string, ctx: ActionContext = mac) => menuBarModel(ctx).menus.find((m) => m.title === title)!;
const find = (entries: readonly NativeEntry[], action: string): NativeEntry | undefined => {
  for (const e of entries) {
    if ((e.kind === "item" || e.kind === "submenu") && e.action === action) return e;
    if (e.kind === "submenu") {
      const inner = find(e.items, action);
      if (inner) return inner;
    }
  }
  return undefined;
};

describe("the Mac menu bar (FIX-05)", () => {
  it("has the standard menus in the standard order, the Window and Help menus set as the app's", () => {
    const model = menuBarModel(mac);
    expect(model.menus.map((m) => m.title)).toEqual(["EchoLedger", "File", "Edit", "View", "Go", "Recording", "Live", "Window", "Help"]);
    expect(model.menus.find((m) => m.title === "Window")!.role).toBe("window");
    expect(model.menus.find((m) => m.title === "Help")!.role).toBe("help");
  });

  it("the EchoLedger menu: About, Settings…, Account & Plan…, Check for Updates…, Services, Hide, Hide Others, Show All, Quit", () => {
    expect(labels(menu("EchoLedger").items)).toEqual([
      "[about]", "—", "Settings…", "Account && Plan…", "Check for Updates…", "—", "[services]", "—", "[hide]", "[hideOthers]", "[showAll]", "—", "Quit EchoLedger",
    ]);
    // The core draws "&&" as one "&" (a single one would be taken for a mnemonic marker and dropped).
    // Settings and Quit are our own (Quit keeps a running recording first), with their keys.
    expect(find(menu("EchoLedger").items, "app.quit")).toMatchObject({ kind: "item", accelerator: "CmdOrCtrl+Q", enabled: true });
    expect(find(menu("EchoLedger").items, "app.settings")).toMatchObject({ accelerator: "CmdOrCtrl+,", enabled: true });
  });

  it("every word the core draws shows exactly as actions.json says it, its \"&\" too (REC-04)", () => {
    // The system takes a lone "&" for a mnemonic marker and drops it; "&&" shows one.
    const shown = (label: string) => label.replace(/&(&?)/g, "$1");
    let seen = 0;
    const walk = (entries: readonly NativeEntry[]) => {
      for (const e of entries) {
        if (e.kind === "separator") continue;
        if (e.kind === "submenu") walk(e.items);
        const action = e.kind === "submenu" ? e.action : e.kind === "item" && e.value === undefined ? e.action : e.kind === "native" ? e.action : undefined;
        if (!action || !e.label) continue;
        expect(shown(e.label), action).toBe(actionLabel(action, mac));
        seen += 1;
      }
    };
    for (const m of menuBarModel({ ...mac, state: { autoRecord: true } }).menus) walk(m.items);
    expect(seen).toBeGreaterThan(80);
    expect(shown((find(menu("Live").items, "live.autoRecord") as { label: string }).label)).toBe("Auto-record Calls & Meetings");
    expect(shown((find(menu("Help").items, "help.setupHealth") as { label: string }).label)).toBe("Setup & Health…");
  });

  it("File, Edit and View as the plan lists them, Title Case, with their keys", () => {
    expect(labels(menu("File").items)).toEqual([
      "Record Now", "New Voice Note", "New Project…", "—", "Import Audio Files…", "Open Recent", "Sync Now", "—", "[closeWindow]", "—",
      "Rename…", "Share", "Export…", "—", "Print Transcript…",
    ]);
    expect(labels(menu("Edit").items)).toEqual([
      "[undo]", "[redo]", "—", "[cut]", "[copy]", "[paste]", "Paste and Match Style", "Delete", "[selectAll]", "—", "Find",
    ]);
    const findMenu = menu("Edit").items.find((e) => e.kind === "submenu" && e.label === "Find") as Extract<NativeEntry, { kind: "submenu" }>;
    expect(labels(findMenu.items)).toEqual(["Find…", "Find Next", "Find Previous", "Use Selection for Find", "—", "Search Everything…"]);
    expect(labels(menu("View").items)).toEqual([
      "Hide Sidebar", "Hide Filters", "—", "As List", "As Table", "Sort By", "Group By", "Density", "—", "Transcript", "—", "Theme", "—",
      "Actual Size", "Zoom In", "Zoom Out", "—", "[fullscreen]",
    ]);
    expect(labels(menu("Go").items)).toEqual([
      "Back", "Forward", "—", "Library", "Projects", "Live", "Ask", "Activity", "—", "All Recordings", "Needs You", "Unread", "Audio Only", "Shared", "Trash", "My Views",
    ]);
    expect(labels(menu("Window").items)).toEqual(["[minimize]", "[maximize]", "—", "Show Recording Pill", "Show Captions Window", "Show Live Assist Card", "—", "[bringAllToFront]"]);
    expect(labels(menu("Help").items)).toEqual(["EchoLedger Help", "—", "Keyboard Shortcuts", "What's New", "Getting Started Tour", "—", "Setup && Health…", "Report a Problem…"]);
    expect(find(menu("File").items, "file.syncNow")).toMatchObject({ accelerator: "CmdOrCtrl+R" });
    expect(find(menu("File").items, "file.export")).toMatchObject({ accelerator: "Shift+CmdOrCtrl+E" });
  });

  it("every item is in actions.json, every action with a menu is in its menu, and no two share a key", () => {
    const ids = new Set<string>();
    const walk = (entries: readonly NativeEntry[]) => entries.forEach((e) => {
      // A sub-menu titled by itself (Find, Transcript, Theme) has no action of its own.
      if ((e.kind === "item" || e.kind === "submenu") && e.action) ids.add(e.action);
      if (e.kind === "native") ids.add(e.action);
      if (e.kind === "submenu") walk(e.items);
    });
    // Each side of ca_privacy_v2 (the timed hide before it, Show in screen shares › with it), of ca_names (Go ›
    // Assistant with it) and of sidebar_custom (View › Customize sidebar… with it).
    for (const ctx of [mac, { ...mac, state: { privacyV2: true } }, { ...mac, state: { assistantNames: true } }, { ...mac, state: { sidebarCustom: true } }]) {
      for (const m of menuBarModel(ctx, { "file.openRecent": [{ value: "r1", label: "Bilal Usmani" }] }).menus) walk(m.items);
    }
    for (const id of ids) expect(ACTIONS.some((a) => a.id === id), id).toBe(true);
    for (const a of ACTIONS.filter((x) => x.menu)) expect(ids.has(a.id), `${a.id} (${a.menu}) is not in the menu bar`).toBe(true);
    expect(shortcutClashes()).toEqual([]);
    // The layout names only actions that exist, and every one that has a menu.
    expect(MENU_BAR.length).toBe(9);
    expect(menuBarProblems()).toEqual([]);
  });

  it("the Go menu follows the assistant's names: Library ⌘1, Projects ⌘2, Assistant ⌘3, Ask ⌘4, Tools ⌘5, Activity ⌘6 with ca_names", () => {
    const go = (ctx: ActionContext) => menu("Go", ctx).items
      .filter((e): e is Extract<NativeEntry, { kind: "item" }> => e.kind === "item" && /^go\.(library|projects|coach|live|ask|activity)$/.test(e.action))
      .map((e) => `${e.label} ${e.accelerator}`);
    expect(go(mac), "before the new names, as it was").toEqual(["Library CmdOrCtrl+1", "Projects CmdOrCtrl+2", "Live CmdOrCtrl+3", "Ask CmdOrCtrl+4", "Activity CmdOrCtrl+5"]);
    expect(go({ ...mac, state: { assistantNames: true } })).toEqual([
      "Library CmdOrCtrl+1", "Projects CmdOrCtrl+2", "Assistant CmdOrCtrl+3", "Ask CmdOrCtrl+4", "Tools CmdOrCtrl+5", "Activity CmdOrCtrl+6",
    ]);
    expect(shortcutClashes(ACTIONS, true)).toEqual([]);
    // The rail's own keys say the same: each place's key is its place in NavRail's NAMED_KEYED_PLACES.
    NAMED_KEYED_PLACES.forEach((place, i) => {
      expect(shortcutOf(`go.${place}`, "macos", true), place).toBe(`⌘${i + 1}`);
      expect(shortcutOf(`go.${place}`, "windows", true), place).toBe(`Ctrl+${i + 1}`);
    });
    // Picked, each goes to its place.
    const went: string[] = [];
    for (const p of ["coach", "live", "activity"]) offs.push(registerAction(`go.${p}`, () => void went.push(p)));
    const named = { ...mac, state: { assistantNames: true } };
    for (const id of ["go.coach", "go.live", "go.activity"]) expect(runAction(id, named), id).toBe(true);
    expect(went).toEqual(["coach", "live", "activity"]);
  });

  it("the web's copy of the action list is the same file", () => {
    const here = dirname(fileURLToPath(import.meta.url));
    expect(readFileSync(join(here, "../../../../web/resources/js/actions.json"), "utf8")).toBe(readFileSync(join(here, "actions.json"), "utf8"));
  });

  it("an item that can't run now is greyed, never hidden; it runs once something here can", () => {
    expect(find(menu("Go").items, "go.library")).toMatchObject({ enabled: false });
    offs.push(registerAction("go.library", () => undefined));
    expect(find(menu("Go").items, "go.library")).toMatchObject({ enabled: true });
    // Conditions: Stop Recording only while recording.
    offs.push(registerAction("live.stopRecording", () => undefined));
    expect(find(menu("Live").items, "live.stopRecording")).toMatchObject({ enabled: false });
    expect(find(menu("Live", { ...mac, state: { recording: true } }).items, "live.stopRecording")).toMatchObject({ enabled: true });
  });

  it("the words and ticks follow the app: Hide/Show Sidebar, Pause/Resume, the Auto-record tick, the theme's", () => {
    for (const id of ["view.sidebar", "live.pauseRecording", "live.autoRecord", "view.themeDark"]) offs.push(registerAction(id, () => undefined));
    const now = (state: ActionContext["state"]) => ({ ...mac, state });
    expect(find(menu("View", now({ sidebarHidden: true })).items, "view.sidebar")).toMatchObject({ label: "Show Sidebar" });
    expect(find(menu("Live", now({ recording: true, paused: true })).items, "live.pauseRecording")).toMatchObject({ label: "Resume Recording", enabled: true });
    expect(find(menu("Live", now({ autoRecord: true })).items, "live.autoRecord")).toMatchObject({ checked: true });
    expect(find(menu("Live", now({ autoRecord: false })).items, "live.autoRecord")).toMatchObject({ checked: false });
    const theme = find(menu("View", now({ themeDark: true })).items, "view.themeDark");
    expect(theme).toMatchObject({ checked: true });
  });

  it("the core's own commands (hiding from shares, the recording's, captions, the pill) need no page: enabled by their conditions, with their look rule", () => {
    const rust = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "..", "..", "src-tauri", "src", "native_menu.rs"), "utf8");
    const listed = rust.slice(rust.indexOf("pub const CORE_RUNS"), rust.indexOf("];", rust.indexOf("pub const CORE_RUNS")));
    expect([...listed.matchAll(/"([a-z]+\.[A-Za-z0-9]+)"/g)].map((m) => m[1])).toEqual([...CORE_RUNS]);
    // Nothing on the page answers them: still enabled (the core does), by their conditions.
    const live = (state: ActionContext["state"] = {}) => menu("Live", { ...mac, state }).items;
    for (const id of ["live.hide15", "live.hide60", "live.hideUntilQuit", "live.hideWindowsNow", "live.captions", "live.autoRecord"]) {
      expect(find(live(), id), id).toMatchObject({ enabled: true });
    }
    expect(find(live(), "live.stopHiding")).toMatchObject({ enabled: false });
    expect(find(live({ hiding: true }), "live.stopHiding")).toMatchObject({ enabled: true });
    expect(find(live(), "live.pauseRecording")).toMatchObject({ enabled: false });
    expect(find(live({ recording: true }), "live.pauseRecording")).toMatchObject({
      enabled: true, core: { when: ["recording"], state: "paused", off: "Pause Recording", on: "Resume Recording", check: null },
    });
    expect(find(live(), "live.autoRecord")).toMatchObject({ core: { check: "autoRecord" } });
    expect(find(menu("Window").items, "window.pill")).toMatchObject({ enabled: true, core: { state: "pillShown", off: "Show Recording Pill", on: "Hide Recording Pill" } });
    // A page command carries no rule (the core greys it with no page).
    expect(find(menu("Go").items, "go.library")).not.toHaveProperty("core");
    // Every condition and state the core follows is one the page has, and the core knows each a core command uses.
    const appMenu = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "..", "..", "src-tauri", "src", "app_menu.rs"), "utf8");
    const known = [...appMenu.slice(appMenu.indexOf("pub const CORE_KEYS"), appMenu.indexOf("];", appMenu.indexOf("pub const CORE_KEYS"))).matchAll(/"(\w+)"/g)].map((m) => m[1]);
    for (const id of CORE_RUNS) {
      const a = ACTIONS.find((x) => x.id === id)!;
      for (const key of [...a.when, a.state?.key, a.state?.check, ...(a.state?.words ?? []).map((w) => w.key)].filter(Boolean) as string[]) expect(known, `${id}: ${key}`).toContain(key);
      for (const key of a.when) expect(Object.keys(CONDITIONS), `${id}: ${key}`).toContain(key);
    }
  });

  it("the panic hide says what it hides: Hide EchoLedger Windows Now with its shortcut, then Show EchoLedger Windows while it is on", () => {
    const live = (state: ActionContext["state"] = {}) => menu("Live", { ...mac, state }).items;
    const at = (state: ActionContext["state"] = {}) => labels(live(state));
    expect(at().slice(at().indexOf("Hide EchoLedger Windows Now"), at().indexOf("Hide EchoLedger Windows Now") + 2)).toEqual(["Hide EchoLedger Windows Now", "Show EchoLedger Windows"]);
    // The shortcut the person set, as it is now; none when it was cleared.
    expect(find(live({ hideAllShortcut: "CommandOrControl+Alt+Shift+P" }), "live.hideWindowsNow")).toMatchObject({ accelerator: "CommandOrControl+Alt+Shift+P", enabled: true });
    expect(find(live({ hideAllShortcut: "" }), "live.hideWindowsNow")).toMatchObject({ accelerator: null });
    // Capture screen now too: the keys the person set, none when cleared, the file's until the settings are read.
    const capture = (state: ActionContext["state"]) => find(live({ recording: true, screensOn: true, ...state }), "live.captureScreen");
    expect(capture({ captureScreenShortcut: "Control+Alt+Super+P" })).toMatchObject({ accelerator: "Control+Alt+Super+P" });
    expect(capture({ captureScreenShortcut: "" })).toMatchObject({ accelerator: null });
    expect(capture({})).toMatchObject({ accelerator: "Ctrl+Alt+CmdOrCtrl+M" });
    // Show EchoLedger Windows only while that hide is on; the core keeps it so with no page.
    expect(find(live(), "live.showWindows")).toMatchObject({ enabled: false, core: { when: ["windowsHidden"] } });
    expect(find(live({ windowsHidden: true }), "live.showWindows")).toMatchObject({ enabled: true });
    // No item says "live words" any more: the words say which windows go.
    expect(JSON.stringify(menuBarModel(mac))).not.toMatch(/live words/i);
  });

  it("Capture screen now: one name, its shortcut on the item, offered only in a recording whose screens are on (MOM-01)", () => {
    const live = (state: ActionContext["state"] = {}) => menu("Live", { ...mac, state }).items;
    // A Mac's menu bar title-cases every item, as it does the others.
    expect(labels(live())).toContain("Capture Screen Now");
    expect(find(live({ recording: true, screensOn: true, captureScreenShortcut: "CommandOrControl+Control+Alt+M" }), "live.captureScreen"))
      .toMatchObject({ accelerator: "CommandOrControl+Control+Alt+M", enabled: true, core: { when: ["recording", "screensOn", "notPaused"] } });
    // Greyed while the recording is paused (REC-01 follow-up), as Record's menu has it.
    expect(find(live({ recording: true, screensOn: true, paused: true }), "live.captureScreen")).toMatchObject({ enabled: false });
    expect(find(live({ recording: true, screensOn: false }), "live.captureScreen")).toMatchObject({ enabled: false });
    expect(find(live({ recording: false, screensOn: true }), "live.captureScreen")).toMatchObject({ enabled: false });
    expect(find(live({ recording: true, screensOn: true, captureScreenShortcut: "" }), "live.captureScreen")).toMatchObject({ accelerator: null });
  });

  it("Hide from Screen Shares is one set in every menu: the menu bar's words are the menu bar icon's and the Dock's (native_menu.rs)", () => {
    const rust = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "..", "..", "src-tauri", "src", "native_menu.rs"), "utf8");
    const block = rust.slice(rust.indexOf("pub const HIDE_FROM_SHARES:"), rust.indexOf("];", rust.indexOf("pub const HIDE_FROM_SHARES:")));
    const stop = rust.slice(rust.indexOf("pub const STOP_HIDING:"), rust.indexOf(";", rust.indexOf("pub const STOP_HIDING:")));
    const rows = [...`${block}${stop}`.matchAll(/\("([a-zA-Z0-9.]+)", "action:([a-zA-Z0-9.]+)", "([^"]+)", "([^"]+)"\)/g)].map((m) => m.slice(1));
    expect(rows.map((r) => r[0])).toEqual(["live.hide15", "live.hide60", "live.hideUntilQuit", "live.hideUntilOff", "live.stopHiding"]);
    for (const [id, action, win, macWords] of rows) {
      expect(action).toBe(id);
      expect(actionLabel(id, { platform: "windows" }), id).toBe(win);
      expect(actionLabel(id, { platform: "macos" }), id).toBe(macWords);
    }
    // The menu bar's sub-menu: the same four, a line, Stop Hiding.
    const set = find(menu("Live").items, "live.hideFromShares");
    expect(set && set.kind === "submenu" ? labels(set.items) : []).toEqual(["For 15 Minutes", "For 1 Hour", "Until I Quit", "Until I Turn It Off", "—", "Stop Hiding"]);
  });

  it("Space, ⌘← and ⌘→ are greyed while typing, so they keep their text meaning", () => {
    for (const id of ["recording.playPause", "recording.skipBack", "recording.skipForward"]) offs.push(registerAction(id, () => undefined));
    const ctx = (typing: boolean): ActionContext => ({ ...mac, targets: ["r1"], state: { typing, hasAudio: true } });
    for (const id of ["recording.playPause", "recording.skipBack", "recording.skipForward"]) {
      expect(find(menu("Recording", ctx(false)).items, id), id).toMatchObject({ enabled: true });
      expect(find(menu("Recording", ctx(true)).items, id), id).toMatchObject({ enabled: false });
    }
  });

  it("a sub-menu's choices come from the page (Sort By ›, Labels ›), each sending its action with its value", () => {
    const model = menuBarModel(mac, { "view.sortBy": [{ value: "newest", label: "Newest First", checked: true }, { value: "oldest", label: "Oldest First" }] });
    const sort = find(model.menus.find((m) => m.title === "View")!.items, "view.sortBy") as Extract<NativeEntry, { kind: "submenu" }>;
    expect(sort.items).toEqual([
      { kind: "item", action: "view.sortBy", value: "newest", label: "Newest First", accelerator: null, enabled: false, checked: true },
      { kind: "item", action: "view.sortBy", value: "oldest", label: "Oldest First", accelerator: null, enabled: false, checked: false },
    ]);
    // A sub-menu with nothing to choose is greyed.
    expect(find(model.menus.find((m) => m.title === "Recording")!.items, "recording.labels")).toMatchObject({ kind: "submenu", enabled: false });
  });

  describe("the Call menu's assistant items follow what it is doing (V23-01)", () => {
    const at = (now: AssistantNow, names = true, more: ActionContext["state"] = {}) => ({ ...mac, state: { ...assistantMenuState(now), assistantNames: names, ...more } });
    const call = (now: AssistantNow, names = true) => menu(names ? "Call" : "Live", at(now, names)).items;
    const item = (now: AssistantNow, id: string, names = true) => find(call(now, names), id) as Extract<NativeEntry, { kind: "item" }>;
    const look = (now: AssistantNow, id: string, names = true) => ({ label: item(now, id, names).label, enabled: item(now, id, names).enabled });

    it("is titled Call with the new name, Live before it, and keeps the recording's controls", () => {
      expect(menuBarModel(at("off")).menus.map((m) => m.title)).toEqual(["EchoLedger", "File", "Edit", "View", "Go", "Recording", "Call", "Window", "Help"]);
      expect(menuBarModel(at("off", false)).menus.map((m) => m.title)).toContain("Live");
      expect(labels(call("off")).slice(0, 7)).toEqual(["Stop Recording", "Pause Recording", "Capture Screen Now", "—", "Start Call Assistant…", "Show Assistant Card", "Stop Call Assistant"]);
      expect(ACTIONS.filter((a) => a.menu === "Live")).toEqual([]);
    });

    it("says Start only while nothing runs, the state's line while it does, and Stop as the moment needs", () => {
      expect(look("off", "live.startAssist")).toEqual({ label: "Start Call Assistant…", enabled: true });
      expect(look("off", "live.startAssist", false)).toEqual({ label: "Start Live Assist…", enabled: true });
      expect(look("call", "live.startAssist")).toEqual({ label: "Get Help on This Call", enabled: true });
      expect(look("listening", "live.startAssist")).toEqual({ label: "Call Assistant is listening", enabled: false });
      expect(look("listening", "live.startAssist", false)).toEqual({ label: "Live Assist is listening", enabled: false });
      expect(look("reconnecting", "live.startAssist")).toEqual({ label: "Call Assistant is reconnecting…", enabled: false });
      expect(look("armed", "live.startAssist")).toEqual({ label: "Call Assistant is ready for your call", enabled: false });
      expect(look("no_minutes", "live.startAssist")).toEqual({ label: "No live minutes left this month", enabled: false });
      expect(look("practice", "live.startAssist")).toEqual({ label: "Practice is running", enabled: false });
      expect(look("listening", "live.assistCard")).toEqual({ label: "Hide Assistant Card", enabled: true });
      expect(look("card_hidden", "live.assistCard")).toEqual({ label: "Show Assistant Card", enabled: true });
      expect(look("card_hidden", "live.assistCard", false)).toEqual({ label: "Show Live Assist Card", enabled: true });
      expect(look("off", "live.assistCard")).toEqual({ label: "Show Assistant Card", enabled: false });
      expect(look("listening", "live.stopAssist")).toEqual({ label: "Stop Call Assistant", enabled: true });
      expect(look("practice", "live.stopAssist")).toEqual({ label: "End Practice", enabled: true });
      expect(look("armed", "live.stopAssist")).toEqual({ label: "Stop Waiting", enabled: true });
      expect(look("off", "live.stopAssist")).toEqual({ label: "Stop Call Assistant", enabled: false });
      for (const now of ["armed", "listening", "card_hidden", "practice", "reconnecting"] as const) {
        for (const names of [true, false]) expect(labels(call(now, names)).filter((l) => l.startsWith("Start") && /Assist/.test(l)), now).toEqual([]);
      }
      // A practice's card is the practice card; a reconnect keeps the card's real place.
      expect(look("practice", "live.assistCard")).toEqual({ label: "Show Practice Card", enabled: true });
      expect(look("reconnecting", "live.assistCard")).toEqual({ label: "Hide Assistant Card", enabled: true });
      expect(look("reconnecting_card_hidden", "live.assistCard")).toEqual({ label: "Show Assistant Card", enabled: true });
      expect(look("reconnecting_card_hidden", "live.startAssist")).toEqual({ label: "Call Assistant is reconnecting…", enabled: false });
      // Practice an Interview…: one label everywhere (the tray's and the Dock's too), run by the core.
      expect(look("no_minutes", "live.practice")).toEqual({ label: "Practice an Interview…", enabled: true });
      expect(CORE_RUNS).toEqual(expect.arrayContaining(["live.practice", "live.openAssistant"]));
      // Window › Show Assistant Card follows the same state.
      expect(find(menu("Window", at("listening")).items, "window.assistCard")).toMatchObject({ label: "Hide Assistant Card", enabled: true });
      expect(find(menu("Window", at("off")).items, "window.assistCard")).toMatchObject({ label: "Show Assistant Card", enabled: false });
    });

    it("hands the core each state's words, so they follow with no page (app_menu.rs CoreItem words)", () => {
      expect(item("off", "live.startAssist").core).toMatchObject({
        when: ["assistantIdle"], state: null, off: "Start Call Assistant…",
        words: expect.arrayContaining([{ key: "assistantRunning", label: "Call Assistant is listening" }, { key: "assistantCall", label: "Get Help on This Call" }]),
      });
      expect(item("off", "live.stopAssist").core).toMatchObject({ off: "Stop Call Assistant", words: [{ key: "assistantPractice", label: "End Practice" }, { key: "assistantArmed", label: "Stop Waiting" }] });
      expect(item("off", "live.assistCard").core).toMatchObject({ state: "assistCardShown", off: "Show Assistant Card", on: "Hide Assistant Card" });
      expect(item("off", "live.assistCard", false).core).toMatchObject({ off: "Show Live Assist Card", on: "Hide Live Assist Card" });
      // Every state key the core reads is the page's.
      const appMenu = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "..", "..", "src-tauri", "src", "app_menu.rs"), "utf8");
      for (const key of Object.keys(assistantMenuState("off"))) expect(appMenu).toContain(`"${key}" =>`);
      for (const key of ["assistantIdle", "assistantRunning", "assistantStoppable"]) expect(Object.keys(CONDITIONS)).toContain(key);
    });

    it("the main window says the assistant's state and name to the menus (MainApp useMenuPart)", () => {
      const main = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "..", "views", "main", "MainApp.tsx"), "utf8");
      expect(main).toContain("...assistantMenuState(status?.assistant), captionsWindowShown: !!status?.captionsLive, assistantNames: ui.flags.ca_names,");
      expect(assistantMenuState("card_hidden")).toEqual({
        assistantRunning: true, assistantPractice: false, assistantReconnecting: false, assistantArmed: false, assistantNoMinutes: false, assistantCall: false, assistCardShown: false,
      });
      expect(assistantMenuState(undefined).assistantRunning).toBe(false);
      // Without a state (another menu), Start can still run.
      expect(CONDITIONS.assistantIdle({ platform: "macos" })).toBe(true);
    });
  });

  it("V23-11: with ca_privacy_v2 the Call menu has Show in Screen Shares › (ticked while shown, a closed window greyed) for the timed hide", () => {
    const share = shareMenuState({ windows: [
      { which: "main", shown: false, open: true }, { which: "pill", shown: false, open: true },
      { which: "captions", shown: true, open: true }, { which: "card", shown: false, open: false },
    ] });
    const items = menu("Live", { ...mac, state: share }).items;
    expect(find(items, "live.hideFromShares")).toBeUndefined();
    const sub = find(items, "live.showInShares") as Extract<NativeEntry, { kind: "submenu" }>;
    expect(sub.label).toBe("Show in Screen Shares");
    expect(sub.items.map((e) => (e.kind === "item" ? [e.label, e.checked, e.enabled] : null))).toEqual([
      ["Main Window", false, true], ["Recording Controls", false, true], ["Captions", true, true], ["Live Assist Card", false, false],
    ]);
    expect(find(menu("Call", { ...mac, state: { ...share, assistantNames: true } }).items, "live.shareCard")).toMatchObject({ label: "Assistant Card", core: { check: "shareShownCard", when: ["shareOpenCard"] } });
    // Without the flag, the timed hide as before.
    const before = menu("Live", { ...mac, state: shareMenuState(null) }).items;
    expect(find(before, "live.hideFromShares")).toBeDefined();
    expect(find(before, "live.showInShares")).toBeUndefined();
    // The main window says them from the status.
    const main = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "..", "views", "main", "MainApp.tsx"), "utf8");
    expect(main).toContain("...shareMenuState(status?.shareWindows),");
  });

  it("Go says People & Projects while md_people is on, at the same place with the same keys, and the menu is made again when the flag comes", () => {
    const before = menu("Go").items;
    expect(find(before, "go.projects")).toMatchObject({ label: "Projects", accelerator: "CmdOrCtrl+2" });
    setPeopleNames(true);
    offs.push(() => setPeopleNames(false));
    const items = menu("Go", { ...mac, state: { peopleNames: true } }).items;
    // The core draws "&&" as one "&".
    expect(find(items, "go.projects")).toMatchObject({ label: "People && Projects", accelerator: "CmdOrCtrl+2" });
    expect(labels(items).map((label) => label.replace("People && Projects", "Projects"))).toEqual(labels(before));
    const main = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "..", "views", "main", "MainApp.tsx"), "utf8");
    expect(main).toContain("peopleNames: ui.flags.md_people,");
  });
});
