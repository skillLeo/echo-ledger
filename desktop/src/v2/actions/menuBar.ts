// FIX-05 (PLAN_V2_1_POLISH 3b): the Mac menu bar, made from the action list (actions.json, UX-21). The layout below is
// the plan's, menu by menu; the words, keys, ticks and greying come from the registry and the app's state, so the
// same command reads and behaves the same in every menu. Rules (3b): the standard menus in the standard order; always
// the same items, an item that can't run now greyed, never hidden; show/hide items say the current state; Title Case.
// macOS's own items (About, Services, Hide, Undo, Copy, Minimize, Full Screen…) are the system's (`native`). The page
// sends the model to the core (app_menu_set), which draws it; a pick comes back as `menu:action`, run by the registry.
// The menus' and items' words are the window's language (D-248), Title Case in English only; useMenuBar draws the bar
// again when the language changes. macOS's own items get their words too (the core may draw them with them); every word
// the core draws has its "&" written "&&" (nativeWords: the core's menus take a single "&" for a mnemonic marker).
import { ACTIONS, CONDITIONS, accelerator, actionLabel, available, canRun, findAction, keysOf, namesIn, nativeWords, personKeys, type ActionContext } from "./registry";
import { t } from "../../i18n";

/** One place in the layout: an action, a line, or a sub-menu (its own title, or an action's; its choices from the page). */
export type Layout = string | { title?: string; action?: string; item?: string; items?: readonly Layout[]; choices?: true; after?: readonly Layout[];
  only?: "privacyV2" | "notPrivacyV2" | "assistantNames" | "notAssistantNames" | "sidebarCustom" };
export const LINE = "-";

/** The menus, in the plan's order (3b, FIX-05). */
export const MENU_BAR: readonly { title: string; role?: "window" | "help"; items: readonly Layout[] }[] = [
  { title: "EchoLedger", items: ["app.about", LINE, "app.settings", "app.accountPlan", "app.checkUpdates", LINE, "app.services", LINE, "app.hide", "app.hideOthers", "app.showAll", LINE, "app.quit"] },
  {
    title: "File",
    items: [
      "file.newRecording", "file.newVoiceNote", "file.newProject", LINE,
      "file.importAudio", { action: "file.openRecent", choices: true, after: [LINE, "file.clearRecent"] }, "file.syncNow", LINE,
      "file.closeWindow", LINE,
      "file.rename", { action: "file.share", items: ["file.copyLink", "file.shareWithPeople"] }, "file.export", LINE,
      "file.printTranscript",
    ],
  },
  {
    title: "Edit",
    items: [
      "edit.undo", "edit.redo", LINE,
      "edit.cut", "edit.copy", "edit.paste", "edit.pasteMatchStyle", "edit.delete", "edit.selectAll", LINE,
      { title: "Find", items: ["edit.find", "edit.findNext", "edit.findPrevious", "edit.useSelectionForFind", LINE, "edit.searchEverything"] },
    ],
  },
  {
    title: "View",
    items: [
      // View › Customize sidebar… only while the person's own sidebar is on (sidebar_custom, 2.0.0-cg).
      "view.sidebar", { item: "view.customizeSidebar", only: "sidebarCustom" }, "view.filters", LINE,
      "view.asList", "view.asTable", { action: "view.sortBy", choices: true }, { action: "view.groupBy", choices: true }, { action: "view.density", choices: true }, LINE,
      { title: "Transcript", items: ["view.timestamps", "view.speakerNames", { title: "Script", items: ["view.scriptUrdu", "view.scriptRomanUrdu"] }] }, LINE,
      { title: "Theme", items: ["view.themeLight", "view.themeDark", "view.themeSystem", LINE, "view.compactRail"] }, LINE,
      "view.actualSize", "view.zoomIn", "view.zoomOut", LINE,
      "view.fullScreen",
    ],
  },
  {
    title: "Go",
    items: [
      "go.back", "go.forward", LINE,
      // The places in the rail's order: Live third before the assistant's new names (ca_names), Assistant third and
      // Tools fifth with them.
      "go.library", "go.projects", { item: "go.live", only: "notAssistantNames" }, { item: "go.coach", only: "assistantNames" }, "go.ask",
      { item: "go.live", only: "assistantNames" }, "go.activity", LINE,
      "go.allRecordings", "go.needsYou", "go.unread", "go.audioOnly", "go.shared", "go.trash", { action: "go.myViews", choices: true },
    ],
  },
  {
    title: "Recording",
    items: [
      "recording.open", "recording.details", LINE,
      "recording.playPause", "recording.skipBack", "recording.skipForward", { action: "recording.playbackSpeed", choices: true }, "recording.skipSilence", LINE,
      "recording.transcribe", { action: "recording.translate", choices: true }, "recording.ask", LINE,
      "recording.pin", "recording.important", "recording.unread", { action: "recording.labels", choices: true }, { action: "recording.moveToProject", choices: true },
      "recording.keepForever", LINE,
      "file.copyLink", "recording.copyTranscript", LINE,
      "recording.moveToTrash", "recording.deleteNow",
    ],
  },
  {
    // The recording's controls and the assistant's items, which follow what it is doing (V23-01): "Live" until the
    // assistant has its new name (ca_names).
    title: "Call",
    items: [
      "live.stopRecording", "live.pauseRecording", "live.captureScreen", LINE,
      "live.startAssist", "live.assistCard", "live.stopAssist", "live.practice", "live.pastReports",
      "live.translate", "live.captions", "live.dictation", LINE,
      "live.autoRecord", LINE,
      // With ca_privacy_v2 (V23-11) the four windows' own switches, as the tray's and the pill's; before it, the main
      // window's timed hide (now in Settings).
      { action: "live.hideFromShares", items: ["live.hide15", "live.hide60", "live.hideUntilQuit", "live.hideUntilOff", LINE, "live.stopHiding"], only: "notPrivacyV2" },
      { action: "live.showInShares", items: ["live.shareMain", "live.sharePill", "live.shareCaptions", "live.shareCard"], only: "privacyV2" },
      "live.hideWindowsNow", "live.showWindows", "live.shareCheck",
    ],
  },
  { title: "Window", role: "window", items: ["window.minimize", "window.zoom", LINE, "window.pill", "window.captions", "window.assistCard", LINE, "window.bringAllToFront"] },
  { title: "Help", role: "help", items: ["help.help", LINE, "help.shortcuts", "help.whatsNew", "help.tour", LINE, "help.setupHealth", "help.reportProblem"] },
];

/**
 * The menus' and titled sub-menus' names that mean something else elsewhere in the catalogue (Edit's ترمیم, not the
 * button's ترمیم کریں; the View menu, not the layout; Find's menu, not the button): a key of their own (context.ts).
 */
const TITLE_KEYS: Readonly<Record<string, string>> = { Edit: "actions_context.menu_edit", View: "actions_context.menu_view", Find: "actions_context.menu_find" };
/** A menu's or a titled sub-menu's name in the window's language (EchoLedger, the app's own menu, as it is). */
export const menuTitleWords = (title: string) => t(TITLE_KEYS[title] ?? title);
const menuTitle = (title: string) => nativeWords(menuTitleWords(title));

/** What the core draws (app_menu.rs): our items, macOS's own, lines and sub-menus. */
export type { NativeBarEntry as NativeEntry, NativeMenuBar } from "../../lib/ipc";
import type { NativeBarEntry as NativeEntry, NativeMenuBar } from "../../lib/ipc";

/**
 * A sub-menu's choices, from the page that has them (Sort By's orders, Labels' labels): each sends its action with its
 * value, an id we build (the sort key, the label's id, the project's id), never the words shown.
 */
export type MenuChoices = Partial<Record<string, readonly { value: string; label: string; checked?: boolean }[]>>;

/** Answered by the core itself, with or without the page: Settings… and Quit (it keeps a running recording first). */
export const CORE_ACTIONS: ReadonlySet<string> = new Set(["app.settings", "app.quit"]);

/**
 * The core's own commands (native_menu.rs CORE_RUNS, the same list): run by the core, page or not, as the tray's are,
 * so they are enabled by their conditions alone; with no page the core keeps their words, greying and ticks in step.
 */
export const CORE_RUNS: readonly string[] = [
  "file.newRecording", "file.newVoiceNote", "live.startAssist", "live.assistCard", "live.stopAssist", "live.openAssistant", "live.practice",
  "live.stopRecording", "live.pauseRecording", "live.captureScreen", "live.captions", "live.autoRecord", "live.hideFromShares",
  "live.hide15", "live.hide60", "live.hideUntilQuit", "live.hideUntilOff", "live.stopHiding", "live.hideWindowsNow", "live.showWindows",
  "window.pill", "window.assistCard", "live.showInShares", "live.shareMain", "live.sharePill", "live.shareCaptions", "live.shareCard",
];

/**
 * A system-wide shortcut the person set (Settings › Shortcuts), shown on its item as it is now (registry's personKeys,
 * as Record's menu shows it): Hide EchoLedger Windows Now and Capture Screen Now carry theirs (Tauri's form,
 * "CommandOrControl+Alt+Shift+P"), none when cleared; the file's until the settings are read.
 */
function itemKeys(id: string, mac: string | null, at: ActionContext): string | null {
  const own = personKeys(id, at);
  return own === undefined ? menuKey(mac) : own;
}

/**
 * A core command's look rule for the core (app_menu.rs CoreItem): its conditions, the state its words follow, its tick,
 * and its state words (the assistant's), each said as it would be with only its state on.
 */
function coreItem(id: string, at: ActionContext) {
  const a = findAction(id)!;
  const key = a.state?.key ?? null;
  const words = (on: boolean) => (key ? nativeWords(actionLabel(id, { ...at, state: { ...at.state, [key]: on } })) : null);
  const none = Object.fromEntries((a.state?.words ?? []).map((w) => [w.key, false]));
  const alone = (state: string) => ({ ...none, [state]: true });
  // With state words and no state key, `off` is its own label (none of them on).
  const own = a.state?.words && !key ? nativeWords(actionLabel(id, { ...at, state: { ...at.state, ...none } })) : null;
  return {
    when: [...a.when], state: key, off: key ? words(false) : own, on: words(true), check: a.state?.check ?? null,
    ...(a.state?.words ? { words: a.state.words.map((w) => ({ key: w.key, label: nativeWords(actionLabel(id, { ...at, state: { ...at.state, ...alone(w.key) } })) })) } : {}),
  };
}

/**
 * Keys with no modifier (Space, Return) are shown in the plan, but a menu key with no modifier would take the key from a
 * text field before the field sees it: they stay the page's own keys, not the menu's.
 */
const menuKey = (shortcut: string | null) => (shortcut && /^[⌃⌥⇧⌘]/.test(shortcut) ? accelerator(shortcut) : null);

/**
 * The menu bar for this moment (pure): the app's state in `ctx`, the sub-menus' choices from the pages, and the kinds
 * of thing the focused page's commands are for (each item greyed by whether something answers it for one of them).
 */
export function menuBarModel(ctx: ActionContext, choices: MenuChoices = {}, kinds: readonly string[] = []): NativeMenuBar {
  const at = { ...ctx, platform: "macos" as const };
  const runs = (id: string) => kinds.some((kind) => canRun(id, kind)) || canRun(id, ctx.kind);
  const entry = (layout: Layout): NativeEntry => {
    if (layout === LINE) return { kind: "separator" };
    // One item for one side of a flag only (`only`): the item itself.
    if (typeof layout === "object" && layout.item) return entry(layout.item);
    if (typeof layout === "string") {
      const action = findAction(layout);
      if (!action) throw new Error(`${layout} is not in actions.json`);
      // macOS's own item (Undo, Copy, Minimize…): the system's action and key, with its words in the window's language.
      if (action.native && !CORE_ACTIONS.has(action.id)) return { kind: "native", action: action.id, native: action.native, label: nativeWords(actionLabel(action.id, at)) };
      const core = CORE_RUNS.includes(action.id);
      const enabled = CORE_ACTIONS.has(action.id) || ((core || runs(action.id)) && available(action.id, at));
      return {
        kind: "item", action: action.id, label: nativeWords(actionLabel(action.id, at)), accelerator: itemKeys(action.id, keysOf(action, "macos", namesIn(at)), at), enabled,
        checked: action.state?.check ? !!at.state?.[action.state.check] : null,
        ...(core ? { core: coreItem(action.id, at) } : {}),
      };
    }
    const label = layout.title !== undefined ? menuTitle(layout.title) : layout.action ? nativeWords(actionLabel(layout.action, at)) : "";
    if (layout.choices && layout.action) {
      const id = layout.action;
      const can = runs(id) && available(id, at);
      const items: NativeEntry[] = (choices[id] ?? []).map((c) => ({
        kind: "item", action: id, value: c.value, label: nativeWords(c.label), accelerator: null, enabled: can, checked: !!c.checked,
      }));
      // What follows the choices (Open Recent's Clear Menu), only when there are choices to follow.
      const after = items.length ? (layout.after ?? []).map(entry) : [];
      return { kind: "submenu", action: id, label, enabled: can && items.length > 0, items: [...items, ...after] };
    }
    return { kind: "submenu", action: layout.action, label, enabled: true, items: (layout.items ?? []).map(entry) };
  };
  // Start Dictation, Emoji & Symbols and AutoFill are macOS's own: it adds them to the menu with the edit items,
  // whatever its title (checked on macOS 27 with the Urdu bar: ترمیم gets them), so none are sent from here (D-252).
  const title = (m: (typeof MENU_BAR)[number]) => menuTitle(m.title === "Call" && !namesIn(ctx) ? "Live" : m.title);
  // A layout for one side of a flag only (Show in screen shares › or the timed hide).
  const here = (l: Layout) => typeof l !== "object" || !l.only || (CONDITIONS[l.only]?.(ctx) ?? false);
  return { menus: MENU_BAR.map((m) => ({ title: title(m), ...(m.role ? { role: m.role } : {}), items: m.items.filter(here).map(entry) })) };
}

/** Every action id the layout names (for its own checks). */
export function menuBarActions(): string[] {
  const out: string[] = [];
  const walk = (items: readonly Layout[]) => items.forEach((l) => {
    if (typeof l === "string") { if (l !== LINE) out.push(l); return; }
    if (l.action) out.push(l.action);
    if (l.item) out.push(l.item);
    if (l.items) walk(l.items);
    if (l.after) walk(l.after);
  });
  MENU_BAR.forEach((m) => walk(m.items));
  return out;
}

/** The layout names only actions in actions.json, and names every action that has a menu. */
export function menuBarProblems(): string[] {
  const named = new Set(menuBarActions());
  return [
    ...[...named].filter((id) => !findAction(id)).map((id) => `${id} is not in actions.json`),
    ...ACTIONS.filter((a) => a.menu && !named.has(a.id)).map((a) => `${a.id} (${a.menu}) is not in the menu bar`),
  ];
}
