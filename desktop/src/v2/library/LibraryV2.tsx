// The v2 Library (ui_v2.library), as PLAN_LIBRARY_FILTERS lays it out: what it shows is chosen in the sidebar (a
// library view, one of My views, a label, Trash: LibraryNav.tsx); one toolbar row (Search ⌘F, [Filters n],
// [Sort & display ▾]); the filters from the end side (F; 320 px, pushing the list from 1440 px, over it below: FilterPanel.tsx); the pills row
// only while filters are on; then the list, which starts within 120 px of the window's top. Rows have a checkbox on
// hover and the toolbar a Select all, so there is no Select button; picking turns the toolbar into the selection bar.
// A row's source logo or label filters by it. The recordings are the core's (library_list, refreshed from the server,
// reloaded on library:updated); counts come from them here, offline (facets.ts). One feedback system: the Toast, one at
// a time, with Undo after a delete. The row ⋮, a right-click and the selection bar's ⋮ are one menu (organise.tsx).
import { PanelToggle, usePageHistory } from "../shell/NavRail";
import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState, type ReactNode, type KeyboardEvent as ReactKeyboardEvent, type MouseEvent as ReactMouseEvent, type PointerEvent as ReactPointerEvent } from "react";
import { api, errorMessage, type BinItem, type BulkAction, type BulkExportFormat, type ClientFolder, type LibraryItem, type ListItem, type SearchResult, type SmartFolder } from "../../lib/ipc";
import { formatDuration, rowDate, timestamp } from "../../lib/format";
import { snippetParts } from "../../lib/player";
import { useTrashKeepHours } from "../../lib/trash";
import type { Notify } from "../../lib/notice";
import { RECOVERED_CHIP, useRecovered } from "../../lib/recovered";
import {
  Badge, Banner, Button, Card, Dialog, PickBox, useFocusTrap, EmptyState, Icons, List, ListRow, ListSection, Loading, SearchField, SkeletonRow,
  Toast, ToastRegion, BackToTop, scrollRootOf, LabelMark,
} from "../components";
import { binHours, binSentence, comingModel, eraseInWords, groupTitle, heardLang, isUntranscribed, recordings, trashTime, rowModel, rowState, TIME_ONLY_GROUPS, type RowModel, type SavedView } from "./model";
import { RecordingRow } from "./RecordingRow";
import { useFitRow, useTabsFit } from "./fitRow";
import { usePageTitle } from "../pageTitle";
import { GROUP_NAMES, GROUP_ORDER, sections, SORT_NAMES, SORT_ORDER } from "./filters";
import { contextItems, keyMatches, LIST_SPACE, manyTitle, RECORDING_MANY, RECORDING_ONE, ROW_MENU_MANY, ROW_MENU_ONE, ROW_SHARE, TRASH, TRASH_ITEM } from "../actions/contextMenus";
import { confirmAction } from "../../lib/confirm";
import { appWords, currentPlatform, popupNative } from "../actions/popup";
import { latinKey } from "../actions/latinKey";
import { useMenuPart } from "../actions/menuState";
import { choiceItems, menuItems, registerAction, runAction, shortcutOf, type ActionContext } from "../actions/registry";
import {
  activeSections, cleanSpec, clearSection, facetCounts, filterFacts, inLibraryView, inTab, LIBRARY_TAB_NAMES, matchesSearch, needsReason, prepare, searchWords, shownTabs, tabCounts, toggleValue,
  type LibraryTab,
  type FilterSpec, type LibraryViewId, type ProjectNode, type SectionKey,
} from "./facets";
import { FilterPanel, FilterPills } from "./FilterPanel";
import { markOpenedMany, openedProgress } from "./opened";
import { CALL_ACTIONS, actionWords, cleanName, confirmContactDontRecord, contactRuleOf, useCallRules } from "../../lib/callRules";
import type { CallAction } from "../../lib/ipc";
import { isView, useMyViews, viewsStore, type ViewSpec } from "./myViews";
import { ALL_SCOPE, fromFolder, fromOldView, scopeKey, scopeName, type LibraryScope } from "./scope";
import { syncLibrary } from "./syncClock";
import { useLiveLibrary } from "./liveLibrary";
import { ViewNameDialog } from "./LibraryNav";
import { groupPick, loadChoice, loadOpened, rememberOpened, saveChoice, toggleGroup, type LibraryViewChoice } from "../../lib/libraryGroups";
import { recordingName, type SortKey } from "../../lib/library";
import { beginRecordingDrag, dragJustEnded, dragLabel } from "../../lib/dragMove";
import { changePreferences, DENSITIES, loadPreferences, PREFERENCES_EVENT, type Density, type Preferences } from "../../lib/shell";
import { RecordingPage, type PaneHandle } from "./RecordingPage";
import { asNew, importOpened } from "../../lib/importing";
import { useRowViews } from "../../lib/rowViews";
import { LibraryTop, type LibraryTopProps } from "./LibraryTop";
import { useReadyTimes } from "./readyIn";
import { useTranscribeAgain } from "./tryAgain";
import { filesOf, QueueV2, queueNeedsCount, queueNotice, useComing, useNotUploaded } from "./QueueV2";
import { Glide } from "./Glide";
import { useLibraryQueue } from "../../views/main/LibraryQueue";
import { addToListMenu, listKey, NewLabelFor, rowLabels, useLists } from "./lists";
import { columnsMenu, LibraryTable, loadColumns, loadLayout, saveColumns, saveLayout, type Column, type Layout } from "./LibraryTable";
import { ContextMenu, Menu, menuPointFor, RowMenu, type MenuItem, type MenuSearch } from "../components/Menu";
import type { RowMenuFrom } from "../components/rowMenuPlace";
import {
  copyForAiToClipboard, exportMenu, exportRecordings, knownLabels, shownExportView, LabelDialog, MoveDialog, RenameDialog,
  sayProblem, TranscribeDialog, WhatsAppDialog, ZIP_FORMATS, AI_EXPORT_FORMATS, exportForAi, aiTranscriptOf,
} from "./organise";
import { moveRecordings } from "../../views/main/ProjectDialogs";
import { ShareDialog } from "../../views/main/ShareDialog";
import { projectLabel } from "../../lib/projects";
import { t, tc, useLanguage } from "../../i18n";
import { overPage } from "../../lib/overPage";

/** The recording page's own parts of the menu; `ai` copies for AI in the view on screen (a row copies in its default view). */
export type { RecordingMenuParts } from "./recordingMenuParts";
import type { RecordingMenuParts } from "./recordingMenuParts";

type Organise =
  | { kind: "move" | "label" | "transcribe"; ids: string[]; title?: string | null; current?: string | null; of?: number }
  | { kind: "rename" | "whatsapp"; item: LibraryItem };

// The list's live source, the project page's too (liveLibrary.ts): its sync times stay importable from here.
export { RESYNC_FAST_FOR_MS, RESYNC_MS, RESYNC_SLOW_MS } from "./liveLibrary";

/** The core's limits (src-tauri commands.rs MAX_BULK, MAX_TRANSCRIBE): more picked than this and the bar says so. */
const MAX_BULK = 200;
const MAX_TRANSCRIBE = 50;

/** Results follow the panel this long after the last tick (counts and list, instantly enough, never on every key). */
export const FILTER_DEBOUNCE_MS = 150;
/** Under this window width the filters slide over the list; from it they push it: tokens.css `--el-breakpoint-wide` (a
 * test keeps them one). */
export const DRAWER_BELOW = 1440;
const PANEL_KEY = "echoledger-library-filters-open";
/** UX-17: the preview pane shows from this window width (the list keeps 380–440 px, the recording the rest). */
export const PREVIEW_FROM = 1280;
/** The pane follows J and K this long after the last press: a held key walks the list, not every recording on it. */
export const PANE_FOLLOW_MS = 200;
/** A recording shown in the pane counts as opened after this long on show, or at once when it is used. */
export const PANE_OPENED_MS = 2000;
const PREVIEW_KEY = "echoledger-v2-library-preview";
export type PreviewMode = "right" | "off";
/** Sort & display › Preview pane, kept on this computer: Right unless Off was chosen. */
export const loadPreview = (): PreviewMode => {
  try {
    return window.localStorage.getItem(PREVIEW_KEY) === "off" ? "off" : "right";
  } catch {
    return "right";
  }
};
const savePreview = (mode: PreviewMode) => {
  try {
    window.localStorage.setItem(PREVIEW_KEY, mode);
  } catch {
    // Kept for this session only.
  }
};
/** The menu keys the Library answers through the registry (UX-22); with Open (Enter, the row's own), Move to trash
 * (Delete, ⌘⌫) and Select all (⌘A), the only shortcuts its menus show. */
const KEYED_HERE = ["file.rename", "recording.transcribe", "recording.important", "recording.unread"] as const;
const LIBRARY_KEYS: ReadonlySet<string> = new Set([...KEYED_HERE, "recording.open", "recording.moveToTrash", "edit.selectAll"]);

/**
 * UX-25: where the list was when a recording was opened from it: the place and view, the scroll, the recording and its
 * row's place in the list. Back from the recording the list is there again.
 */
type KeptPlace = { key: string; top: number; rowId: string; index: number };
/** How long the recording you came back from keeps its tint (the owner's "a bit of highlight" that stays). */
export const LAST_OPENED_MS = 60_000;
/** A search is one step of Back and Forward once typing has stopped this long. */
const SEARCH_STEP_MS = 700;
/** How many steps Back keeps. */
const HISTORY_MAX = 50;
/** A Library place as the window keeps it while another place is shown: its filters, search and tab. */
export type LibraryPlaceState = { scope: LibraryScope; spec: FilterSpec; query: string; tab: LibraryTab };
/** A place Back and Forward go to: what the sidebar chose, the filters and the search. */
type Place = { scope: LibraryScope; spec: FilterSpec; query: string };
/** The search box names its place where it has room: from --el-breakpoint-medium, and with the filters pushing the
 * list (the rail and the place's panel take their room too) from this width. */
const WIDE_WITH_PANEL = 1800;
const NARROW = 1024;
/**
 * The search's placeholder (UX-20: it names what it searches): "Search recordings ⌘F"; "Search ⌘F" where its box is
 * narrow (under 1024 px, or with the filters beside it below WIDE_WITH_PANEL).
 */
export function placeholderFor(width: number, filtersBeside: boolean): string {
  if (width >= (filtersBeside ? WIDE_WITH_PANEL : NARROW)) return t("Search recordings :keys", { keys: `${MOD}F` });
  return t("Search :keys", { keys: `${MOD}F` });
}

/** Keys the Library answers anywhere but in a field, a dialog or a menu. */
const typing = (target: EventTarget | null) =>
  target instanceof HTMLElement && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName) || !!target.closest('[role="dialog"], [role="alertdialog"], [role="menu"]'));
/**
 * UX-17: a key that uses the preview pane, so its recording counts as opened: a press (Enter, Space) or typing in one
 * of its fields; never moving through it (Tab, F6, Esc, the arrows along its tabs, a modifier). An arrow its player
 * takes counts too, told by the page (`inPane.onUse`).
 */
const usesPane = (e: { key: string; target: EventTarget | null }) =>
  e.key === "Enter" || e.key === " "
  || (e.target instanceof HTMLElement && (e.target.isContentEditable || /^(INPUT|TEXTAREA)$/.test(e.target.tagName))
    && (e.key.length === 1 || e.key === "Backspace" || e.key === "Delete"));
const MOD = typeof navigator !== "undefined" && /Mac|iPhone|iPad/.test(navigator.platform) ? "⌘" : "Ctrl+";

type Message = { id: number; text: string; action?: { label: string; run: () => void }; error?: boolean };


const readPanel = () => {
  try {
    return window.localStorage.getItem(PANEL_KEY) === "1";
  } catch {
    return false;
  }
};
const savePanel = (open: boolean) => {
  try {
    window.localStorage.setItem(PANEL_KEY, open ? "1" : "0");
  } catch {
    // Remembered for this session only.
  }
};

/** The window's size, kept up to date (the filters slide over the list under 1440 px, and are as tall as the window). */
function useWindowSize(): { width: number; height: number } {
  const [size, setSize] = useState(() => ({ width: window.innerWidth, height: window.innerHeight }));
  useEffect(() => {
    const on = () => setSize({ width: window.innerWidth, height: window.innerHeight });
    window.addEventListener("resize", on);
    return () => window.removeEventListener("resize", on);
  }, []);
  return size;
}

/** What a library view says when nothing is in it (in the window's language). */
function emptyView(view: LibraryViewId): { title: string; body: string } | undefined {
  switch (view) {
    case "needs": return { title: t("Nothing needs you"), body: t("Uploads and transcripts that failed, calls waiting for your decision and recordings stuck for a day show here.") };
    case "unread": return { title: t("You've opened every recording"), body: t("New recordings show here until you open them.") };
    case "important": return { title: t("Nothing marked important yet"), body: t("Recordings you mark important show here.") };
    // Since v2.1 one view (Not transcribed merged into it): every recording kept without a transcript.
    case "audio_only": return { title: t("No audio-only recordings"), body: t("Recordings kept as audio, without a transcript, show here to transcribe later.") };
    default: return undefined;
  }
}

/** More picked than the core takes at once: what the menu and the bar say. */
/** A right-click's items with the caller's rule after the Organise group (before its first item set apart after it). */
function withCallerRule(rule: MenuItem | null, items: MenuItem[]): MenuItem[] {
  if (!rule) return items;
  const at = items.findIndex((item) => item.action === "recording.moveToProject");
  if (at < 0) return [...items, { ...rule, separator: true }];
  return [...items.slice(0, at + 1), rule, ...items.slice(at + 1)];
}

/** A right-click's items with Mark as important's place taken by `both` (PIN-01: Not important too for a mix). */
function withBothImportant(both: readonly { item: MenuItem }[], items: MenuItem[]): MenuItem[] {
  const at = items.findIndex((item) => item.action === "recording.important");
  if (at < 0 || both.length === 0) return items;
  const kept = both.map(({ item }, n) => ({ ...item, separator: n === 0 ? items[at].separator : undefined }));
  return [...items.slice(0, at), ...kept, ...items.slice(at + 1)];
}

const tooManyWords = (picked: number) => t("Up to :max at a time: unselect :extra", { max: MAX_BULK, extra: picked - MAX_BULK });
/** Over the limit, where Mark as read and unread are still offered (contract 2.0.0-y): the bar's line and the menus'. */
const overWords = (picked: number) => t("Over :max: only Mark as read or unread. Unselect :extra for the rest", { max: MAX_BULK, extra: picked - MAX_BULK });


export type LibraryV2Props = {
  /** Import (the empty Library's button; the sidebar's ● Record ▾ has it too). */
  onImport?: () => void;
  onRecord?: () => void;
  /** Open this recording (a notice, the palette, a link); `seq` makes the same one open again. */
  openRequest?: { id: string; seq: number; ms?: number } | null;
  /** Open the calls waiting for a decision (Activity's Review): Needs you, its list open; `seq` makes it open again. */
  reviewRequest?: { seq: number } | null;
  /** A view from before the redesign (Home's "isn't transcribed", a notice): opened where it lives now. */
  viewRequest?: { view: SavedView; seq: number } | null;
  /** What the sidebar chose: a library view, one of My views, a label or Trash; `seq` makes the same one open again. */
  /** Open a place; `restore` (the rail's per-place memory) brings back its filters, search and tab as left. */
  scopeRequest?: { scope: LibraryScope; seq: number; restore?: LibraryPlaceState } | null;
  /** Where the Library is now, as it would be restored (MainApp keeps it while another place is shown). */
  onPlace?: (place: LibraryPlaceState) => void;
  /** The Library moved somewhere itself (Save as view opens the new view; Needs you from Activity's Review). */
  onScope?: (scope: LibraryScope) => void;
  /** Open the filters (the sidebar's "+ New view"); `seq` makes it open again. */
  filtersRequest?: { seq: number } | null;
  /** The recordings and those opened here since they were read: the sidebar counts from them. */
  onItems?: (items: readonly LibraryItem[], read: ReadonlySet<string>) => void;
  /** A smart folder from before the redesign (the palette, a notice): its Source or Project filter. */
  folder?: SmartFolder | null;
  /** The filters were cleared: the folder asked for is done with. */
  onFolder?: (folder: SmartFolder | null) => void;
  /** Library as the start screen (plan 2): the get-started card on top. */
  top?: Omit<LibraryTopProps, "items" | "synced"> & { onActivity: () => void };
  /** Opens a project (the recording page's project name). */
  onOpenProject?: (id: string) => void;
  /** The recording that was open when the main window was last closed: opened again once it is known. */
  initialOpen?: string | null;
  /** The open recording changed (null: back to the list), to be kept for the next main window. */
  onOpenChange?: (id: string | null) => void;
  /**
   * UX-17 (v21_preview_pane, off until the owner approves): from 1280 px a row opens beside the list, as in WhatsApp's
   * desktop app and Mail; Enter or a double-click opens the full page; Sort & display › Preview pane: Right / Off. Off,
   * nothing changes.
   */
  previewPane?: boolean;
  /** ROW_MENU.md (flag row_menu_v2): rows with one chevron and one menu of the app's own, kept inside the window. */
  rowMenu?: boolean;
  /**
   * Labels v2 (flag labels_v2, contract 2.0.0-ce): the Labels list with each label's icon (or dot) in its colour, a
   * search field and Create label; L on a row and selection mode's Labels open it; the rows show labels as chips.
   */
  labelsV2?: boolean;
};

export function LibraryV2({ onImport, onRecord, openRequest, viewRequest, reviewRequest, scopeRequest, onScope, onPlace, filtersRequest, onItems, top, onOpenProject, folder = null, onFolder, initialOpen = null, onOpenChange, previewPane = false, rowMenu: rowMenuOn = false, labelsV2 = false }: LibraryV2Props) {
  // Drawn again in the window's language when it changes (desktop Urdu, D1).
  useLanguage();
  const recovered = useRecovered();
  // The recordings, live (liveLibrary.ts): the same source as a project's page, so the two show the same.
  const libraryChanged = useRef<() => void>(() => undefined);
  const { items, setItems, error, setError, synced, setSynced, syncError, setSyncError, load, quietSync } = useLiveLibrary(() => libraryChanged.current());
  const [scope, setScopeNow] = useState<LibraryScope>(ALL_SCOPE);
  const [query, setQuery] = useState("");
  const [tab, setTab] = useState<LibraryTab>("all");
  const [openId, setOpenIdNow] = useState<string | null>(null);
  // Recently opened (Sort by) remembers each recording opened here.
  const [opened, setOpened] = useState<Record<string, number>>(() => loadOpened());
  // Opened here since the Library loaded: read at once (Unread and its count), before the server's word comes back.
  const [readHere, setReadHere] = useState<ReadonlySet<string>>(new Set());
  /** The recording the person opened (a row, its keys, the palette, an open asked for); not the one the window reopens on. */
  const madeOpen = useRef<string | null>(null);
  const setOpenId = useCallback((id: string | null) => {
    madeOpen.current = id;
    if (id) {
      // Opened from the list: keep its place for the way back (UX-25), and the recording starts at its own top.
      const list = !openIdRef.current ? root.current?.querySelector(".el-lib-list") : null;
      if (list) {
        const box = scrollRootOf(root.current);
        const rows = [...list.querySelectorAll<HTMLElement>("[data-row-id]")];
        returning.current = { key: viewKeyRef.current, top: box?.scrollTop ?? 0, rowId: id, index: Math.max(0, rows.findIndex((r) => r.dataset.rowId === id)) };
        scrollTopOnOpen.current = true;
      }
      setLastOpened(null);
      setOpened(rememberOpened(id));
      importOpened(id);
      setReadHere((r) => (r.has(id) ? r : new Set(r).add(id)));
      // Read on every device (POST /api/sessions/{id}/opened). Offline it stays read here; the dot is only a hint.
      void api.markOpened(id).catch(() => undefined);
    }
    openIdRef.current = id;
    setOpenIdNow(id);
  }, []);
  const openIdRef = useRef<string | null>(null);
  openIdRef.current = openId;
  /** The place to come back to from the recording open now (UX-25). */
  const returning = useRef<KeptPlace | null>(null);
  const scrollTopOnOpen = useRef(false);
  /** The recording you came back from: a quiet tint on its row until another is opened or clicked, the view, tab or
   * filters change, or 60 s pass (UX-25). Not the selection's colour. */
  const [lastOpened, setLastOpened] = useState<{ id: string; key: string } | null>(null);
  // The filters: what the panel and the pills show at once (`spec`), and what the list and the counts follow
  // (`applied`), 150 ms after the last tick; a change from elsewhere (a view, Clear all) applies at once.
  const [spec, setSpecNow] = useState<FilterSpec>({});
  const [applied, setApplied] = useState<FilterSpec>({});
  const debounce = useRef(0);
  /** This place and view: what a kept position belongs to (UX-25). */
  const viewKey = JSON.stringify([scopeKey(scope), tab, cleanSpec(applied), query.trim()]);
  const viewKeyRef = useRef(viewKey);
  viewKeyRef.current = viewKey;
  useEffect(() => {
    setLastOpened((l) => (l && l.key !== viewKey ? null : l));
  }, [viewKey]);
  useEffect(() => {
    if (!lastOpened) return;
    const timer = window.setTimeout(() => setLastOpened(null), LAST_OPENED_MS);
    return () => window.clearTimeout(timer);
  }, [lastOpened]);
  const setSpec = useCallback((next: FilterSpec, at: "now" | "soon" = "now") => {
    setSpecNow(next);
    window.clearTimeout(debounce.current);
    if (at === "now") setApplied(next);
    else debounce.current = window.setTimeout(() => setApplied(next), FILTER_DEBOUNCE_MS);
  }, []);
  useEffect(() => () => window.clearTimeout(debounce.current), []);
  const { lists, reload: reloadLists } = useLists();
  // labels_v2: each label's list by key (its icon on the rows).
  const listByKey = useMemo(() => new Map((lists ?? []).map((l) => [l.key, l])), [lists]);
  const myViews = useMyViews();
  const [newLabel, setNewLabel] = useState<{ ids: string[]; name?: string } | null>(null);
  const [savingView, setSavingView] = useState(false);
  // The filter panel: open or closed is remembered; under 1440 px it slides over the list and starts closed.
  const { width, height } = useWindowSize();
  const drawer = width < DRAWER_BELOW;
  const [panel, setPanelNow] = useState(() => readPanel() && window.innerWidth >= DRAWER_BELOW);
  const setPanel = useCallback((open: boolean) => {
    setPanelNow(open);
    savePanel(open);
  }, []);
  // Density, shared with Settings › Appearance (classic's View menu has it too): both follow each other at once.
  const [density, setDensityNow] = useState<Density>(() => loadPreferences().density);
  useEffect(() => {
    const follow = (e: Event) => {
      const prefs = (e as CustomEvent<Preferences>).detail;
      setDensityNow(prefs?.density ?? loadPreferences().density);
    };
    window.addEventListener(PREFERENCES_EVENT, follow);
    return () => window.removeEventListener(PREFERENCES_EVENT, follow);
  }, []);
  const setDensity = (next: Density) => {
    changePreferences({ density: next });
    setDensityNow(next);
  };
  // Sort and group, remembered on this computer (classic's View menu); a saved view keeps its own.
  const [choice, setChoiceNow] = useState<LibraryViewChoice>(() => loadChoice("all"));
  const [collapsed, setCollapsed] = useState<ReadonlySet<string>>(new Set());
  const [syncing, setSyncing] = useState(false);
  // The server didn't answer a sync (syncError): the list shown is what this computer saved (classic's banner, with Retry).
  // Show as List or Table, and the table's columns, kept on this computer (classic's).
  const [layout, setLayoutNow] = useState<Layout>(loadLayout);
  const [columns, setColumnsNow] = useState<Column[]>(loadColumns);
  const setLayout = (l: Layout) => { setLayoutNow(l); saveLayout(l); };
  // UX-17: Sort & display › Preview pane, and the recording it shows (the full page is openId's).
  const [previewMode, setPreviewModeNow] = useState<PreviewMode>(loadPreview);
  const setPreviewMode = (m: PreviewMode) => { setPreviewModeNow(m); savePreview(m); };
  const [paneId, setPaneIdNow] = useState<string | null>(null);
  const paneIdRef = useRef(paneId);
  paneIdRef.current = paneId;
  const paneHandle = useRef<PaneHandle | null>(null);
  const paneSection = useRef<HTMLElement>(null);
  const paneTimers = useRef<{ follow?: number; opened?: number }>({});
  /** The recording the pane counted as opened (once per showing). */
  const paneOpened = useRef<string | null>(null);
  // Read from the pane in this place: Unread keeps them and Recently opened keeps its order until the place changes,
  // so the list does not move under the person reading it (the dot goes at once).
  const [held, setHeld] = useState<ReadonlySet<string>>(new Set());
  const [heldOpened, setHeldOpened] = useState<Record<string, number> | null>(null);
  const listNow = useRef<{ items: LibraryItem[] | null; readHere: ReadonlySet<string>; opened: Record<string, number> }>({ items: null, readHere: new Set(), opened: {} });
  listNow.current = { items, readHere, opened };
  /** The recording in the pane counts as opened: read here and on every device, as opening it is. */
  const paneUsed = useCallback((id: string | null) => {
    window.clearTimeout(paneTimers.current.opened);
    if (!id || paneOpened.current === id) return;
    paneOpened.current = id;
    const now = listNow.current;
    if (now.items?.find((i) => i.id === id)?.opened === false && !now.readHere.has(id)) setHeld((h) => new Set(h).add(id));
    setHeldOpened((h) => h ?? now.opened);
    setOpened(rememberOpened(id));
    importOpened(id);
    setReadHere((r) => (r.has(id) ? r : new Set(r).add(id)));
    void api.markOpened(id).catch(() => undefined);
  }, []);
  /** Shows a recording in the preview pane; it counts as opened after PANE_OPENED_MS there, or once it is used. */
  const showInPane = useCallback((id: string | null) => {
    window.clearTimeout(paneTimers.current.follow);
    window.clearTimeout(paneTimers.current.opened);
    if (paneOpened.current !== id) paneOpened.current = null;
    setPaneIdNow(id);
    if (!id) return;
    setLastOpened(null);
    paneTimers.current.opened = window.setTimeout(() => paneUsed(id), PANE_OPENED_MS);
  }, [paneUsed]);
  /** J and K: the pane follows once the keys rest. */
  const followInPane = (id: string) => {
    window.clearTimeout(paneTimers.current.follow);
    paneTimers.current.follow = window.setTimeout(() => showInPane(id), PANE_FOLLOW_MS);
  };
  useEffect(() => () => {
    window.clearTimeout(paneTimers.current.follow);
    window.clearTimeout(paneTimers.current.opened);
  }, []);
  const setColumns = (c: Column[]) => { setColumnsNow(c); saveColumns(c); };
  const fold = (key: string) => setCollapsed((c) => { const n = new Set(c); if (n.has(key)) n.delete(key); else n.add(key); return n; });
  const [bin, setBin] = useState<BinItem[] | null>(null);
  const [binError, setBinError] = useState<string | null>(null);
  const [erase, setErase] = useState<BinItem | null>(null);
  const [message, setMessage] = useState<Message | null>(null);
  const seq = useRef(0);
  // Keyboard focus after a change that takes away the focused control: the next row after a delete, the recording
  // again after Undo, else the search field. Applied once, when the list has been drawn, and only if focus was lost
  // (on nothing or the page): never taken from where the person has moved it since.
  const [focusAfter, setFocusAfter] = useState<{ rowId: string | null; seq: number } | null>(null);
  const root = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!focusAfter) return;
    setFocusAfter(null);
    const el = root.current;
    const rowOf = (id: string | null) => (id ? el?.querySelector<HTMLElement>(`[data-row-id="${CSS.escape(id)}"]`) ?? null : null);
    // Back from a recording opened here (UX-25): the list where it was; the recording's row tinted, or (gone since) the
    // row now nearest its place.
    const back = returning.current;
    returning.current = null;
    const here = back && back.key === viewKeyRef.current && !!el?.querySelector(".el-lib-list") ? back : null;
    const box = here ? scrollRootOf(el) : null;
    if (box && here) box.scrollTop = here.top;
    const active = document.activeElement;
    if (active && active !== document.body) return;
    let row = rowOf(focusAfter.rowId);
    if (here) {
      if (row && focusAfter.rowId === here.rowId) setLastOpened({ id: here.rowId, key: here.key });
      else if (!row) {
        const rows = [...(el?.querySelectorAll<HTMLElement>(".el-lib-list [data-row-id]") ?? [])];
        row = rows[Math.min(here.index, rows.length - 1)] ?? null;
      }
    }
    if (row && here && box) {
      row.focus({ preventScroll: true });
      const r = row.getBoundingClientRect();
      const b = box.getBoundingClientRect();
      if (r.height && (r.top < b.top || r.bottom > b.bottom)) row.scrollIntoView?.({ block: "nearest" });
      return;
    }
    (row ?? el?.querySelector<HTMLElement>('input[type="search"]'))?.focus();
  }, [focusAfter]);
  const keepHours = useTrashKeepHours();
  const [selecting, setSelecting] = useState(false);
  const [picked, setPicked] = useState<ReadonlySet<string>>(new Set());
  const anchor = useRef<string | null>(null);
  /** Our right-click menu (Windows; a Mac shows the system's): a recording's or the picked ones', or the list's space. */
  const [context, setContext] = useState<{ at: { x: number; y: number }; ids: string[]; space?: true; trash?: true } | null>(null);
  // row_menu_v2: the row menu that is open, from the row's chevron or the pointer, and the row it was opened on.
  // The row menu open now (row_menu_v2), or with labels_v2 the Labels list alone (L on a row, selection mode's Labels).
  const [rowMenuAt, setRowMenuAt] = useState<{ ids: string[]; from: RowMenuFrom; rowId: string; chevron: boolean; labels?: boolean } | null>(null);
  const [organise, setOrganise] = useState<Organise | null>(null);
  // The row menu's Share › (RM5): Copy link opens the share link part, Share with people… the sending part.
  const [sharing, setSharing] = useState<{ item: LibraryItem; start: "link" | "send" } | null>(null);
  const endSelection = useCallback(() => {
    setSelecting(false);
    setPicked(new Set());
    anchor.current = null;
  }, []);

  const say = useCallback((text: string, action?: Message["action"], error?: boolean) => setMessage({ id: ++seq.current, text, action, error }), []);
  // The queue at the top of the list (waiting calls, uploads), kept here rather than in the list: it stays loaded while
  // the list is away (Trash, a selection, a recording open).
  const queue = useLibraryQueue(useCallback<Notify>((text, error, target) => queueNotice(say, text, error, target), [say]));

  const loadBin = useCallback(async () => {
    try {
      setBin((await api.bin())?.data ?? []);
      setBinError(null);
    } catch (e) {
      setBinError(errorMessage(e));
    }
  }, []);
  // Imported (a Source choice) is the server's word: recordings carry it in their facets since 2.0.0-p; for an older
  // server this computer asks which recordings it files there, once and on each change.
  const [imported, setImported] = useState<ReadonlySet<string> | undefined>(undefined);
  // The person's projects as a tree: Project offers them all, and "Project is Acme" keeps Acme's subfolders too.
  const [projects, setProjects] = useState<readonly ProjectNode[] | undefined>(undefined);
  const loadImported = useCallback(() => {
    api.libraryFolder("imported").then((list) => setImported(new Set((list ?? []).filter((i) => !i.deleted).map((i) => i.id)))).catch(() => undefined);
    api.clients().then((r) => setProjects((r?.data ?? []).map((p) => ({ id: p.id, name: p.name, parent_id: p.parent_id ?? null })))).catch(() => undefined);
  }, []);

  // The rows' "Converting to Roman Urdu… 60%" (U19): asked about while written; once one is ready or failed the
  // Library syncs, for the title the server may have written in Roman Urdu meanwhile. (`synced`: the server's list has
  // come at least once, the local list being empty on a new computer until then; the first day, PR-H06, waits for it.)
  const rowViews = useRowViews(items, quietSync);
  useReadyTimes(items, rowViews.summaryFor);
  // Which recordings it imported and the projects: read at the start and with each change of the library.
  libraryChanged.current = loadImported;
  useEffect(() => loadImported(), [loadImported]);
  // The sidebar counts from the same recordings.
  const onItemsRef = useRef(onItems);
  onItemsRef.current = onItems;
  useEffect(() => {
    if (items) onItemsRef.current?.(items, readHere);
  }, [items, readHere]);
  // While something uploads or is transcribed the list syncs every 5 s (classic's): the live list does it (liveLibrary.ts).
  const trash = scope.kind === "trash";
  // UX-17: the pane beside the list, only with its flag, the list (not the table or Trash) and a window 1280 px or wider.
  const paneOn = previewPane && previewMode === "right" && layout === "list" && !trash && width >= PREVIEW_FROM;
  useEffect(() => {
    if (trash) void loadBin();
    endSelection();
  }, [trash, loadBin, endSelection]);
  const savedView = scope.kind === "saved" ? myViews.find((v) => isView(v, scope.id)) ?? null : null;
  const setChoice = (next: LibraryViewChoice) => {
    setChoiceNow(next);
    if (!savedView && !trash) saveChoice("all", next);
  };
  const sync = async () => {
    setSyncing(true);
    try {
      // The banner's Retry is a Sync now the person asked for (the panel's status line says it too).
      setItems(await syncLibrary({ asked: true }));
      setSynced(true);
      setError(null);
      setSyncError(null);
    } catch (e) {
      setSyncError(errorMessage(e));
    } finally {
      setSyncing(false);
    }
  };

  // The scope asked for last (set at once, before the state follows): what the checks below look at.
  const scopeNow = useRef<LibraryScope>(ALL_SCOPE);
  /**
   * Shows a scope (from the sidebar, a request, or here): its filters, search and sort (a saved view's own), or none.
   * `report`: say so to the sidebar (when it came from here).
   */
  const show = useCallback((next: LibraryScope, filters: FilterSpec = {}, report = false, exact?: { query: string }) => {
    scopeNow.current = next;
    setScopeNow(next);
    setOpenIdNow(null);
    // UX-17: another place shows nothing in the pane, and its list is read afresh.
    showInPane(null);
    setHeld((h) => (h.size ? new Set() : h));
    setHeldOpened(null);
    setCollapsed(new Set());
    setTab("all");
    const view = next.kind === "saved" ? viewsStore.list().find((v) => isView(v, next.id)) : null;
    if (exact) {
      // Back or Forward: the place as it was left, its filters and search exactly.
      setSpec(filters);
      setQuery(exact.query);
      if (view) setChoiceNow({ sort: view.spec.sort, group: view.spec.group });
      else setChoiceNow(loadChoice("all"));
    } else if (view) {
      setSpec(view.spec.filters);
      setQuery(view.spec.search ?? "");
      setChoiceNow({ sort: view.spec.sort, group: view.spec.group });
    } else {
      setSpec(filters);
      setQuery("");
      setChoiceNow(loadChoice("all"));
    }
    if (report) onScope?.(next);
  }, [onScope, setSpec]);
  useEffect(() => {
    if (!scopeRequest) return;
    const r = scopeRequest.restore;
    show(scopeRequest.scope, r?.spec ?? {}, false, r ? { query: r.query } : undefined);
    setTab(r?.tab ?? "all");
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [scopeRequest]);
  // A view from before the redesign opens where it lives now (Today: All with Date: Today; Waiting: Needs you…).
  useEffect(() => {
    if (!viewRequest) return;
    const { scope: to, filters } = fromOldView(viewRequest.view);
    show(to, filters, true);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [viewRequest]);
  // Activity's Review: Needs you, the waiting calls' list open (QueueV2 opens it for the request).
  useEffect(() => {
    if (reviewRequest) show({ kind: "view", view: "needs" }, {}, true);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [reviewRequest]);
  // A smart folder from before the redesign: All with its Source or Project chosen.
  useEffect(() => {
    if (!folder) return;
    const filters = fromFolder(folder);
    if (filters) show(ALL_SCOPE, filters, true);
    // Taken: the same folder can be asked for again.
    onFolder?.(null);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [folder]);
  // The sidebar's "+ New view": the filters open, to choose some and Save as view.
  useEffect(() => {
    if (filtersRequest) setPanel(true);
  }, [filtersRequest, setPanel]);
  // The label shown was deleted, or the view: back to All (the scope asked for last: a rename asks for the new name).
  useEffect(() => {
    const now = scopeNow.current;
    if (now.kind === "label" && lists && !lists.some((l) => l.key === now.key)) show(ALL_SCOPE, {}, true);
    if (now.kind === "saved" && !myViews.some((v) => v.id === now.id)) {
      // A view saved here has the server's id once it is sent: the same view, shown as it is.
      const sent = myViews.find((v) => isView(v, now.id));
      if (!sent) return show(ALL_SCOPE, {}, true);
      const next: LibraryScope = { kind: "saved", id: sent.id };
      scopeNow.current = next;
      setScopeNow(next);
      onScope?.(next);
    }
  }, [scope, lists, myViews, show, onScope]);

  // Back and Forward (⌘[ and ⌘], the mouse's back and forward buttons): through the places shown, each with its
  // filters and search as they were left. A search is one step once typing stops.
  const [searchStep, setSearchStep] = useState("");
  useEffect(() => {
    const timer = window.setTimeout(() => setSearchStep(query), SEARCH_STEP_MS);
    return () => window.clearTimeout(timer);
  }, [query]);
  // `settling`: a Back or Forward is under way; whatever the Library settles on meanwhile (a view deleted since falls
  // back to All recordings, a view saved offline has the server's id now) is where it went, never a new step.
  const steps = useRef<{ back: Place[]; forward: Place[]; now: Place | null; settling: number }>({ back: [], forward: [], now: null, settling: 0 });
  /** How many steps each way, as state: the title row's ← → (usePageHistory) are drawn from it, lit when there are some. */
  const [stepCounts, setStepCounts] = useState({ back: 0, forward: 0 });
  const countSteps = useCallback(() => {
    const h = steps.current;
    setStepCounts((c) => (c.back === h.back.length && c.forward === h.forward.length ? c : { back: h.back.length, forward: h.forward.length }));
  }, []);
  // A place that can't be shown any more: a view or a label deleted since.
  const goneFrom = (p: Place) => (p.scope.kind === "saved" && !viewsStore.list().some((v) => isView(v, p.scope.kind === "saved" ? p.scope.id : "")))
    || (p.scope.kind === "label" && !!lists && !lists.some((l) => l.key === (p.scope.kind === "label" ? p.scope.key : "")));
  // A view is the same place under the id it had here and the server's (its client_ref).
  const placeKey = (p: Place) => {
    const view = p.scope.kind === "saved" ? viewsStore.list().find((v) => isView(v, p.scope.kind === "saved" ? p.scope.id : "")) : undefined;
    return JSON.stringify([view?.client_ref ? `saved-ref:${view.client_ref}` : scopeKey(p.scope), cleanSpec(p.spec), p.query.trim()]);
  };
  useEffect(() => {
    const here: Place = { scope, spec: applied, query: searchStep };
    const h = steps.current;
    const key = placeKey(here);
    // Never two steps alike in a row, nor a step that is where the Library is now: every Back changes the place.
    const tidy = () => {
      while (h.back.length && placeKey(h.back[h.back.length - 1]) === key) h.back = h.back.slice(0, -1);
    };
    if (h.settling > 0) {
      h.now = here;
      tidy();
      countSteps();
      return;
    }
    if (h.now && placeKey(h.now) === key) return;
    // The place left is a step, unless it is gone (a view or label deleted since: the Library fell back from it) or
    // the same as the last step already.
    if (h.now && !goneFrom(h.now) && (!h.back.length || placeKey(h.back[h.back.length - 1]) !== placeKey(h.now))) {
      h.back = [...h.back, h.now].slice(-HISTORY_MAX);
      h.forward = [];
    }
    h.now = here;
    tidy();
    countSteps();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [scope, applied, searchStep]);
  const walk = useCallback((way: "back" | "forward") => {
    const h = steps.current;
    const to = way === "back" ? h.back[h.back.length - 1] : h.forward[h.forward.length - 1];
    if (!to || !h.now) return false;
    if (way === "back") {
      h.back = h.back.slice(0, -1);
      h.forward = [...h.forward, h.now];
    } else {
      h.forward = h.forward.slice(0, -1);
      h.back = [...h.back, h.now];
    }
    // Where it goes is the place now, at once: a second press before the Library has settled steps on from there.
    h.now = to;
    h.settling++;
    window.setTimeout(() => {
      h.settling = Math.max(0, h.settling - 1);
    }, 0);
    show(to.scope, to.spec, true, { query: to.query });
    setSearchStep(to.query);
    countSteps();
    return true;
  }, [show, countSteps]);

  // The recording open when the main window closed opens again (classic's), once; what is opened after is kept.
  const restored = useRef(false);
  const restoredId = useRef<string | null>(null);
  useEffect(() => {
    if (!initialOpen || restored.current) return;
    restored.current = true;
    restoredId.current = initialOpen;
    setOpenIdNow((now) => now ?? initialOpen);
  }, [initialOpen]);
  // The kept recording was deleted (or is gone) since: once the list has loaded it isn't open, and isn't kept either.
  useEffect(() => {
    const id = restoredId.current;
    if (!id || !items) return;
    restoredId.current = null;
    if (!items.some((i) => i.id === id && !i.deleted)) setOpenIdNow((now) => (now === id ? null : now));
  }, [items, initialOpen]);
  /** Marks what is stuck again (set by the effect below; a change that moves things without a scroll calls it). */
  const remark = useRef<() => void>(() => undefined);
  // A stuck group heading also covers the scrolling box's top padding (UX-25 review): mark the stuck ones, and give
  // the cover the padding's height, as the list scrolls.
  useEffect(() => {
    const box = scrollRootOf(root.current);
    if (!box) return;
    let frame = 0;
    const mark = () => {
      frame = 0;
      const el = root.current;
      if (!el) return;
      const pad = parseFloat(getComputedStyle(box).paddingTop) || 0;
      // On the Library's root: the stuck headings and the stuck selection bar both cover the padding band.
      el.style.setProperty("--el-sticky-cover", `${pad}px`);
      const top = box.getBoundingClientRect().top + pad;
      const stuck = (h: HTMLElement) => box.scrollTop > 0 && Math.abs(h.getBoundingClientRect().top - top) < 1;
      for (const h of el.querySelectorAll<HTMLElement>(".el-lib-list > .el-list-section, .el-selectbar")) h.toggleAttribute("data-stuck", stuck(h));
    };
    const soon = () => {
      if (!frame) frame = requestAnimationFrame(mark);
    };
    remark.current = soon;
    box.addEventListener("scroll", soon, { passive: true });
    // A tab, a filter, a sort, a delete or a resize moves the headings without a scroll: marked again then too.
    window.addEventListener("resize", soon);
    const resized = typeof ResizeObserver === "function" ? new ResizeObserver(soon) : null;
    if (resized && root.current) resized.observe(root.current);
    return () => {
      box.removeEventListener("scroll", soon);
      window.removeEventListener("resize", soon);
      resized?.disconnect();
      cancelAnimationFrame(frame);
      remark.current = () => undefined;
    };
  }, []);
  // A recording opened from the list starts at its own top (UX-25 keeps the list's place for the way back). In the
  // Table it opens in a drawer over the list, which stays as it is.
  useEffect(() => {
    if (!openId || !scrollTopOnOpen.current) return;
    scrollTopOnOpen.current = false;
    if (layout !== "table" || trash) {
      const box = scrollRootOf(root.current);
      if (box) box.scrollTop = 0;
    }
    // Only when a recording opens: the layout and the place are read as they are then.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [openId]);
  // The recording opened from the list is gone since (deleted elsewhere, or no longer here): back to the list, where it was.
  useEffect(() => {
    if (!openId || !items || returning.current?.rowId !== openId) return;
    if (items.some((i) => i.id === openId && !i.deleted)) return;
    setOpenIdNow(null);
    setFocusAfter({ rowId: null, seq: ++seq.current });
  }, [items, openId]);
  const reported = useRef<string | null | undefined>(undefined);
  const onOpenChangeRef = useRef(onOpenChange);
  onOpenChangeRef.current = onOpenChange;
  useEffect(() => {
    // Not on the first draw: the kept recording isn't forgotten before it is read back.
    if (reported.current === undefined) {
      reported.current = openId;
      return;
    }
    if (reported.current === openId) return;
    reported.current = openId;
    onOpenChangeRef.current?.(openId);
  }, [openId]);
  useEffect(() => {
    if (openRequest) {
      setOpenAt(openRequest.ms ? { id: openRequest.id, ms: openRequest.ms, seq: openRequest.seq } : null);
      setOpenId(openRequest.id);
    }
  }, [openRequest]);
  // Search inside transcripts (classic's "In transcripts"): from two letters, a moment after typing stops.
  const [found, setFound] = useState<SearchResult["data"]>([]);
  useEffect(() => {
    const q = query.trim();
    if (q.length < 2 || trash) {
      setFound([]);
      return;
    }
    let alive = true;
    const timer = window.setTimeout(() => {
      api.searchLibrary({ q }).then((r) => alive && setFound(r?.data ?? [])).catch(() => alive && setFound([]));
    }, 350);
    return () => {
      alive = false;
      window.clearTimeout(timer);
    };
  }, [query, trash]);
  /** A transcript match: the recording opened at its moment. */
  const [openAt, setOpenAt] = useState<{ id: string; ms: number; seq: number } | null>(null);
  const openHit = (id: string, ms: number) => {
    setOpenAt({ id, ms, seq: ++seq.current });
    setOpenId(id);
  };
  /** UX-17: the full page from the pane (Open full page, Enter or a double-click): on from where the pane's player is. */
  const openFull = (id: string, atMs = id === paneIdRef.current ? paneHandle.current?.at() ?? 0 : 0) => {
    if (atMs > 0) openHit(id, atMs);
    else setOpenId(id);
  };

  // What the list is made of (facets.ts): every recording's facts once per change; the scope's (a library view, a
  // saved view's starting view, a label); searched; then the counts for the panel and the list itself.
  const prepared = useMemo(() => prepare(items ?? [], { read: readHere, stillUnread: held, imported, projects, lists: lists ?? undefined, now: Date.now() }),
    [items, readHere, held, imported, projects, lists]);
  // A saved view starts from All (the contract keeps filters, not a library view).
  const baseView: LibraryViewId = scope.kind === "view" ? scope.view : "all";
  const labelKey = scope.kind === "label" ? scope.key : null;
  // The search (facets.ts, as the contract has it): every word in the title, or every word in the transcript.
  const searched = useMemo(() => {
    if (trash) return [];
    const words = searchWords(query);
    return prepared.facts.filter((f) => inLibraryView(f, baseView) && (!labelKey || f.values.labels.includes(labelKey)) && matchesSearch(f, words));
  }, [prepared, baseView, labelKey, query, trash]);
  // Counted among what the view, the search and the tab keep (all apps: an option's count is what the list would show
  // with it, so the panel and the list never disagree); every option of the whole library offered. Worked out only
  // when asked for (the panel open, or a pill being edited), once per change: typing never counts on every key.
  const counts = useMemo(() => {
    let made: ReturnType<typeof facetCounts> | null = null;
    return () => (made ??= facetCounts(searched.filter((f) => inTab(f, tab)), applied, prepared.names, Date.now(), undefined, prepared.facts));
  }, [searched, applied, prepared, tab]);
  // Needs you lists the server's waiting recordings too (a call over and waiting for Keep or Discard: session
  // `recording`, which no other view has; not one still being recorded), whatever the filters and the search, as the
  // server's Needs you does.
  const waitingHere = useMemo(() => (baseView === "needs" && !trash ? (items ?? []).filter((i) => needsReason(i, Date.now()) === "waiting") : []), [items, baseView, trash]);
  // The page's tabs (All · Calls · Meetings · Voice notes), by Source, ANDed with the filters; counted with the
  // place, the filters and the search.
  const filtered = useMemo(() => filterFacts(searched, applied), [searched, applied]);
  const tabCount = useMemo(() => tabCounts(filtered), [filtered]);
  // Other only while it has recordings, or is open (contract 2.0.0-q: the tabs add up to All).
  const tabsShown = useMemo(() => shownTabs(tabCount, tab), [tabCount, tab]);
  const shownItems = useMemo(() => [...waitingHere, ...filtered.filter((f) => inTab(f, tab)).map((f) => f.item)], [waitingHere, filtered, tab]);
  // Kept by the window while another place is shown, to come back to as it was.
  const placeNow = useRef(onPlace);
  placeNow.current = onPlace;
  useEffect(() => {
    placeNow.current?.({ scope, spec: applied, query, tab });
  }, [scope, applied, query, tab]);
  // Only pinned recordings on screen already (Marked is Pinned alone): no Pinned section of its own.
  const onlyPinned = applied.marked?.values.length === 1 && applied.marked.values[0] === "pinned" && applied.marked.op !== "is_not";
  // A file on its way, and a recording whose upload failed, stand in the queue above ("Not uploaded", with Open and Try
  // again). The server's row of the same recording would say Waiting to upload or Failed beside it, so it is left out
  // while that one is there (not in Needs you, which has its own list, and not while recordings are picked: the queue is
  // away then). One that is through is asked for at once, so its row takes over.
  // A file brought in here stands with them until its recording is ready: then it goes to its day.
  const notUploaded = useNotUploaded(queue, items, quietSync);
  const coming = useComing(items, rowViews.summaryFor);
  const transcribeAgain = useTranscribeAgain(say);
  const queueAway = baseView === "needs" || selecting || picked.size > 0;
  const filesHere = [...coming.map((i) => i.id), ...filesOf(queue, notUploaded.listed).map((f) => f.item.id)].join(" ");
  const listed = useMemo(() => {
    const above = queueAway ? null : new Set([...notUploaded.queued, ...coming.map((i) => i.id)]);
    return above?.size ? shownItems.filter((i) => !above.has(i.id)) : shownItems;
  }, [shownItems, queueAway, notUploaded, coming]);
  const groups = useMemo(() => sections(listed, choice.group, choice.sort, heldOpened ?? opened, !onlyPinned),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [listed, choice, opened, heldOpened, onlyPinned]);
  const shown = useMemo(() => [...(queueAway ? [] : coming), ...groups.filter((g) => !collapsed.has(g.key)).flatMap((g) => g.items)], [groups, collapsed, queueAway, coming]);
  const matching = shownItems.length;
  const filtersOn = activeSections(spec).length;
  // Row 2 never cuts a label: the end's words go first, then the tabs scroll (fitRow.ts).
  const row2 = useRef<HTMLDivElement>(null);
  const row2Tabs = useRef<HTMLDivElement>(null);
  const row2End = useRef<HTMLDivElement>(null);
  const row2FitNow = useFitRow(row2, row2Tabs, row2End);
  // UX-17: beside the preview pane the row is the list's 380–440 px: the end shows its icons, the tabs drop their counts,
  // and the tabs that still have no room go under More.
  const row2Fit = paneOn ? { labels: false, scrolls: false } : row2FitNow;
  const tabsFit = useTabsFit(paneOn, row2, row2Tabs, row2End, tabsShown);
  const tabsInRow = tabsFit === null || tabsFit >= tabsShown.length ? tabsShown
    : tabsShown.indexOf(tab) >= tabsFit ? [...tabsShown.slice(0, tabsFit - 1), tab] : tabsShown.slice(0, tabsFit);
  const tabsInMore = tabsShown.filter((k) => !tabsInRow.includes(k));
  /** The list as drawn (for a delete's next row): the rows on screen, folded sections left out. */
  const listOf = (_all: readonly LibraryItem[] | null) => ({ rows: shown });

  const remove = async (item: LibraryItem) => {
    const title = item.title?.trim() || t("Recording");
    try {
      await api.deleteSession(item.id);
      const order = listOf(items).rows;
      const at = order.findIndex((i) => i.id === item.id);
      const next = order[at + 1] ?? order[at - 1] ?? null;
      setItems((list) => list?.filter((i) => i.id !== item.id) ?? list);
      setOpenId(null);
      setFocusAfter({ rowId: next?.id ?? null, seq: ++seq.current });
      say(t('":title" moved to Trash', { title }), {
        label: t("Undo"),
        run: () => void api.restoreSession(item.id).then(async () => {
          await load();
          setFocusAfter({ rowId: item.id, seq: ++seq.current });
          // Back from Trash: the server spares it for 7 days only (STO-A), so Keep forever is offered.
          if (!item.keep) say(t('":title" restored', { title }), keepAfterRestore([item.id]));
        }).catch((e) => sayProblem(say, errorMessage(e))),
      });
    } catch (e) {
      sayProblem(say, errorMessage(e));
    }
  };
  /**
   * Brings recordings back from Trash one after another (the core has no bulk restore), then reloads once and says
   * how many came back and how many are still in Trash.
   */
  const restoreMany = async (ids: readonly string[]) => {
    let back = 0;
    const backIds: string[] = [];
    let firstError: string | null = null;
    for (const id of ids) {
      try {
        await api.restoreSession(id);
        back++;
        backIds.push(id);
      } catch (e) {
        firstError ??= errorMessage(e);
      }
    }
    await load();
    const left = ids.length - back;
    if (left === 0) say(tc(":count recording back|:count recordings back", back), keepAfterRestore(backIds));
    else sayProblem(say, firstError ? tc(":back back · :left still in Trash: :error", back, { back, left, error: firstError }) : tc(":back back · :left still in Trash", back, { back, left }));
  };
  /** Delete a whole view or more than this many: asked first. */
  const ASK_ABOVE = 20;
  const [askDelete, setAskDelete] = useState<string[] | null>(null);
  const deleteOrAsk = (ids: readonly string[]) => {
    const everything = ids.length > 1 && ids.length >= shownCount.current;
    if (ids.length > ASK_ABOVE || everything) setAskDelete([...ids]);
    else void removeMany(ids);
  };
  const shownCount = useRef(0);
  /** Several to Trash at once, with one Undo that brings them all back. */
  const removeMany = async (ids: readonly string[]) => {
    setAskDelete(null);
    if (ids.length === 1) {
      const one = items?.find((i) => i.id === ids[0]);
      if (one) await remove(one);
      endSelection();
      return;
    }
    try {
      const gone = await api.bulkSessions([...ids], "delete");
      endSelection();
      if (!gone) {
        sayProblem(say, t("Nothing was moved to Trash. Try again, or reload the Library."));
        void load();
        return;
      }
      const kept = t("kept there for :time", { time: trashTime(keepHours) });
      if (gone !== ids.length) {
        // Only some went: the server's list says which. Undo brings back only those that are gone from it.
        // When the list can't be read, Undo tries every picked one (those still in the Library just stay).
        const text = tc(":gone of :total moved to Trash · :kept", gone, { gone, total: ids.length, kept });
        const now = await api.library().catch(() => null);
        // Some stayed: a problem, said as one (never pushed off by a newer message), with Undo for those that went.
        if (!now) {
          say(text, { label: t("Undo"), run: () => void restoreMany(ids) }, true);
          return;
        }
        const still = new Set(now.filter((i) => !i.deleted).map((i) => i.id));
        const moved = ids.filter((id) => !still.has(id));
        const order = listOf(items).rows;
        const next = order.find((i) => still.has(i.id) && !moved.includes(i.id) && !ids.includes(i.id))
          ?? order.find((i) => still.has(i.id)) ?? null;
        setItems(now);
        setFocusAfter({ rowId: next?.id ?? null, seq: ++seq.current });
        say(text, moved.length ? { label: t("Undo"), run: () => void restoreMany(moved) } : undefined, true);
        return;
      }
      const order = listOf(items).rows;
      const next = order.find((i) => !ids.includes(i.id)) ?? null;
      setItems((list) => list?.filter((i) => !ids.includes(i.id)) ?? list);
      setFocusAfter({ rowId: next?.id ?? null, seq: ++seq.current });
      say(tc(":count recording moved to Trash · :kept|:count recordings moved to Trash · :kept", gone, { kept }), { label: t("Undo"), run: () => void restoreMany(ids) });
    } catch (e) {
      sayProblem(say, errorMessage(e));
    }
  };
  /**
   * Add to list: the chosen recordings go in the list or come out of it, with Undo. Undo changes only the recordings
   * this changed: one already in the list stays in it, one already out of it stays out.
   */
  const putInList = async (ids: readonly string[], list: ListItem, on: boolean) => {
    const inList = (id: string) => (items?.find((i) => i.id === id)?.labels ?? []).some((l) => listKey(l) === list.key);
    const changed = ids.filter((id) => inList(id) !== on);
    try {
      await api.bulkSessions([...ids], on ? "label" : "unlabel", null, list.name);
      say(on ? t("Added to :name", { name: list.name }) : t("Removed from :name", { name: list.name }), changed.length ? {
        label: t("Undo"),
        run: () => void api.bulkSessions(changed, on ? "unlabel" : "label", null, list.name).then(() => Promise.all([load(), reloadLists()])).catch((e) => sayProblem(say, errorMessage(e))),
      } : undefined);
      await Promise.all([load(), reloadLists()]);
    } catch (e) {
      sayProblem(say, errorMessage(e));
    }
  };
  /**
   * Mark as unread (contract 2.0.0-t) or, when every one is unread, Mark as read: here at once (the dot, Unread and its
   * count), then on every device, one request per 200, for any number picked (contract 2.0.0-y; one per recording on an
   * older server, 200 at most); what the server refuses is put back, and said. One it doesn't find leaves the selection
   * quietly and the Library is synced, so a recording that is gone drops out.
   */
  const setUnread = async (ids: readonly string[], unread: boolean) => {
    const wanted = new Set(ids);
    // Marked by the person: no longer held as they were when the pane showed them.
    setHeld((h) => ([...h].some((id) => wanted.has(id)) ? new Set([...h].filter((id) => !wanted.has(id))) : h));
    const chosen = (items ?? []).filter((i) => wanted.has(i.id));
    if (!chosen.length) return;
    const was = new Map(chosen.map((i) => [i.id, { opened: i.opened, read: readHere.has(i.id) }]));
    const put = (next: (id: string) => { opened: boolean | undefined; read: boolean }) => {
      setItems((list) => list?.map((i) => (was.has(i.id) ? { ...i, opened: next(i.id).opened } : i)) ?? list);
      setReadHere((r) => {
        const out = new Set(r);
        for (const id of was.keys()) if (next(id).read) out.add(id); else out.delete(id);
        return out;
      });
    };
    const marked = { opened: !unread, read: !unread };
    put(() => marked);
    // What the server took is kept whatever happens after; only that stays marked.
    const progress = openedProgress();
    const settled = (id: string) => (progress.done.has(id) ? marked : was.get(id)!);
    const unpick = () => {
      if (!progress.notFound.size) return;
      setPicked((now) => new Set([...now].filter((id) => !progress.notFound.has(id))));
      // None of them is here any more: the selection ends.
      if ([...was.keys()].every((id) => progress.notFound.has(id))) endSelection();
      // Gone from here (in the bin, another workspace's): the Library's sync (one at a time) takes them out of the list,
      // after the words are said.
      void syncLibrary().then((list) => {
        setItems(list);
        put(settled);
      }).catch(() => undefined);
    };
    try {
      await markOpenedMany([...was.keys()], !unread, progress);
      // Once more: a sync answered meanwhile from the copy saved before the marks undid them. One the server did not
      // find, or one left out on an older server, goes back as it was.
      put(settled);
      const count = progress.done.size;
      if (!count) {
        if (progress.notFound.size) say(tc(":count recording is no longer in your Library|:count recordings are no longer in your Library", progress.notFound.size));
        unpick();
        return;
      }
      const words = unread ? tc("Marked :count recording as unread|Marked :count recordings as unread", count) : tc("Marked :count recording as read|Marked :count recordings as read", count);
      // An older server, one by one: 200 at most. The ones done leave the selection, so what is left stays picked for
      // the next go, and it says so.
      if (progress.left.size) {
        setPicked((now) => new Set([...now].filter((id) => !progress.done.has(id))));
        say(`${words} · ${tc("The other :count recording is still selected|The other :count recordings are still selected", progress.left.size)}`);
      } else {
        say(words);
      }
      unpick();
    } catch (e) {
      // Only what was not done goes back; the rest stays marked, and the problem says how many went.
      const done = progress.done;
      put(settled);
      const of = { done: done.size, total: was.size - progress.notFound.size, error: errorMessage(e) };
      sayProblem(say, !done.size ? errorMessage(e) : unread ? tc(":done of :total marked as unread · :error", of.done, of) : tc(":done of :total marked as read · :error", of.done, of));
      unpick();
    }
  };

  const bulk = async (ids: readonly string[], action: BulkAction, done: string) => {
    try {
      const changed = await api.bulkSessions([...ids], action);
      say(ids.length === 1 ? done : `${done} · ${recordings(changed)}`);
      await load();
    } catch (e) {
      sayProblem(say, errorMessage(e));
    }
  };
  /**
   * The toast's action once recordings are back from Trash: the server spares a restored recording from automatic
   * deletion for 7 days only (STO-A), so Keep forever (the menus' own call) keeps it for good.
   */
  function keepAfterRestore(ids: readonly string[]): Message["action"] {
    return { label: t("Keep forever"), run: () => void bulk(ids, "keep", t("Kept forever")) };
  }

  /** The account's call rules while its flag is on (contract 2.0.0-w), for "Always for <name>". */
  const { rules: callRules, set: setCallRules } = useCallRules();
  /**
   * "Always for Ahmed ›" with the four choices, for a recording whose caller is known, while the account's call rules
   * are on; each a pick the system's menu can bring back too. Don't record asks first, in decision 25's words.
   */
  const callerRuleItem = (item: LibraryItem): MenuItem | null => {
    const name = item.caller?.name ? cleanName(item.caller.name) : "";
    if (!callRules || !name) return null;
    const now = contactRuleOf(callRules, name)?.action;
    return {
      label: t("Always for :name", { name }), icon: Icons.UserIcon, action: "recording.callRule",
      items: CALL_ACTIONS.map((action) => ({ label: actionWords(action), action: "recording.callRule", choice: action, radio: true, checked: now === action,
        onPick: () => void saveContactRule(name, action) })),
    };
  };
  const saveContactRule = async (name: string, action: CallAction) => {
    if (action === "dont_record" && !(await confirmContactDontRecord(name))) return;
    try {
      setCallRules(await api.callRuleSave({ kind: "contact", name, action }));
      say(t("For :name: :choice", { name, choice: actionWords(action) }));
    } catch (e) {
      sayProblem(say, errorMessage(e));
    }
  };
  /**
   * Mark as read and Mark as unread (contract 2.0.0-y), the right-click's item: each while some picked are the other
   * way, both for a mix; the key on the one ⇧⌘U runs (Mark as read only when every one is unread). Any number picked:
   * they go 200 to a request. `context` makes them a right-click's (on a Mac its own words, no keys).
   */
  const readItems = (ids: readonly string[], context = false): { key: "read" | "unread"; item: MenuItem }[] => {
    const wanted = new Set(ids);
    const chosen = (items ?? []).filter((i) => wanted.has(i.id));
    const ctx = recordingContext(ids);
    const unreadHere = (i: LibraryItem) => i.opened === false && !readHere.has(i.id);
    const anyRead = chosen.some((i) => !unreadHere(i));
    const as = (unread: boolean) => {
      const at = { ...ctx, state: { ...ctx.state, unread } };
      return context ? contextItems(["recording.unread"], at, {}, LIBRARY_KEYS) : menuItems(["recording.unread"], at);
    };
    const out: { key: "read" | "unread"; item: MenuItem }[] = [];
    if (chosen.some(unreadHere)) for (const item of as(true)) out.push({ key: "read", item: { ...item, shortcut: anyRead ? undefined : item.shortcut } });
    if (anyRead) for (const item of as(false)) out.push({ key: "unread", item });
    return out;
  };
  /**
   * Mark as important and Not important (PIN-01), as Pin and Unpin: each while some picked are the other way, both for
   * a mix; the key (⇧⌘L) on the one it runs, Mark as important for a mix. `context` makes them a right-click's.
   */
  const importantItems = (ids: readonly string[], context = false): { key: "important" | "unimportant"; item: MenuItem }[] => {
    const wanted = new Set(ids);
    const chosen = (items ?? []).filter((i) => wanted.has(i.id));
    const ctx = recordingContext(ids);
    const anyOff = chosen.length === 0 || chosen.some((i) => !i.important);
    const as = (important: boolean) => {
      const at = { ...ctx, state: { ...ctx.state, important } };
      return context ? contextItems(["recording.important"], at, {}, LIBRARY_KEYS) : menuItems(["recording.important"], at);
    };
    const out: { key: "important" | "unimportant"; item: MenuItem }[] = [];
    if (anyOff) for (const item of as(false)) out.push({ key: "important", item });
    if (chosen.some((i) => !!i.important)) for (const item of as(true)) out.push({ key: "unimportant", item: { ...item, shortcut: anyOff ? undefined : item.shortcut } });
    return out;
  };
  /**
   * The one menu for a recording or for the picked ones: Organise, Export, then Delete, last and red. `without` leaves
   * out what the selection bar already shows as buttons.
   */
  const menuFor = (ids: readonly string[], without: ReadonlySet<string> = new Set(), own: RecordingMenuParts = {}): MenuItem[] => {
    // More than the core takes at once: only Mark as read and unread (any number), then a line that says so.
    if (ids.length > MAX_BULK) return [...readItems(ids).map(({ item }) => item), { label: overWords(ids.length), disabled: true, separator: true }];
    const chosen = (items ?? []).filter((i) => ids.includes(i.id));
    const one = chosen.length === 1 ? chosen[0] : null;
    const all = (test: (i: LibraryItem) => boolean) => chosen.length > 0 && chosen.every(test);
    const none = (test: (i: LibraryItem) => boolean) => !chosen.some(test);
    const list: (MenuItem & { key: string })[] = [];
    // A group named in English elsewhere (a label's menu, the recording page's Export) is said in the window's language
    // too, so its items stay one group with these; one said already is left as it is.
    const add = (key: string, item: MenuItem) => { if (!without.has(key)) list.push({ key, ...item, ...(item.group ? { group: t(item.group) } : {}) }); };
    const organise = t("Organise");
    const exporting = t("Export");
    // UX-17: beside the preview pane a row's Open is the full page, and says so.
    if (one) add("open", { label: paneOn ? t("Open full page") : t("Open"), icon: Icons.TranscriptIcon, onPick: () => (paneOn ? openFull(one.id) : setOpenId(one.id)) });
    // The same selection mode X and Select start, with this recording ticked.
    if (one && !selecting) add("select", { label: t("Select"), icon: Icons.SelectIcon, shortcut: "X", onPick: () => startSelecting(one.id) });
    if (one) add("rename", { label: t("Rename…"), icon: Icons.RenameIcon, group: organise, onPick: () => setOrganise({ kind: "rename", item: one }) });
    add("move", { label: t("Move to project…"), icon: Icons.MoveIcon, group: organise,
      onPick: () => setOrganise({ kind: "move", ids: [...ids], title: one?.title, current: one ? one.client?.id ?? null : undefined }) });
    // Lists (D14): tick the lists the recordings go in, or make a new one for them. Add to list takes Label…'s place;
    // a server without lists keeps Label….
    if (!lists) add("label", { label: t("Label…"), icon: Icons.LabelIcon, group: organise, onPick: () => setOrganise({ kind: "label", ids: [...ids] }) });
    if (lists) {
      add("lists", addToListMenu({ lists, chosen, onToggle: (list, on) => void putInList(ids, list, on), onNew: () => setNewLabel({ ids: [...ids] }) }));
    }
    // PIN-01: each says and draws what it does: Unpin with the pin slashed, Delete with plan with the infinity slashed.
    if (!all((i) => !!i.pinned)) add("pin", { label: t("Pin"), icon: Icons.PinIcon, group: organise, onPick: () => void bulk(ids, "pin", t("Pinned")) });
    if (!none((i) => !!i.pinned)) add("unpin", { label: t("Unpin"), icon: Icons.PinOffIcon, group: organise, onPick: () => void bulk(ids, "unpin", t("Unpinned")) });
    if (!all((i) => !!i.keep)) add("keep", { label: t("Keep forever"), icon: Icons.KeepIcon, group: organise, onPick: () => void bulk(ids, "keep", t("Kept forever")) });
    if (!none((i) => !!i.keep)) add("unkeep", { label: t("Delete with plan"), icon: Icons.KeepOffIcon, group: organise, onPick: () => void bulk(ids, "unkeep", t("Will be deleted with your plan")) });
    // Mark as important (UX-22): actions.json's item, the same as a right-click's (the selection bar's ⋮ and the
    // recording page's menu have it too); with Not important too for a mix.
    for (const { key, item } of importantItems(ids)) add(key, { ...item, group: organise });
    // Mark as read and Mark as unread (contract 2.0.0-y).
    for (const { key, item } of readItems(ids)) add(key, { ...item, group: organise });
    // A rule for the person called (contract 2.0.0-w, while the account's call rules are on).
    const ruleItem = one ? callerRuleItem(one) : null;
    if (ruleItem) add("rule", { ...ruleItem, group: organise });
    if (!one || isUntranscribed(one)) {
      add("transcribe", ids.length > MAX_TRANSCRIBE
        ? { label: t("Transcribe (:max at a time)", { max: MAX_TRANSCRIBE }), icon: Icons.TranscriptIcon, group: organise, disabled: true }
        : { label: t("Transcribe…"), icon: Icons.TranscriptIcon, group: organise, onPick: () => setOrganise({ kind: "transcribe", ids: [...ids] }) });
    }
    for (const item of own.organise ?? []) add(item.label, { group: organise, ...item });
    add("export", own.export ?? exportMenu((format) => void exportRecordings(ids, format, say, shownExportView(chosen))));
    // Export ▸ For AI, with screens (AIX-01) for one transcribed row; the recording page has it in its own Export.
    const aiTranscript = one && !own.export ? aiTranscriptOf(one) : null;
    if (aiTranscript) {
      add("exportForAi", { label: t("For AI, with screens"), icon: Icons.DownloadIcon, group: exporting,
        items: AI_EXPORT_FORMATS.map(({ format, label }) => ({ label, onPick: () => void exportForAi(aiTranscript, format, say) })) });
    }
    for (const item of own.export_more ?? []) add(item.label, { group: exporting, ...item });
    add("ai", { label: t("Copy for AI"), icon: Icons.SparkleIcon, group: exporting, onPick: own.ai ?? (() => void copyForAiToClipboard(chosen, say)) });
    if (one) add("whatsapp", { label: t("Send to WhatsApp…"), icon: Icons.SendIcon, group: exporting, onPick: own.whatsapp ?? (() => setOrganise({ kind: "whatsapp", item: one })) });
    add("delete", { label: ids.length === 1 ? t("Delete") : t("Delete :count", { count: ids.length }), icon: Icons.TrashIcon, group: t("Danger"), danger: true, shortcut: "Del", onPick: () => deleteOrAsk(ids) });
    return list.map(({ key: _key, ...item }) => item);
  };

  /**
   * A row's actions on hover and keyboard focus (UX-06), in place of when and how long: Transcribe for Audio only, Pin or
   * Unpin (PIN-01: Unpin draws the pin slashed, so a pinned row never offers the pin it would pin with), Label, then ⋯
   * (the whole menu, as a right-click).
   */
  const rowActions = (item: LibraryItem, r: RowModel): ReactNode => (
    <>
      {r.state?.key === "audio_only" && (
        <Button size="sm" variant="quiet" icon={Icons.TranscriptIcon} aria-label={t("Transcribe :title", { title: r.title })} title={t("Transcribe")}
          onClick={() => setOrganise({ kind: "transcribe", ids: [item.id] })}>{t("Transcribe")}</Button>
      )}
      <Button size="sm" variant="quiet" icon={item.pinned ? Icons.PinOffIcon : Icons.PinIcon} aria-label={item.pinned ? t("Unpin :title", { title: r.title }) : t("Pin :title", { title: r.title })}
        title={item.pinned ? t("Unpin") : t("Pin")}
        onClick={() => void bulk([item.id], item.pinned ? "unpin" : "pin", item.pinned ? t("Unpinned") : t("Pinned"))} />
      {lists ? (
        <Menu label={t("Label :title", { title: r.title })} button={{ variant: "quiet", size: "sm", icon: Icons.LabelIcon, title: t("Label") }}
          items={() => addToListMenu({ lists, chosen: [item], onToggle: (list, on) => void putInList([item.id], list, on), onNew: () => setNewLabel({ ids: [item.id] }) }).items ?? []} />
      ) : (
        <Button size="sm" variant="quiet" icon={Icons.LabelIcon} aria-label={t("Label :title", { title: r.title })} title={t("Label")} onClick={() => setOrganise({ kind: "label", ids: [item.id] })} />
      )}
      {/* The same menu as a right-click (UX-22): the system's on a Mac, ours elsewhere. */}
      {currentPlatform() === "macos" ? (
        <Button size="sm" variant="quiet" icon={Icons.MoreIcon} aria-label={t("More for :title", { title: r.title })} aria-haspopup="menu"
          onClick={(e) => showMenu({ at: menuPointFor(e.currentTarget), ids: [item.id] })} />
      ) : (
        <Menu label={t("More for :title", { title: r.title })} items={() => recordingMenu([item.id]).items} button={{ variant: "quiet", size: "sm", icon: Icons.MoreIcon }} />
      )}
    </>
  );

  const restore = async (b: BinItem) => {
    try {
      await api.restoreSession(b.id);
      setBin((list) => list?.filter((x) => x.id !== b.id) ?? list);
      await load();
      say(t('":title" restored', { title: b.title || t("Recording") }), keepAfterRestore([b.id]));
    } catch (e) {
      sayProblem(say, errorMessage(e));
    }
  };
  const eraseNow = async (b: BinItem) => {
    setErase(null);
    try {
      await api.eraseFromBin(b.id);
      setBin((list) => list?.filter((x) => x.id !== b.id) ?? list);
      say(t('":title" deleted forever', { title: b.title || t("Recording") }));
    } catch (e) {
      sayProblem(say, errorMessage(e));
    }
  };

  const open = openId ? items?.find((i) => i.id === openId) ?? null : null;
  const paneItem = paneOn && paneId ? items?.find((i) => i.id === paneId && !i.deleted) ?? null : null;
  const shownIds = useMemo(() => shown.map((i) => i.id), [shown]);
  // A row that leaves the screen (a filter, the search, a folded section, another view) leaves the selection too.
  useEffect(() => {
    const visible = new Set(shownIds);
    setPicked((p) => ([...p].every((id) => visible.has(id)) ? p : new Set([...p].filter((id) => visible.has(id)))));
  }, [shownIds]);
  // UX-17: the pane's recording off the list: deleted or moved to Trash (from the row, the pane's ⋯ or elsewhere), the
  // pane goes on to the row that took its place, as Mail does; filtered out or folded away, the pane is emptied.
  const shownBefore = useRef<readonly string[]>([]);
  useEffect(() => {
    const before = shownBefore.current;
    shownBefore.current = shownIds;
    if (!paneId || shownIds.includes(paneId)) return;
    const gone = !listNow.current.items?.some((i) => i.id === paneId && !i.deleted);
    const at = before.indexOf(paneId);
    const after = at < 0 ? [] : [...before.slice(at + 1), ...before.slice(0, at).reverse()];
    showInPane(gone ? after.find((id) => shownIds.includes(id)) ?? null : null);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [shownIds]);
  const pickedIds = shownIds.filter((id) => picked.has(id));
  const allPicked = shownIds.length > 0 && pickedIds.length === shownIds.length;
  shownCount.current = shownIds.length;
  // Picking turns the toolbar into the selection bar; it stays until Esc, Cancel, or nothing is picked.
  const choosing = selecting || pickedIds.length > 0;
  // Picking (the selection bar takes the tabs row's place), a tab or the filters change what is stuck without a scroll.
  useEffect(() => {
    remark.current();
  }, [choosing, tab, applied]);
  // More picked than the core takes at once: the actions wait and the bar says why.
  const tooMany = pickedIds.length > MAX_BULK;
  const toggle = (id: string) => {
    setSelecting(true);
    anchor.current = id;
    setPicked((now) => {
      const next = new Set(now);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  };
  /** A range from the last ticked row to this one, added to what is picked. */
  const pickRange = (id: string) => {
    if (!anchor.current || !shownIds.includes(anchor.current)) return toggle(id);
    const [a, b] = [shownIds.indexOf(anchor.current), shownIds.indexOf(id)].sort((x, y) => x - y);
    setSelecting(true);
    setPicked((now) => new Set([...now, ...shownIds.slice(a, b + 1)]));
    anchor.current = id;
  };
  const startSelecting = (id: string) => {
    setSelecting(true);
    anchor.current = id;
    setPicked(new Set([id]));
  };
  const pickAll = () => {
    setSelecting(true);
    setPicked(new Set(shownIds));
  };
  /**
   * Dragging rows onto a project in the sidebar (classic's, lib/dragMove.ts): the row pressed, or every picked row when
   * it is one of them; the same move as Move to project….
   */
  const rowDrag = (item: LibraryItem, e: ReactPointerEvent<HTMLButtonElement>) => {
    if (trash) return;
    beginRecordingDrag(e, () => {
      const ids = choosing && picked.has(item.id) ? pickedIds : [item.id];
      const titles = (items ?? []).filter((i) => ids.includes(i.id)).map((i) => i.title);
      return { ids, label: dragLabel(titles) };
    }, (ids, projectId) => void dropMove(ids, projectId));
  };
  const dropMove = async (ids: string[], projectId: string | null) => {
    if (ids.length > MAX_BULK) return say(tooManyWords(ids.length));
    try {
      const changed = await api.bulkSessions(ids, "move", projectId);
      if (!projectId) {
        // No project (today's Inbox): out of every project.
        say(ids.length === 1 ? t("Taken out of its project") : tc(":count recording taken out of their projects|:count recordings taken out of their projects", changed));
      } else {
        const name = (await api.clients().catch(() => null))?.data.find((c) => c.id === projectId)?.name ?? t("the project");
        say(ids.length === 1 ? t("Moved to :name", { name }) : tc(":count recording moved to :name|:count recordings moved to :name", changed, { name }));
      }
      endSelection();
      await load();
    } catch (e) {
      sayProblem(say, errorMessage(e));
    }
  };
  const rowClick = (item: LibraryItem, e: ReactMouseEvent<HTMLButtonElement>) => {
    // The press that ended a drag never opens or ticks the row.
    if (dragJustEnded()) return;
    // Another row pressed: the tint of the one you came back from goes (UX-25).
    if (lastOpened?.id !== item.id) setLastOpened(null);
    if (e.shiftKey && anchor.current && shownIds.includes(anchor.current)) pickRange(item.id);
    else if (choosing || e.shiftKey || e.metaKey || e.ctrlKey) toggle(item.id);
    // UX-17: a click shows it in the preview pane, the row focused (a Mac's click leaves a button unfocused) so J, K,
    // Space and the arrows answer next; Enter (a click with no count) or a double-click opens the full page.
    else if (paneOn && e.detail === 1) {
      e.currentTarget.focus({ preventScroll: true });
      showInPane(item.id);
    } else if (paneOn) openFull(item.id);
    else setOpenId(item.id);
  };
  const rowMenu = (item: LibraryItem, e: ReactMouseEvent<HTMLElement> | ReactKeyboardEvent<HTMLButtonElement>) => {
    const pointer = "clientX" in e && (e.clientX || e.clientY);
    if (rowMenuOn) {
      // A right-click: at the pointer. Shift+F10 or the Menu key: under the row's chevron, as a click on it does.
      const chevron = e.currentTarget.closest("li")?.querySelector<HTMLElement>(".el-rec__chevron");
      if (pointer) openRowMenu(item, { point: { x: (e as ReactMouseEvent).clientX, y: (e as ReactMouseEvent).clientY } }, false);
      else if (chevron) openRowMenu(item, { anchor: chevron.getBoundingClientRect() }, true);
      else { const at = menuPointFor(e.currentTarget); openRowMenu(item, { point: at }, false); }
      return;
    }
    const at = pointer ? { x: (e as ReactMouseEvent).clientX, y: (e as ReactMouseEvent).clientY } : menuPointFor(e.currentTarget);
    showMenu({ at, ids: choosing && picked.has(item.id) ? pickedIds : [item.id] });
  };
  /** A row's checkbox: ticks it (Shift: the range from the last one ticked). */
  const pickRow = (item: LibraryItem, e: ReactMouseEvent<HTMLElement>) => (e.shiftKey ? pickRange(item.id) : toggle(item.id));

  /** A row's source logo or label: the list shows only that source, or that label, too (it adds to the section). */
  const quick = (section: Exclude<SectionKey, "date">, value: string) => {
    const now = spec[section];
    if (now?.values.includes(value) && now.op !== "is_not") return;
    const base = now?.op === "is_not" ? { ...spec, [section]: { op: "is" as const, values: [] } } : spec;
    setSpec(toggleValue(base, section, value));
  };
  const clearFilters = () => {
    setSpec({});
    setQuery("");
  };
  /**
   * What Save as view keeps (contract 2.0.0-p: filters, search, sort, group, density). Where the list started from a
   * label, Important or Audio only (Status is not transcribed), that is kept as its filter; Needs you and Unread have
   * none, so a view saved there keeps the filters and the search (the dialog says so).
   */
  const viewSpec = (): ViewSpec => {
    let filters = spec;
    const add = (section: "labels" | "marked" | "status", value: string) => {
      if (!filters[section]?.values.includes(value) || filters[section]?.op === "is_not") filters = toggleValue(filters[section]?.op === "is_not" ? clearSection(filters, section) : filters, section, value);
    };
    if (labelKey) add("labels", labelKey);
    if (baseView === "important") add("marked", "important");
    if (baseView === "audio_only") add("status", "not_transcribed");
    return { filters, search: query.trim() || null, sort: choice.sort, group: choice.group, density };
  };
  const unsaved = baseView === "needs" || baseView === "unread";
  const canSave = filtersOn > 0 || !!query.trim() || (baseView !== "all" && !unsaved) || !!labelKey;
  const changed = !!savedView && JSON.stringify([cleanSpec(spec), query.trim() || null, choice.sort, choice.group])
    !== JSON.stringify([cleanSpec(savedView.spec.filters), savedView.spec.search ?? null, savedView.spec.sort, savedView.spec.group]);

  // Keys for the list (PLAN_LIBRARY_FILTERS §5): F the filters; ⌘F / Ctrl+F (and /) the search; Esc ends a selection,
  // else closes the filters; J and K move between rows, Enter opens one, X ticks it; ⌘A / Ctrl+A picks every row shown;
  // Delete sends the picked (or the focused) ones to Trash with Undo.
  const keys = useRef<(e: KeyboardEvent) => void>(() => undefined);
  /** Inside the shell (its title row has ← → and the one search): set where usePageHistory and usePageTitle answer. */
  const inShellRef = useRef(false);
  const inTitleRowRef = useRef(false);
  /** UX-17: Space's keydown on a row went to the pane (played, or showed the row): its keyup must not press the row. */
  const spaceTaken = useRef(false);
  /** UX-17: the list's current row (the pane's recording), else the first row, gets focus. */
  const focusPaneRow = () => {
    const el = root.current;
    const id = paneIdRef.current;
    const row = (id ? el?.querySelector<HTMLElement>(`.el-lib-list [data-row-id="${CSS.escape(id)}"]`) : null) ?? el?.querySelector<HTMLElement>(".el-lib-list [data-row-id]");
    row?.focus();
    row?.scrollIntoView?.({ block: "nearest" });
  };
  /** UX-17: focus into the pane: its first control (Open full page), else the pane itself. */
  const focusIntoPane = () => {
    const pane = paneSection.current;
    (pane?.querySelector<HTMLElement>('button:not([disabled]), [href], input:not([disabled]), [tabindex]:not([tabindex="-1"])') ?? pane)?.focus();
  };
  // The pane's recording gone (another one, deleted, the pane closed) with focus in it: focus goes to the current row.
  const paneHadFocus = useRef(false);
  useLayoutEffect(() => {
    if (!paneHadFocus.current) return;
    const active = document.activeElement;
    if (active && active !== document.body && paneSection.current?.contains(active)) return;
    paneHadFocus.current = false;
    if (!active || active === document.body) focusPaneRow();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [paneItem?.id, paneOn]);
  keys.current = (e: KeyboardEvent) => {
    if (organise || context || savingView || newLabel) return;
    // Something lies over the page (a window, a question, a menu): the keys are its own, wherever the keyboard stands.
    // One Esc closes it alone; the recording, the picked rows and the filters wait for the next one. A recording opened
    // beside the table is the page's own, and Esc closes the filters' drawer below.
    if (overPage(e.key === "Escape" ? ".el-drawer, .el-filter--drawer" : ".el-drawer")) return;
    const mod = e.metaKey || e.ctrlKey;
    // With a non-Latin layout on (Urdu), the Latin key at the same place: J, K, X, F, / and ⌘F, ⌘A answer (D-221).
    const key = latinKey(e);
    const inside = e.target instanceof Node && !!root.current?.contains(e.target);
    // UX-17: the preview pane is the recording's. F6 goes from the list's current row into the pane and back, Esc in the
    // pane back to the row, and ⇧⌘U marks the recording shown when nothing is picked; else, with focus in the pane or
    // a dialog over the window, the list's keys (⌘A, Esc, ⌘F, J, K…) are left alone.
    const inPreview = e.target instanceof Element && !!e.target.closest(".el-lib-preview");
    const modal = paneOn && !!document.querySelector('[role="alertdialog"], [aria-modal="true"]');
    // F6 only with the pane on screen (no recording open over the list): row → pane → the toast, when one is up → row.
    // From the pane to the toast is the toast's own F6 (Toast.tsx); from the toast it comes back to the row.
    if (paneOn && !open && paneSection.current && !modal && !e.defaultPrevented && e.key === "F6" && !mod && !e.altKey) {
      const toast = document.querySelector<HTMLElement>(".el-toast");
      if (toast && e.target instanceof Node && toast.contains(e.target)) {
        e.preventDefault();
        focusPaneRow();
        return;
      }
      if (inside && !(inPreview && toast)) {
        e.preventDefault();
        if (inPreview) focusPaneRow();
        else focusIntoPane();
        return;
      }
    }
    if (paneOn && inside && !modal && !e.defaultPrevented) {
      if (inPreview && e.key === "Escape" && !paneSection.current?.querySelector(".el-findbar")) {
        e.preventDefault();
        focusPaneRow();
        return;
      }
      if (inPreview && paneItem && !pickedIds.length && keyMatches(e, shortcutOf("recording.unread", currentPlatform()))) {
        e.preventDefault();
        runAction("recording.unread", recordingContext([paneItem.id]));
        return;
      }
    }
    if (inPreview || modal) return;
    // ⌘F / Ctrl+F: this Library's search, before the window's (the palette); an open recording keeps it for Find.
    // In the shell's title row (inTitleRow) ⌘F is the row's: it searches this view and says so ("In: All recordings").
    if (!open && !trash && items && !inTitleRowRef.current && mod && !e.altKey && !e.shiftKey && key.toLowerCase() === "f" && !e.defaultPrevented) {
      if (document.querySelector('[role="alertdialog"], [aria-modal="true"]')) return;
      e.preventDefault();
      root.current?.querySelector<HTMLInputElement>('input[type="search"]')?.focus();
      return;
    }
    if (typing(e.target)) return;
    // UX-17: Space and ←/→ on a row (or with nothing focused) are the pane's player; Enter still opens the full page.
    const onRow = e.target instanceof HTMLElement && !!e.target.dataset.rowId;
    if (paneOn && paneItem && !choosing && !mod && !e.altKey && (onRow || e.target === document.body) && !e.defaultPrevented) {
      const player = e.key === " " ? "toggle" : e.key === "ArrowLeft" ? (e.shiftKey ? "back10" : "back5") : e.key === "ArrowRight" ? (e.shiftKey ? "forward10" : "forward5") : null;
      const rowId = onRow ? (e.target as HTMLElement).dataset.rowId : undefined;
      if (player && rowId && rowId !== paneItem.id) {
        // Another row than the pane's: it is shown first; the next press plays it.
        e.preventDefault();
        if (e.key === " ") spaceTaken.current = true;
        showInPane(rowId);
        return;
      }
      if (player && paneHandle.current?.key(player)) {
        e.preventDefault();
        if (e.key === " ") spaceTaken.current = true;
        paneUsed(paneItem.id);
        return;
      }
    }
    // ⌘[ and ⌘] (Ctrl on Windows): Back and Forward; with a recording open, ⌘[ goes back to the list. Never while typing
    // (the search, a field, the pill editor) or with a question open.
    // In the shell the title row answers them (usePageHistory), asking the Library first: nothing moves twice.
    if (!inShellRef.current && mod && !e.altKey && !e.shiftKey && (key === "[" || key === "]") && !e.defaultPrevented) {
      if (document.querySelector('[role="alertdialog"], [aria-modal="true"]')) return;
      e.preventDefault();
      back.current(key === "[" ? "back" : "forward");
      return;
    }
    // One-letter keys (F, /, J, K, X) answer only while focus is in the Library (WCAG 2.1.4, as the web): never while
    // it is in the sidebar, the player or anywhere else in the window.
    if (!mod && !e.altKey && ["f", "F", "/", "j", "k", "x"].includes(key) && !inside) return;
    // Esc closes the open recording and goes back to the list (its row gets focus again); an open Find bar first, which
    // the recording's page closes.
    if (open && e.key === "Escape" && !e.defaultPrevented) {
      if (root.current?.querySelector(".el-findbar")) return;
      e.preventDefault();
      setOpenId(null);
      setFocusAfter({ rowId: open.id, seq: ++seq.current });
      return;
    }
    // ⇧⌘U / Ctrl+Shift+U on the recording open now (Mark as unread, or read once it is unread).
    if (open && !e.defaultPrevented && keyMatches(e, shortcutOf("recording.unread", currentPlatform()))) {
      e.preventDefault();
      runAction("recording.unread", recordingContext([open.id]));
      return;
    }
    if (open || trash || !items) return;
    if (key === "/" && !mod && !e.altKey) {
      e.preventDefault();
      // In the shell the search is the title row's, outside the Library: / opens it as ⌘F (Edit › Find…) does.
      if (inTitleRowRef.current && runAction("edit.find", { platform: currentPlatform() })) return;
      root.current?.querySelector<HTMLInputElement>('input[type="search"]')?.focus();
      return;
    }
    if ((key === "f" || key === "F") && !mod && !e.altKey) {
      e.preventDefault();
      setPanel(!panel);
      return;
    }
    const focused = (document.activeElement as HTMLElement | null)?.closest<HTMLElement>("[data-row-id]")?.dataset.rowId
      ?? (document.activeElement as HTMLElement | null)?.dataset?.rowId;
    // The menus' keys (actions.json, UX-22): Rename… F2, Transcribe ⌘T / Ctrl+T, Mark as important ⇧⌘L / Ctrl+Shift+L,
    // on the picked recordings or the focused one, through the registry (the menus show only the keys answered here).
    for (const id of KEYED_HERE) {
      if (!keyMatches(e, shortcutOf(id, currentPlatform()))) continue;
      const ids = choosing && pickedIds.length ? pickedIds : focused ? [focused] : [];
      if (!ids.length || e.defaultPrevented) return;
      e.preventDefault();
      runAction(id, recordingContext(ids));
      return;
    }
    if (mod && key.toLowerCase() === "a" && !e.shiftKey) {
      e.preventDefault();
      pickAll();
    } else if (e.key === "Delete" || (e.key === "Backspace" && mod)) {
      const ids = choosing && pickedIds.length ? pickedIds : focused ? [focused] : [];
      if (!ids.length) return;
      e.preventDefault();
      if (ids.length > MAX_BULK) {
        say(tooManyWords(ids.length));
        return;
      }
      deleteOrAsk(ids);
    } else if (e.key === "Escape" && choosing) {
      e.preventDefault();
      endSelection();
    } else if (e.key === "Escape" && panel && !e.defaultPrevented) {
      e.preventDefault();
      setPanel(false);
    } else if (((key === "j" || key === "k") || ((key === "ArrowDown" || key === "ArrowUp") && focused && !e.shiftKey)) && !mod && !e.altKey) {
      // J K, and ↓ ↑ on a row (FIX-06: the list by arrows too), go from row to row.
      const rows = [...(root.current?.querySelectorAll<HTMLElement>("[data-row-id]") ?? [])];
      if (!rows.length) return;
      e.preventDefault();
      const at = rows.findIndex((r) => r.dataset.rowId === focused);
      const down = key === "j" || key === "ArrowDown";
      const to = at < 0 ? 0 : Math.max(0, Math.min(rows.length - 1, at + (down ? 1 : -1)));
      rows[to].focus();
      rows[to].scrollIntoView?.({ block: "nearest" });
      // UX-17: with the preview pane, the row moved to shows in it once the keys rest.
      if (paneOn && rows[to].dataset.rowId) followInPane(rows[to].dataset.rowId);
    } else if (key === "x" && focused && !mod && !e.altKey) {
      e.preventDefault();
      toggle(focused);
    } else if (labelsV2 && lists && key.toLowerCase() === "l" && focused && !mod && !e.altKey && !e.shiftKey) {
      // labels_v2: L opens the Labels list under the row's end (its chevron with row_menu_v2), on the ticked ones when
      // it is one of them.
      e.preventDefault();
      const row = root.current?.querySelector<HTMLElement>(`[data-row-id="${CSS.escape(focused)}"]`)?.closest("li");
      const at = row?.querySelector<HTMLElement>(".el-rec__chevron") ?? row?.querySelector<HTMLElement>(".el-rec__end") ?? row;
      if (!at) return;
      setContext(null);
      setRowMenuAt({ ids: choosing && picked.has(focused) ? pickedIds : [focused], from: { anchor: at.getBoundingClientRect() }, rowId: focused, chevron: false, labels: true });
    }
  };
  // UX-17: the keyup half of Space on a row given to the pane's player (a button would open the full page on it).
  // Only when its keydown went to the player (or showed the row): with nothing to play, Space presses the row.
  const keyUp = useRef<(e: KeyboardEvent) => void>(() => undefined);
  keyUp.current = (e: KeyboardEvent) => {
    if (e.key !== " ") return;
    if (spaceTaken.current) e.preventDefault();
    spaceTaken.current = false;
  };
  useEffect(() => {
    const on = (e: KeyboardEvent) => keys.current(e);
    const up = (e: KeyboardEvent) => keyUp.current(e);
    document.addEventListener("keydown", on);
    document.addEventListener("keyup", up);
    return () => {
      document.removeEventListener("keydown", on);
      document.removeEventListener("keyup", up);
    };
  }, []);
  // Back and Forward from a key or the mouse's side buttons: an open recording closes first (Back), else the places.
  const back = useRef<(way: "back" | "forward") => void>(() => undefined);
  back.current = (way) => {
    if (open) {
      if (way !== "back") return;
      setOpenId(null);
      setFocusAfter({ rowId: open.id, seq: ++seq.current });
      return;
    }
    walk(way);
  };
  useEffect(() => {
    // The mouse's back (button 3) and forward (4): never the web view's own page history. Heard first (the capture phase),
    // so the Library answers before the shell's title row, which walks the places, however often it is drawn again; a
    // press something else took is left alone.
    // In the shell its title row hears them (usePageHistory) and asks the Library first.
    const side = (e: MouseEvent) => !inShellRef.current && (e.button === 3 || e.button === 4);
    const down = (e: MouseEvent) => {
      if (side(e)) e.preventDefault();
    };
    const up = (e: MouseEvent) => {
      if (!side(e) || e.defaultPrevented) return;
      e.preventDefault();
      // Not behind a question or a dialog.
      if (document.querySelector('[role="alertdialog"], [aria-modal="true"]')) return;
      back.current(e.button === 3 ? "back" : "forward");
    };
    window.addEventListener("mousedown", down, true);
    window.addEventListener("mouseup", up, true);
    return () => {
      window.removeEventListener("mousedown", down, true);
      window.removeEventListener("mouseup", up, true);
    };
  }, []);
  useEffect(() => {
    if (openId) endSelection();
  }, [openId, endSelection]);

  const closeOrganise = () => {
    setOrganise(null);
    void load();
  };
  // UX-22 (PLAN_V2_1_POLISH 3b): a recording's right-click menu and its ⋯ are one menu from actions.json; each item
  // sends its id and the registry runs it (the handlers below). Only what fits: what doesn't apply, or can't run here,
  // is left out. Several have the title "3 recordings".
  const recordingContext = (ids: readonly string[]): ActionContext => {
    const chosen = (items ?? []).filter((i) => ids.includes(i.id));
    const every = (test: (i: LibraryItem) => boolean) => chosen.length > 0 && chosen.every(test);
    const one = chosen.length === 1 ? chosen[0] : null;
    return {
      platform: currentPlatform(), targets: [...ids], kind: "recording",
      state: {
        pinned: every((i) => !!i.pinned), important: every((i) => !!i.important), keptForever: every((i) => !!i.keep),
        unread: every((i) => i.opened === false && !readHere.has(i.id)), hasTranscript: !!one && !isUntranscribed(one),
      },
    };
  };
  /** A choice of one (a project, a sort order): a radio item. */
  const oneOf = (item: MenuItem): MenuItem => ({ ...item, radio: true });
  const recordingMenu = (ids: readonly string[], v2 = false): { title?: string; items: MenuItem[] } => {
    // More than the core takes at once: only Mark as read and unread (any number), then a line that says so.
    if (ids.length > MAX_BULK) {
      return { title: manyTitle(ids.length), items: [...readItems(ids, true).map(({ item }) => item), { label: overWords(ids.length), disabled: true, separator: true }] };
    }
    // row_menu_v2: the row menu is the app's own on every system, so its words are the same everywhere (never a Mac's
    // Title Case) and it shows this system's keys (ROW_MENU.md 5, RM3).
    if (v2) return rowMenuItems(ids);
    const ctx = recordingContext(ids);
    const chosen = (items ?? []).filter((i) => ids.includes(i.id));
    const one = chosen.length === 1 ? chosen[0] : null;
    // One recording: Transcribe only while it is Audio only (Ask about this once it has a transcript).
    // For AI, with screens only of a finished final transcript (AIX-01).
    const list = one
      ? RECORDING_ONE.filter((id) => (id !== "recording.transcribe" || rowState(one)?.key === "audio_only") && (id !== "recording.exportForAi" || !!aiTranscriptOf(one)))
      : RECORDING_MANY;
    const inList = (key: string) => chosen.length > 0 && chosen.every((i) => (i.labels ?? []).some((l) => listKey(l) === key));
    const where = one ? one.client?.id ?? "none" : null;
    // A rule for the person called (contract 2.0.0-w): after Move to project's group, before Rename.
    const rule = one ? callerRuleItem(one) : null;
    return {
      title: manyTitle(ids.length),
      items: withCallerRule(rule, withBothImportant(importantItems(ids, true), contextItems(list, ctx, {
        "recording.labels": [
          ...(lists ? choiceItems("recording.labels", lists.map((l) => ({ value: l.key, label: l.name, checked: inList(l.key) })), ctx) : []),
          ...contextItems(["-", "label.new"], ctx).map((item, at) => (at === 0 && lists?.length ? { ...item, separator: true } : item)),
        ],
        "recording.moveToProject": choiceItems("recording.moveToProject", [
          { value: "none", label: appWords(t("No project"), ctx.platform), checked: where === "none" },
          ...[...(projects ?? [])].sort((a, b) => a.name.localeCompare(b.name)).map((p) => ({ value: p.id, label: p.name, checked: where === p.id })),
        ], ctx).map(oneOf),
        "recording.exportAs": choiceItems("recording.exportAs", ZIP_FORMATS.map((f) => ({ value: f.format, label: appWords(t(f.label), ctx.platform) })), ctx),
        "recording.exportForAi": choiceItems("recording.exportForAi", AI_EXPORT_FORMATS.map((f) => ({ value: f.format, label: appWords(f.label, ctx.platform) })), ctx),
      }, LIBRARY_KEYS))).map((item) => (paneOn && item.action === "recording.open" ? { ...item, label: t("Open full page") } : item)),
    };
  };
  /**
   * The Labels list (Labels ▸, L, selection mode's Labels): every label ticked when all the chosen recordings carry it,
   * then New label…. With labels_v2 each label shows its icon (or dot) in its colour, and ticking leaves the list open
   * (several labels at once).
   */
  const labelChoices = (ids: readonly string[], ctx: ActionContext): MenuItem[] => {
    const chosen = (items ?? []).filter((i) => ids.includes(i.id));
    const inList = (key: string) => chosen.length > 0 && chosen.every((i) => (i.labels ?? []).some((l) => listKey(l) === key));
    const marks = labelsV2 ? new Map((lists ?? []).map((l) => [l.key, l])) : null;
    return [
      ...(lists ? choiceItems("recording.labels", lists.map((l) => ({ value: l.key, label: l.name, checked: inList(l.key) })), ctx) : []).map((item) => {
        const list = marks?.get(item.choice ?? "");
        return list ? { ...item, keepOpen: true, mark: <LabelMark name={list.name} colour={list.color} icon={list.icon} decorative /> } : item;
      }),
      ...contextItems(["-", "label.new"], ctx).map((item, at) => (at === 0 && lists?.length ? { ...item, separator: true } : item)),
    ];
  };
  /** labels_v2: the Labels list's search field; a name no label has offers Create label “name” (the new-label dialog, filled in). */
  const labelSearch = (ids: readonly string[]): MenuSearch | undefined => (labelsV2 && lists ? {
    label: t("Search labels"),
    create: (name) => ({ label: t("Create label “:name”", { name }), icon: Icons.PlusIcon, onPick: () => setNewLabel({ ids: [...ids], name }) }),
  } : undefined);
  /** row_menu_v2's items (ROW_MENU.md 5): ROW_MENU_ONE or ROW_MENU_MANY, in sentence case, with this system's keys. */
  const rowMenuItems = (ids: readonly string[]): { title?: string; items: MenuItem[] } => {
    const real = currentPlatform();
    const ctx: ActionContext = { ...recordingContext(ids), platform: "windows" };
    const chosen = (items ?? []).filter((i) => ids.includes(i.id));
    const one = chosen.length === 1 ? chosen[0] : null;
    // RM5: Transcribe only while it is Audio only, as the classic menu's.
    const list = one
      ? ROW_MENU_ONE.filter((id) => (id !== "recording.transcribe" || rowState(one)?.key === "audio_only") && (id !== "recording.exportForAi" || !!aiTranscriptOf(one)))
      : ROW_MENU_MANY;
    // Share › (RM5, the website's): Copy link and Send to WhatsApp… need something heard; Share with people… doesn't.
    const shareRuns: Record<string, () => void> = one ? {
      "file.copyLink": () => setSharing({ item: one, start: "link" }),
      "file.shareWithPeople": () => setSharing({ item: one, start: "send" }),
      "file.sendToWhatsApp": () => setOrganise({ kind: "whatsapp", item: one }),
    } : {};
    const heard = !!one && rowState(one)?.key !== "no_audio";
    const share = one
      ? menuItems(ROW_SHARE.filter((id) => heard || id === "file.shareWithPeople"), { ...ctx, context: true }).map((item) => ({ ...item, onPick: shareRuns[item.action] }))
      : [];
    const where = one ? one.client?.id ?? "none" : null;
    // Mark as important, and Remove important (the plan's words) for any that are; both for a mix.
    const important = (on: boolean) => contextItems(["recording.important"], { ...ctx, state: { ...ctx.state, important: on } }, {}, LIBRARY_KEYS);
    const anyOff = chosen.length === 0 || chosen.some((i) => !i.important);
    const both = [
      ...(anyOff ? important(false) : []),
      ...(chosen.some((i) => !!i.important) ? important(true).map((item) => ({ ...item, label: t("Remove important"), shortcut: anyOff ? undefined : item.shortcut })) : []),
    ].map((item) => ({ item }));
    const shown = withBothImportant(both, contextItems(list, ctx, {
      "recording.labels": labelChoices(ids, ctx),
      "recording.moveToProject": choiceItems("recording.moveToProject", [
        { value: "none", label: t("No project"), checked: where === "none" },
        ...[...(projects ?? [])].sort((a, b) => a.name.localeCompare(b.name)).map((p) => ({ value: p.id, label: p.name, checked: where === p.id })),
      ], ctx).map(oneOf),
      "file.share": share,
      "recording.exportAs": choiceItems("recording.exportAs", ZIP_FORMATS.map((f) => ({ value: f.format, label: t(f.label) })), ctx),
      "recording.exportForAi": choiceItems("recording.exportForAi", AI_EXPORT_FORMATS.map((f) => ({ value: f.format, label: f.label })), ctx),
    }, LIBRARY_KEYS));
    // The keys this window answers, as this system writes them (⌘⌫ on a Mac, Delete on Windows); Select's own X.
    const keys = (item: MenuItem): MenuItem => {
      if (item.action === "recording.select") return { ...item, shortcut: "X" };
      if (!item.action || item.choice !== undefined || !LIBRARY_KEYS.has(item.action)) return item;
      return { ...item, shortcut: shortcutOf(item.action, real) ?? undefined };
    };
    const search = labelSearch(ids);
    return { title: manyTitle(ids.length), items: shown.map(keys).map((item) => (search && item.action === "recording.labels" && item.items ? { ...item, search } : item)) };
  };
  /** Opens the row menu (row_menu_v2) on a row: on the ticked rows when it is one of them in selection mode. */
  const openRowMenu = (item: LibraryItem, from: RowMenuFrom, chevron: boolean) => {
    setContext(null);
    setRowMenuAt({ ids: choosing && picked.has(item.id) ? pickedIds : [item.id], from, rowId: item.id, chevron });
  };
  /** A recording in Trash: Restore | Delete immediately…; Trash itself (its empty space): Empty trash…. */
  const trashMenu = (ids: readonly string[]): MenuItem[] =>
    contextItems(ids.length ? TRASH_ITEM : TRASH, { platform: currentPlatform(), targets: [...ids], kind: "trash" });
  const listSpaceMenu = (): MenuItem[] => {
    const ctx: ActionContext = { platform: currentPlatform(), kind: "list", state: { layoutList: layout === "list", layoutTable: layout === "table" } };
    return contextItems(LIST_SPACE, ctx, {
      "view.sortBy": choiceItems("view.sortBy", SORT_ORDER.map((k: SortKey) => ({ value: k, label: appWords(SORT_NAMES[k], ctx.platform), checked: choice.sort === k })), ctx).map(oneOf),
      "view.groupBy": choiceItems("view.groupBy", GROUP_ORDER.map((k) => ({ value: k, label: appWords(GROUP_NAMES[k], ctx.platform), checked: choice.group === k })), ctx).map(oneOf),
      "view.density": choiceItems("view.density", DENSITIES.map(([d, label]) => ({ value: d, label: appWords(t(label), ctx.platform), checked: density === d })), ctx).map(oneOf),
    }, LIBRARY_KEYS);
  };
  /** Shows a menu at a point: the system's on a Mac (ours if it can't), ours elsewhere. */
  const showMenu = (next: { at: { x: number; y: number }; ids: string[]; space?: true; trash?: true }) => {
    if (currentPlatform() !== "macos") {
      setContext(next);
      return;
    }
    const menu = next.trash ? { title: undefined, items: trashMenu(next.ids) } : next.space ? { title: undefined, items: listSpaceMenu() } : recordingMenu(next.ids);
    void popupNative(menu.items, next.at, menu.title).then((shown) => { if (!shown) setContext(next); });
  };
  /** The list's empty space (below or beside the rows, in the box that scrolls; not a row, a field or a menu): its own menu. */
  const spaceMenu = useRef<(e: MouseEvent) => void>(() => undefined);
  spaceMenu.current = (e: MouseEvent) => {
    const target = e.target instanceof HTMLElement ? e.target : null;
    if (!target || e.defaultPrevented || open || (!trash && (layout === "table" || !items))) return;
    if (target.closest("li, a, button, input, textarea, select, header, .el-lib-row2, .el-banner, .el-empty, [role='status'], [role='menu'], [role='dialog'], [role='toolbar'], [role='tablist'], [data-testid='filter-panel'], .el-filter-panel")) return;
    // Only the list's area, under row 2 (or Trash's list): not the title, the count, a banner or an empty state.
    const el = root.current;
    const list = el?.querySelector<HTMLElement>(trash ? ".el-lib-trash" : ".el-lib-list");
    if (!list) return;
    const from = trash ? list.getBoundingClientRect().top : el?.querySelector(".el-lib-row2")?.getBoundingClientRect().bottom ?? list.getBoundingClientRect().top;
    if (e.clientY < from) return;
    // In Trash its own: Empty trash… (only while it holds something).
    if (trash && !bin?.length) return;
    e.preventDefault();
    showMenu({ at: { x: e.clientX, y: e.clientY }, ids: [], ...(trash ? { trash: true as const } : { space: true as const }) });
  };
  useEffect(() => {
    const box = scrollRootOf(root.current);
    if (!box) return;
    const on = (e: MouseEvent) => spaceMenu.current(e);
    box.addEventListener("contextmenu", on);
    return () => box.removeEventListener("contextmenu", on);
  }, []);
  /** Empty Trash…: asks, then erases every recording in Trash (their audio and transcripts), and says how many. */
  const emptyTrash = async () => {
    const all = bin ?? [];
    if (!all.length) return;
    const ok = await confirmAction({
      title: t("Empty the Trash?"),
      body: tc(":count recording and their transcripts are erased from the server. This can't be undone.|:count recordings and their transcripts are erased from the server. This can't be undone.", all.length),
      confirm: t("Empty Trash"), tone: "danger",
    });
    if (!ok) return;
    let erased = 0;
    for (const b of all) {
      try {
        await api.eraseFromBin(b.id);
        erased++;
      } catch {
        // Counted below: what is left stays in Trash.
      }
    }
    setBin((list) => list?.filter((x) => !all.some((b) => b.id === x.id)) ?? list);
    await loadBin();
    say(erased === all.length ? tc("Trash emptied · :count recording|Trash emptied · :count recordings", erased) : tc("Erased :erased of :total; the rest stay in Trash", erased, { erased, total: all.length }));
  };
  /** Move to project › a project (or No project), as Move to project… does. */
  const moveTo = async (ids: readonly string[], projectId: string | null) => {
    const title = ids.length === 1 ? (items ?? []).find((i) => i.id === ids[0])?.title ?? null : null;
    try {
      await moveRecordings(ids, projectId);
      // ProjectDialogs' movedText, in the window's language.
      const where = projectId ? projectLabel((projects ?? []) as unknown as ClientFolder[], projectId) || t("the project") : "";
      say(projectId ? (ids.length === 1 ? t("Moved “:title” to :where", { title: title || t("the recording"), where }) : t("Moved :count recordings to :where", { count: ids.length, where }))
        : ids.length === 1 ? t("Took “:title” out of its project", { title: title || t("the recording") }) : t("Took :count recordings out of their projects", { count: ids.length }));
      await load();
    } catch (e) {
      sayProblem(say, errorMessage(e));
    }
  };
  // What the Library's menus do (the registry runs these; one code path for every menu that sends these ids).
  const runs: Record<string, ((ctx: ActionContext) => void) | undefined> = {
    // UX-17: beside the preview pane Open is the full page, on from where the pane's player is.
    "recording.open": (c) => { if (c.targets?.[0]) openFull(c.targets[0]); },
    // Open in new window (ROW_MENU.md 5, the desktop only): the recording in a window of its own, its open one in front.
    "recording.openWindow": (c) => {
      const id = c.targets?.length === 1 ? c.targets[0] : null;
      if (!id) return;
      void api.openRecordingWindow(id).catch((e: unknown) => {
        const err = e as { code?: string; max?: number; why?: string } | null;
        // Kept off the screen (EchoLedger's windows hidden, or a whole-screen share): it comes back with them. Kept on screen
        // as a problem is, so the person sees why no window came up.
        if (err?.code === "recording_window_away") {
          sayProblem(say, err.why === "hidden"
            ? t("EchoLedger's windows are hidden. This recording's window comes back when you show them.")
            : t("This recording's window stays off the screen while you share your whole screen. It comes back when the share ends."));
          return;
        }
        const full = err?.code === "recording_windows_full";
        sayProblem(say, full ? t("At most :count recordings open in windows of their own. Close one first.", { count: err?.max ?? 8 }) : errorMessage(e));
      });
    },
    "recording.transcribe": (c) => setOrganise({ kind: "transcribe", ids: [...(c.targets ?? [])] }),
    "recording.pin": (c) => void bulk(c.targets ?? [], c.state?.pinned ? "unpin" : "pin", c.state?.pinned ? t("Unpinned") : t("Pinned")),
    "recording.important": (c) => void bulk(c.targets ?? [], c.state?.important ? "unimportant" : "important", c.state?.important ? t("No longer important") : t("Marked as important")),
    // Keep forever, or Delete with plan once every one is kept (the menu's word says which).
    "recording.keepForever": (c) => void bulk(c.targets ?? [], c.state?.keptForever ? "unkeep" : "keep", c.state?.keptForever ? t("Will be deleted with your plan") : t("Kept forever")),
    // Mark as unread, or Mark as read once every one is unread (the menu's word says which); with none named, the
    // recording open now.
    "recording.unread": (c) => {
      const ids = c.targets?.length ? c.targets : openIdRef.current ? [openIdRef.current] : [];
      void setUnread(ids, !(c.state?.unread ?? recordingContext(ids).state?.unread));
    },
    "recording.labels": (c) => {
      const list = lists?.find((l) => l.key === c.value);
      const ids = c.targets ?? [];
      const all = ids.length > 0 && ids.every((id) => ((items ?? []).find((i) => i.id === id)?.labels ?? []).some((l) => listKey(l) === c.value));
      if (list) void putInList(ids, list, !all);
    },
    "label.new": (c) => (lists ? setNewLabel({ ids: [...(c.targets ?? [])] }) : setOrganise({ kind: "label", ids: [...(c.targets ?? [])] })),
    "recording.moveToProject": (c) => void moveTo(c.targets ?? [], c.value === "none" ? null : c.value ?? null),
    "file.rename": (c) => {
      const one = (items ?? []).find((i) => i.id === c.targets?.[0]);
      if (one && c.targets?.length === 1) setOrganise({ kind: "rename", item: one });
    },
    "recording.exportAs": (c) => {
      const chosen = (items ?? []).filter((i) => c.targets?.includes(i.id));
      if (c.value) void exportRecordings(c.targets ?? [], c.value as BulkExportFormat, say, shownExportView(chosen));
    },
    // Export ▸ For AI, with screens (AIX-01): one recording's package from the server, of its finished transcript.
    "recording.exportForAi": (c) => {
      const one = (items ?? []).find((i) => i.id === c.targets?.[0]);
      const transcriptId = one ? aiTranscriptOf(one) : null;
      if (transcriptId && c.targets?.length === 1 && (c.value === "ai_zip" || c.value === "ai_pdf")) void exportForAi(transcriptId, c.value, say);
    },
    "recording.moveToTrash": (c) => deleteOrAsk(c.targets ?? []),
    // row_menu_v2's Select: selection mode with this recording ticked (as X does).
    "recording.select": (c) => { if (c.targets?.length === 1) startSelecting(c.targets[0]); },
    "file.newRecording": onRecord ? () => onRecord() : undefined,
    // A voice note from the microphone (3b's New voice note), where this computer can record.
    "file.newVoiceNote": onRecord ? () => void api.toggleMicNote().catch((e) => sayProblem(say, errorMessage(e))) : undefined,
    "file.importAudio": onImport ? () => onImport() : undefined,
    "view.sortBy": (c) => { if (c.value) setChoice({ ...choice, sort: c.value as SortKey }); },
    "view.groupBy": (c) => { if (c.value) setChoice({ ...choice, group: c.value as LibraryViewChoice["group"] }); },
    "view.asList": () => setLayout("list"),
    "view.asTable": () => setLayout("table"),
    "view.density": (c) => { if (c.value) setDensity(c.value as Density); },
    "edit.selectAll": () => pickAll(),
    "trash.restore": (c) => { for (const b of (bin ?? []).filter((x) => c.targets?.includes(x.id))) void restore(b); },
    "recording.deleteNow": (c) => { const b = (bin ?? []).find((x) => x.id === c.targets?.[0]); if (b) setErase(b); },
    "trash.empty": () => void emptyTrash(),
  };
  // A built-in view's menu (the sidebar's, UX-22): Unread's Mark all as read, Audio only's Transcribe all… (it asks with
  // the count and the minutes first, as Transcribe does).
  const placeRuns: Record<string, ((ctx: ActionContext) => void) | undefined> = {
    // Every one unread, read at once, then one request per 200, its answers waited for (contract 2.0.0-y).
    "view.markAllRead": () => {
      const unread = (items ?? []).filter((i) => !i.deleted && i.opened === false && !readHere.has(i.id)).map((i) => i.id);
      if (unread.length) void setUnread(unread, false);
    },
    "view.transcribeAll": () => {
      const audioOnly = (items ?? []).filter((i) => !i.deleted && rowState(i)?.key === "audio_only").map((i) => i.id);
      if (audioOnly.length) setOrganise({ kind: "transcribe", ids: audioOnly.slice(0, MAX_TRANSCRIBE), of: audioOnly.length });
    },
  };
  const placeRunsRef = useRef(placeRuns);
  placeRunsRef.current = placeRuns;
  useEffect(() => {
    const offs = Object.keys(placeRunsRef.current).map((id) => registerAction(id, (ctx) => placeRunsRef.current[id]?.(ctx), "place"));
    return () => offs.forEach((off) => off());
  }, []);
  const runsRef = useRef(runs);
  runsRef.current = runs;
  const runnable = Object.keys(runs).filter((id) => runs[id]).join(" ");
  useEffect(() => {
    // Each for its kind of thing: the list's space, else a recording (the sidebar's Rename… of a view is its own).
    const kindOf = (id: string) => ((LIST_SPACE as readonly string[]).includes(id) ? "list" : ([...TRASH, ...TRASH_ITEM] as readonly string[]).includes(id) ? "trash" : "recording");
    const offs = runnable.split(" ").filter(Boolean).map((id) => registerAction(id, (ctx) => runsRef.current[id]?.(ctx), kindOf(id)));
    return () => offs.forEach((off) => off());
  }, [runnable]);
  // FIX-05: the Mac menu bar's Recording menu greys and runs for the selection (else the open recording), as a
  // recording's; its View items (As List, As Table…) for the list's space.
  // UX-17: with nothing picked or open, the recording in the preview pane.
  const menuTargets = pickedIds.length ? pickedIds : openId ? [openId] : paneItem ? [paneItem.id] : [];
  useMenuPart({
    targets: menuTargets, kind: ["recording", "list"],
    state: { ...recordingContext(menuTargets).state, layoutList: layout === "list", layoutTable: layout === "table" },
  });

  const dialogs = (
    <>
      {context?.trash && <ContextMenu label={context.ids.length ? t("Deleted recording actions") : t("Trash actions")} items={trashMenu(context.ids)} at={context.at} onClose={() => setContext(null)} />}
      {rowMenuAt && !rowMenuAt.labels && (
        <RowMenu label={rowMenuAt.ids.length === 1 ? t("Recording actions") : t("Actions for :count recordings", { count: rowMenuAt.ids.length })} title={manyTitle(rowMenuAt.ids.length)}
          items={recordingMenu(rowMenuAt.ids, true).items} from={rowMenuAt.from} onClose={() => setRowMenuAt(null)} />
      )}
      {rowMenuAt?.labels && (
        <RowMenu label={t("Labels")} title={manyTitle(rowMenuAt.ids.length)} items={labelChoices(rowMenuAt.ids, { ...recordingContext(rowMenuAt.ids), platform: "windows" })}
          search={labelSearch(rowMenuAt.ids)} from={rowMenuAt.from} onClose={() => setRowMenuAt(null)} />
      )}
      {context && !context.trash && (context.space
        ? <ContextMenu label={t("List actions")} items={listSpaceMenu()} at={context.at} onClose={() => setContext(null)} />
        : <ContextMenu label={context.ids.length === 1 ? t("Recording actions") : t("Actions for :count recordings", { count: context.ids.length })} title={manyTitle(context.ids.length)}
          items={recordingMenu(context.ids).items} at={context.at} onClose={() => setContext(null)} />)}
      {organise?.kind === "move" && <MoveDialog ids={organise.ids} title={organise.title} current={organise.current} onClose={closeOrganise} say={say} />}
      {organise?.kind === "label" && <LabelDialog ids={organise.ids} known={knownLabels(items ?? [])} onClose={closeOrganise} say={say} />}
      {organise?.kind === "transcribe" && <TranscribeDialog ids={organise.ids} of={organise.of} onClose={closeOrganise} say={say} />}
      {organise?.kind === "whatsapp" && <WhatsAppDialog item={organise.item} onClose={() => setOrganise(null)} say={say} />}
      {sharing && (
        <ShareDialog target={{ kind: "session", id: sharing.item.id, title: sharing.item.title ?? null, hasAudio: !sharing.item.audio_deleted_at }}
          start={sharing.start} view={shownExportView([sharing.item])} onClose={() => setSharing(null)} notify={(text, error) => say(text, undefined, error)} />
      )}
      {newLabel && <NewLabelFor ids={newLabel.ids} name={newLabel.name} labelsV2={labelsV2} onClose={() => setNewLabel(null)} onMade={(list, ids) => void putInList(ids, list, true)} />}
      {savingView && (
        <ViewNameDialog title={t("Save as view")} save={t("Save view")} onClose={() => setSavingView(false)}
          note={unsaved ? t("Saves these filters, the search and the sort as a view in the sidebar, on every device. :place itself stays in the sidebar.", { place: scopeName(scope) })
            : t("Saves these filters, the search and the sort as a view in the sidebar, on every device.")}
          onSave={async (name) => {
            const made = await viewsStore.create(name, viewSpec());
            setSavingView(false);
            show({ kind: "saved", id: made.id }, {}, true);
            say(t("Saved as :name", { name: made.name }));
          }} />
      )}
      <Dialog open={!!askDelete} alert title={tc("Move :count recording to Trash?|Move :count recordings to Trash?", askDelete?.length ?? 0)}
        description={t("They stay in Trash for :time, then their audio and transcripts are erased. Undo brings them back.", { time: trashTime(keepHours) })}
        onClose={() => setAskDelete(null)}
        actions={<><Button onClick={() => setAskDelete(null)}>{t("Cancel")}</Button><Button variant="danger" onClick={() => askDelete && void removeMany(askDelete)}>{t("Move to Trash")}</Button></>} />
      {organise?.kind === "rename" && <RenameDialog item={organise.item} onClose={closeOrganise} say={say}
        onRenamed={(r) => setItems((list) => list?.map((i) => (i.id === r.id ? { ...i, ...r } : i)) ?? list)} />}
    </>
  );
  const toasts = (
    <ToastRegion>
      {message && (
        <Toast key={message.id} message={message.text} actionLabel={message.action?.label} onAction={message.action?.run} error={message.error}
          onClose={() => setMessage((m) => (m?.id === message.id ? null : m))} />
      )}
    </ToastRegion>
  );

  /** A recording's row, the same in the list and in the group Importing. */
  const again = (item: LibraryItem) => (choosing ? null : transcribeAgain(item));
  const recordingRow = (item: LibraryItem, r: RowModel) => (
    <RecordingRow key={item.id} item={item} r={r} compact={density === "compact"} choosing={choosing} picked={picked.has(item.id)}
      labels={rowLabels(item, listByKey, labelsV2)}
      labelChips={labelsV2}
      onLabel={(key) => quick("labels", key)}
      recovered={recovered.has(item.id) ? <Badge tone="accent">{t(RECOVERED_CHIP)}</Badge> : null}
      onClick={(e) => rowClick(item, e)} onPointerDown={(e) => rowDrag(item, e)} onContextMenu={(e) => rowMenu(item, e)}
      onPick={(e) => pickRow(item, e)} last={lastOpened?.id === item.id} unread={item.opened === false && !readHere.has(item.id)}
      current={paneOn && paneId === item.id && !choosing}
      important={!!item.important}
      menu={rowMenuOn ? { label: t("More for :title", { title: r.title }), open: !!rowMenuAt?.chevron && rowMenuAt.rowId === item.id, active: rowMenuAt?.rowId === item.id,
        onOpen: (chevron) => (rowMenuAt?.chevron && rowMenuAt.rowId === item.id ? setRowMenuAt(null) : openRowMenu(item, { anchor: chevron.getBoundingClientRect() }, true)) } : undefined}
      actions={choosing || rowMenuOn ? undefined : rowActions(item, r)} again={again(item)} />
  );

  const labelName = (key: string) => lists?.find((l) => l.key === key)?.name ?? prepared.names.labels.get(key) ?? key;
  const labelColour = (item: LibraryItem, label: string) => lists?.find((l) => l.key === listKey(label))?.color ?? item.label_colors?.[label] ?? null;
  // labels_v2: a recording page's chips look as its row's do, the label's own colour and its icon (without the flag
  // they keep the colours the recording carries, as before).
  const labelLookOf = (item: LibraryItem) => (labelsV2 ? (label: string) => ({ colour: labelColour(item, label), icon: listByKey.get(listKey(label))?.icon ?? null }) : undefined);
  const title = scopeName(scope, { saved: (id) => myViews.find((v) => isView(v, id))?.name, label: labelName });
  // Needs you lists the calls waiting and the uploads that failed here too (the queue above the recordings).
  const needsHere = baseView === "needs" && !filtersOn && !query.trim() && queue.loaded
    ? queueNeedsCount(queue) : 0;
  const count = trash ? bin?.length ?? null : items ? matching + needsHere : null;
  // The window's title row (UX-20) shows the list's place, its count and the search; a recording opened as its own
  // page shows none of them. Without a title row the page keeps its own header (inTitleRow false).
  const inTitleRow = usePageTitle(open && (layout !== "table" || trash) ? null
    // Of all recordings the field says no place: "In: All recordings" said nothing and left the typed word no room.
    : { title, count, search: trash ? undefined : { placeholder: t("Search recordings"), scope: scope.kind === "view" && scope.view === "all" ? "" : title, query, setQuery } });
  /** A toolbar's keys (the selection bar, as the shared SelectionBar): ← → between its controls, Home and End to the ends. */
  const toolbarKeys = (e: ReactKeyboardEvent<HTMLElement>) => {
    const rtl = getComputedStyle(e.currentTarget).direction === "rtl";
    const next = rtl ? "ArrowLeft" : "ArrowRight";
    const prev = rtl ? "ArrowRight" : "ArrowLeft";
    if (!(e.key === next || e.key === prev || e.key === "Home" || e.key === "End") || e.altKey || e.metaKey || e.ctrlKey) return;
    const controls = [...e.currentTarget.querySelectorAll<HTMLElement>('button:not(:disabled), input:not(:disabled), [role="checkbox"]')]
      .filter((c) => !c.closest('[role="menu"]'));
    const at = controls.indexOf(document.activeElement as HTMLElement);
    if (at < 0) return;
    e.preventDefault();
    const to = e.key === "Home" ? 0 : e.key === "End" ? controls.length - 1 : e.key === next ? Math.min(at + 1, controls.length - 1) : Math.max(at - 1, 0);
    controls[to].focus();
  };
  const closeOpen = () => {
    const id = open?.id ?? null;
    setOpenId(null);
    setFocusAfter({ rowId: id, seq: ++seq.current });
  };
  // The title row's ← → (⌘[ ⌘], Alt+← →, the mouse's side buttons) ask the Library first (UX-20): an open recording
  // goes back to the list where it was (UX-25's kept place is this step); else the Library's own steps (a view, a
  // filter, a search); then the places visited. Outside the shell the Library hears those keys itself.
  const inShell = usePageHistory({
    back: open ? closeOpen : stepCounts.back ? () => void walk("back") : null,
    forward: !open && stepCounts.forward ? () => void walk("forward") : null,
  });
  inShellRef.current = inShell;
  inTitleRowRef.current = inTitleRow;
  // In the table a recording opens in a drawer on the end side, over the table, as classic's; the list opens it as its
  // own page, in the list's place, and the keyboard goes there with it when the person opened it (the window reopening
  // on its last recording moves no focus by itself).
  const fullPage = !!open && (layout !== "table" || trash);
  const recordingPage = open && (
    <RecordingPage key={open.id} item={open} startAt={openAt?.id === open.id ? openAt : null} onBack={closeOpen} onMessage={say} onOpenProject={onOpenProject}
      takeFocus={fullPage && madeOpen.current === open.id} labelLook={labelLookOf(open)}
      onItemChanged={(r) => setItems((list) => list?.map((i) => (i.id === r.id ? { ...i, ...r } : i)) ?? list)}
      menu={(own) => menuFor([open.id], new Set(["open", "select", "read", "unread"]), own)} onViews={(v) => rowViews.note(open, v)} />
  );
  if (fullPage) {
    return (
      <div className="el-root el-embedded" data-v2="library" ref={root}>
        {recordingPage}
        {dialogs}
        {toasts}
      </div>
    );
  }
  // The drawer: Close, Esc or a press on the scrim closes it.
  const drawerPage = open && (
    <>
      <div className="el-drawer-scrim" aria-hidden="true" onMouseDown={closeOpen} />
      <Drawer label={recordingName(open.title)} onClose={closeOpen}>{recordingPage}</Drawer>
    </>
  );

  // Sort & display ▾: List or Table (and the table's Columns), Sort, Group by, Density.
  const displayMenu: MenuItem[] = [
    { label: t("List"), group: t("Show as"), checked: layout === "list", radio: true, onPick: () => setLayout("list") },
    { label: t("Table"), group: t("Show as"), checked: layout === "table", radio: true, onPick: () => setLayout("table") },
    ...(layout === "table" ? [{ label: t("Columns"), group: t("Show as"), icon: Icons.ColumnsIcon, items: columnsMenu(columns, setColumns) }] : []),
    ...SORT_ORDER.map((k: SortKey) => ({ label: SORT_NAMES[k], group: t("Sort"), checked: choice.sort === k, radio: true, onPick: () => setChoice({ ...choice, sort: k }) })),
    ...GROUP_ORDER.map((k) => ({ label: GROUP_NAMES[k], group: t("Group by"), checked: choice.group === k, radio: true, onPick: () => setChoice({ ...choice, group: k }) })),
    ...DENSITIES.map(([d, label]) => ({ label: t(label), group: t("Density"), checked: density === d, radio: true, onPick: () => setDensity(d) })),
    // UX-17: only with its flag. "Right" is the end side: the left in right to left (its Urdu says so, a context key).
    ...(previewPane ? (["right", "off"] as const).map((m) => ({ label: m === "right" ? t("library_context.preview_right") : t("Off"), group: t("Preview pane"), checked: previewMode === m, radio: true,
      onPick: () => setPreviewMode(m) })) : []),
  ];
  const viewEmpty = scope.kind === "view" ? emptyView(scope.view) : undefined;
  const panelShown = panel && !trash && !choosing;

  return (
    <div className="el-root el-embedded" data-v2="library" ref={root}>
      <div className={`el-lib${panelShown && !drawer ? " el-lib--panel" : ""}${paneOn ? " el-lib--preview" : ""}`} style={{ ["--el-lib-room" as string]: `${height}px` }}>
        {panelShown && (
          <FilterPanel spec={spec} onSpec={(next) => setSpec(next, "soon")} counts={counts()} drawer={drawer} onClose={() => setPanel(false)}
            onSaveView={() => setSavingView(true)} canSave={canSave} />
        )}
        <div className="el-page el-page--wide el-lib__main el-back-top-room">
          {/* UX-05/UX-20: the window's title row shows the place, its count and the one search (usePageTitle). Without
              it (no title row in this shell) the page keeps a slim header of its own with the same three. */}
          {!inTitleRow && (
            <header className="el-lib-toolbar">
              <PanelToggle />
              <h1 className="el-title-m el-lib-toolbar__title">
                <span dir="auto">{title}</span>
                {count !== null && <span className="el-lib-toolbar__count el-secondary el-num" aria-label={`, ${recordings(count)}`}>{count}</span>}
              </h1>
              {!trash && (
                <SearchField label={t("Search recordings")} value={query} onChange={setQuery} disabled={!items} aria-keyshortcuts="Meta+F Control+F /"
                  placeholder={placeholderFor(width, panelShown && !drawer)} className="el-lib-toolbar__search" />
              )}
            </header>
          )}
          {choosing ? (
            // Selection mode: the tabs row turns into the selection bar, its box lined up with the rows' (UX-05).
            <div className="el-lib-row2 el-selectbar" role="toolbar" aria-label={t("Selected recordings")} onKeyDown={toolbarKeys}>
              <PickBox className="el-lib-toolbar__all" label={allPicked ? t("Unselect all") : t("Select all")} keyshortcuts="Meta+A Control+A"
                checked={allPicked} mixed={pickedIds.length > 0} onClick={() => (allPicked ? setPicked(new Set()) : pickAll())} />
              <h2 className="el-body-strong el-lib-row2__selected" aria-live="polite" dir="auto">{pickedIds.length ? t(":count selected", { count: pickedIds.length }) : t("Select recordings")}</h2>
              {tooMany && <span className="el-caption el-secondary" role="status">{overWords(pickedIds.length)}</span>}
              <div className="el-lib-row2__end">
                {/* row_menu_v2 (ROW_MENU.md 5): Move to project, Labels, Export, Move to Trash and ✕; Transcribe in ⋯. */}
                {!rowMenuOn && (
                  <Button size="sm" variant="quiet" icon={Icons.TranscriptIcon} disabled={!pickedIds.length || tooMany || pickedIds.length > MAX_TRANSCRIBE}
                    onClick={() => setOrganise({ kind: "transcribe", ids: pickedIds })}>
                    {pickedIds.length > MAX_TRANSCRIBE && !tooMany ? t("Transcribe (:max at a time)", { max: MAX_TRANSCRIBE }) : t("Transcribe")}
                  </Button>
                )}
                <Button size="sm" variant="quiet" icon={Icons.MoveIcon} disabled={!pickedIds.length || tooMany}
                  onClick={() => setOrganise({ kind: "move", ids: pickedIds })}>{t("Move to project")}</Button>
                <Button size="sm" variant="quiet" icon={Icons.LabelIcon} disabled={!pickedIds.length || tooMany}
                  {...(labelsV2 && lists ? { "aria-haspopup": "menu" as const, "aria-expanded": !!rowMenuAt?.labels && !rowMenuAt.rowId } : {})}
                  onClick={(e) => {
                    // labels_v2: the Labels list under the button, on every ticked recording (ticks for those all carry).
                    if (!labelsV2 || !lists) return setOrganise({ kind: "label", ids: pickedIds });
                    if (rowMenuAt?.labels && !rowMenuAt.rowId) return setRowMenuAt(null);
                    setRowMenuAt({ ids: pickedIds, from: { anchor: e.currentTarget.getBoundingClientRect() }, rowId: "", chevron: false, labels: true });
                  }}>{rowMenuOn || labelsV2 ? t("Labels") : t("Label")}</Button>
                {pickedIds.length > 0 && !tooMany && (
                  <Menu label={t("Share or export")} button={{ variant: "quiet", size: "sm", icon: Icons.ShareIcon, text: t("Export"), "aria-label": t("Share or export"), title: t("Share or export") }}
                    items={[...exportMenu((format) => void exportRecordings(pickedIds, format, say, shownExportView((items ?? []).filter((i) => pickedIds.includes(i.id))))).items!.map((i) => ({ ...i, group: t("Export transcripts") })),
                      { label: t("Copy for AI"), icon: Icons.SparkleIcon, group: t("Copy"), onPick: () => void copyForAiToClipboard((items ?? []).filter((i) => pickedIds.includes(i.id)), say) }]} />
                )}
                <Button size="sm" variant="quiet" icon={Icons.TrashIcon} title={t("Delete (:key)", { key: "Del" })} aria-keyshortcuts="Delete" disabled={!pickedIds.length || tooMany}
                  onClick={() => deleteOrAsk(pickedIds)}>{rowMenuOn ? t("Move to Trash") : t("Delete")}</Button>
                {pickedIds.length > 0 && (
                  <Menu label={t("More actions")} button={{ variant: "quiet", size: "sm", icon: Icons.MoreIcon }}
                    items={menuFor(pickedIds, new Set(["open", "select", "move", "label", ...(rowMenuOn ? [] : ["transcribe"]), "export", "ai", "delete"]))} />
                )}
                <Button size="sm" variant="quiet" icon={Icons.CloseIcon} aria-label={t("Cancel selection")} aria-keyshortcuts="Escape" onClick={endSelection} />
              </div>
            </div>
          ) : !trash && (
            // Row 2 (40 px): the kinds on the start side (Other only while it has recordings), the list's controls on the end.
            <div ref={row2} className="el-lib-row2">
              <div ref={row2Tabs} className={`el-lib-tabs${row2Fit.scrolls ? " el-lib-tabs--scrolls" : ""}`} role="tablist" aria-label={t("Kinds of recording")}>
                {tabsInRow.map((kind) => (
                  <button key={kind} type="button" role="tab" className="el-lib-tabs__tab" aria-selected={tab === kind} tabIndex={tab === kind ? 0 : -1} data-kind={kind}
                    onClick={() => setTab(kind)} onKeyDown={(e) => {
                      const at = tabsInRow.indexOf(kind);
                      const rtl = getComputedStyle(e.currentTarget).direction === "rtl";
                      const step = e.key === (rtl ? "ArrowLeft" : "ArrowRight") ? 1 : e.key === (rtl ? "ArrowRight" : "ArrowLeft") ? -1 : 0;
                      // Home and End: the first and the last tab (Back to top leaves keys in a tab list alone).
                      const to = e.key === "Home" ? 0 : e.key === "End" ? tabsInRow.length - 1 : step ? (at + step + tabsInRow.length) % tabsInRow.length : -1;
                      if (to < 0) return;
                      e.preventDefault();
                      const next = tabsInRow[to];
                      setTab(next);
                      (e.currentTarget.parentElement?.querySelectorAll<HTMLElement>('[role="tab"]')[tabsInRow.indexOf(next)])?.focus();
                    }}>
                    {LIBRARY_TAB_NAMES[kind]}
                    {paneOn ? <span className="el-visually-hidden">, {tabCount[kind]}</span>
                      : <span className="el-lib-tabs__count el-num" aria-label={`, ${tabCount[kind]}`}>{tabCount[kind]}</span>}
                  </button>
                ))}
              </div>
              {tabsInMore.length > 0 && (
                <span className="el-lib-tabs__more" data-tabs-more="">
                  <Menu label={t("More kinds of recording")} align="start"
                    items={tabsInMore.map((kind) => ({ label: LIBRARY_TAB_NAMES[kind], count: tabCount[kind], onPick: () => setTab(kind) }))}
                    button={{ variant: "quiet", size: "sm", iconEnd: Icons.ChevronDownIcon, text: t("More") }} />
                </span>
              )}
              <div ref={row2End} className="el-lib-row2__end">
                <Button size="sm" variant={filtersOn ? "secondary" : "quiet"} icon={Icons.FilterIcon} aria-expanded={panelShown} aria-keyshortcuts="F"
                  aria-label={row2Fit.labels ? undefined : filtersOn ? t("Filters, :count", { count: filtersOn }) : t("Filters")}
                  title={t("Filters (:key)", { key: "F" })} className={filtersOn ? "el-lib-toolbar__filters el-lib-toolbar__filters--on" : "el-lib-toolbar__filters"} onClick={() => setPanel(!panel)}>
                  {row2Fit.labels && t("Filters")}{filtersOn > 0 && <span className="el-lib-toolbar__n"><span className="el-num">{filtersOn}</span></span>}
                </Button>
                <Menu label={t("Sort & display")} items={displayMenu}
                  button={{ variant: "quiet", size: "sm", icon: Icons.SortIcon, iconEnd: Icons.ChevronDownIcon, text: row2Fit.labels ? t("Sort & display") : undefined,
                    title: t("Sort & display: :sort · Group: :group", { sort: SORT_NAMES[choice.sort], group: GROUP_NAMES[choice.group] }) }} />
              </div>
            </div>
          )}
          {!trash && !choosing && (filtersOn > 0 || changed) && (
            <FilterPills spec={spec} onSpec={(next) => setSpec(next)} counts={counts} names={prepared.names} onClearAll={clearFilters}
              onSaveView={() => setSavingView(true)} onSaveChanges={changed && savedView ? () => {
                void viewsStore.update(savedView.id, viewSpec()).then(() => say(t("Saved :name", { name: savedView.name }))).catch((e) => sayProblem(say, errorMessage(e)));
              } : undefined} />
          )}
          {top && scope.kind === "view" && scope.view === "all" && !filtersOn && !query && !choosing && <LibraryTop {...top} items={items} synced={synced} />}
          {!trash && syncError && items && (
            <Banner tone="danger" icon={Icons.ErrorIcon} testId="library-sync"
              action={<Button size="sm" loading={syncing} loadingLabel={t("Syncing…")} onClick={() => void sync()}>{t("Try again")}</Button>}>
              {t("Couldn't sync with the server. Showing what is saved on this computer.")}
            </Banner>
          )}
          {!trash && !choosing && (
            <QueueV2 queue={queue} reviewRequest={reviewRequest} openWaiting={baseView === "needs"} parts={baseView === "needs" ? "needs" : "progress"}
              known={notUploaded} coming={coming.map((item) => ({ id: item.id, row: recordingRow(item, comingModel(item, rowViews.summaryFor(item))) }))}
              onOpen={setOpenId} compact={density === "compact"} />
          )}
          {!trash && found.length > 0 && (
            <section className="el-group el-hits" aria-label={t("Matches in transcripts")}>
              <h2 className="el-caption el-body-strong el-group__title">{t("In transcripts")}</h2>
              <Card>
                <ul className="el-group__rows">
                  {found.map((r) => {
                    const name = recordingName(r.session.title);
                    return (
                      <li key={r.session.id} className="el-hit">
                        <div className="el-hit__head">
                          <span className="el-body-strong" dir="auto">{name}</span>
                          <span className="el-caption el-secondary">{rowDate(r.session.started_at)}{r.hit_count > r.hits.length ? ` · ${tc(":count matches", r.hit_count)}` : ""}</span>
                        </div>
                        {r.hits.map((h) => (
                          <button key={`${h.transcript_id}-${h.segment_index}`} type="button" className="el-hit__line" onClick={() => openHit(r.session.id, h.start_ms)}
                            aria-label={t("Play :name from :time", { name, time: timestamp(h.start_ms) })}>
                            <span className="el-num el-caption el-secondary">{timestamp(h.start_ms)}</span>
                            <span dir="auto"><b>{h.speaker}:</b> <span lang={heardLang(r.session, h.snippet)}>{snippetParts(h.snippet, h.highlights).map((p, k) => (p.hit ? <mark key={k}>{p.text}</mark> : <span key={k}>{p.text}</span>))}</span></span>
                          </button>
                        ))}
                      </li>
                    );
                  })}
                </ul>
              </Card>
            </section>
          )}
          {trash ? (
            binError ? (
              <EmptyState tone="error" icon={Icons.ErrorIcon} title={t("Trash didn't load")} body={binError} action={<Button variant="primary" onClick={() => void loadBin()}>{t("Try again")}</Button>} />
            ) : !bin ? (
              <Loading label={t("Loading Trash")}>{Array.from({ length: 4 }, (_, i) => <SkeletonRow key={i} />)}</Loading>
            ) : bin.length === 0 ? (
              <EmptyState icon={Icons.TrashIcon} title={t("Trash is empty")} body={binSentence(binHours(bin, keepHours))} />
            ) : (
              <>
                {/* Emptying it stands in the open, by the sentence: only a right-click beside the rows had it. */}
                <div className="el-lib-trash__head">
                  <p className="el-secondary">{binSentence(binHours(bin, keepHours))}</p>
                  <Button size="sm" onClick={() => void emptyTrash()}>{t("Empty Trash…")}</Button>
                </div>
                <List label={t("Deleted recordings")} className="el-lib-trash">
                  {bin.map((b) => (
                    <ListRow key={b.id} icon={Icons.TrashIcon} title={b.title || t("Recording")}
                      badge={b.audio_only ? <Badge>{t("Audio only")}</Badge> : undefined}
                      meta={t("Deleted :date · :erase", { date: rowDate(b.deleted_at), erase: eraseInWords(b.erase_at) })}
                      onContextMenu={(e) => {
                        e.preventDefault();
                        const at = "clientX" in e && (e.clientX || e.clientY) ? { x: e.clientX, y: e.clientY } : menuPointFor(e.currentTarget);
                        showMenu({ at, ids: [b.id], trash: true });
                      }}
                      control={
                        <span className="el-row__buttons">
                          <Button size="sm" onClick={() => void restore(b)}>{t("Restore")}</Button>
                          <Button size="sm" variant="quiet" icon={Icons.TrashIcon} title={t("Delete forever")} aria-label={t('Delete ":title" forever', { title: b.title || t("Recording") })} onClick={() => setErase(b)} />
                        </span>
                      }
                      endTop={b.duration_ms ? <span className="el-num">{formatDuration(b.duration_ms)}</span> : undefined} />
                  ))}
                </List>
              </>
            )
          ) : error && !items ? (
            <EmptyState tone="error" icon={Icons.ErrorIcon} title={t("The library didn't load")} body={error}
              action={<Button variant="primary" onClick={() => void load()}>{t("Try again")}</Button>} />
          ) : !items ? (
            <Loading label={t("Loading recordings")}>{Array.from({ length: 7 }, (_, i) => <SkeletonRow key={i} />)}</Loading>
          ) : prepared.facts.length === 0 && filesHere && baseView !== "needs" ? (
            // The first file of a new library is on its way: it stands above, and nothing says beside it that there is nothing.
            null
          ) : prepared.facts.length === 0 && needsHere === 0 && scope.kind === "view" && scope.view === "all" ? (
            <EmptyState icon={Icons.LibraryIcon} title={t("No recordings yet")}
              body={t("Calls and meetings you record on this computer or your phone, and files you import, appear here.")}
              action={onImport ? <Button onClick={onImport}>{t("Import")}</Button> : undefined} />
          ) : matching === 0 && needsHere > 0 ? null : matching === 0 && filtersOn > 0 ? (
            <EmptyState icon={Icons.FilterIcon} title={t("No recordings match these filters")}
              body={query ? t("Take a filter off, or clear the search.") : t("Take a filter off, or clear them all.")}
              action={<Button onClick={clearFilters}>{t("Clear filters")}</Button>} />
          ) : matching === 0 && query.trim() ? (
            <EmptyState icon={Icons.SearchIcon} title={t("No recordings match")} body={t("Try another word, or clear the search to see every recording.")}
              action={<Button onClick={() => setQuery("")}>{t("Clear search")}</Button>} />
          ) : matching === 0 && labelKey ? (
            <EmptyState icon={Icons.LabelIcon} title={t("Nothing in :name yet", { name: labelName(labelKey) })} body={t("Add recordings from their ⋮ menu: Labels.")}
              action={<Button onClick={() => show(ALL_SCOPE, {}, true)}>{t("Show all")}</Button>} />
          ) : matching === 0 ? (
            <EmptyState icon={Icons.LibraryIcon} title={viewEmpty?.title ?? t("Nothing in :name yet", { name: title })} body={viewEmpty?.body ?? t("Recordings appear here when they fit this view.")}
              action={<Button onClick={() => show(ALL_SCOPE, {}, true)}>{t("Show all")}</Button>} />
          ) : layout === "table" ? (
            <LibraryTable viewsOf={rowViews.summaryFor} groups={groups} columns={columns} collapsed={collapsed} onFold={fold} selecting={choosing} picked={picked}
              onRow={rowClick} onRowMenu={rowMenu} onRowPointerDown={rowDrag} recovered={recovered} onPick={pickRow} again={again}
              onPickAll={() => (allPicked ? setPicked(new Set()) : pickAll())}
              rowActions={(item) => <Menu label={t("More for :title", { title: recordingName(item.title) })} items={() => menuFor([item.id])} button={{ variant: "quiet", size: "sm", icon: Icons.MoreIcon }} />} />
          ) : (
            <List label={t("Recordings")} className="el-lib-list">
              {groups.map((g) => [
                g.label ? (
                  <ListSection key={g.key} title={groupTitle(g)} count={g.items.length} collapsed={collapsed.has(g.key)}
                    onToggle={() => fold(g.key)}
                    // A folded section's rows can't be picked: its box shows only while it is open.
                    pick={choosing && !collapsed.has(g.key) ? {
                      state: groupPick(g.items, picked), label: groupPick(g.items, picked) === "all" ? t("Clear :name", { name: groupTitle(g) }) : t("Select all in :name", { name: groupTitle(g) }),
                      onToggle: () => setPicked((p) => toggleGroup(g.items, p)),
                    } : undefined} />
                ) : null,
                // In a date group (Today, Yesterday, This week) a row says only the time: its heading says the day.
                ...(collapsed.has(g.key) ? [] : g.items).map((item) => recordingRow(item, rowModel(asNew(readHere.has(item.id) ? { ...item, opened: true } : item), undefined, rowViews.summaryFor(item), TIME_ONLY_GROUPS.has(g.key)))),
              ])}
            </List>
          )}
          <Glide root={root} on={choosing ? "" : filesHere} />
          {/* UX-25: after one screen down, ↑ at the list's bottom end corner (Home, ⌘↑ and Ctrl+Home too). */}
          {items && <BackToTop />}
        </div>
        {paneOn && (
          // UX-17: the recording beside the list, with its player, summary and transcript; the list keeps its keys.
          // A use of it (a press, the player's keys, typing in it) counts the recording as opened at once; moving through
          // it (Tab, F6, Esc) does not. F6 and Esc come back to the row.
          <section ref={paneSection} tabIndex={-1} className="el-lib-preview" aria-label={t("Preview")}
            onFocus={() => { paneHadFocus.current = true; }}
            onBlur={(e) => { if (e.relatedTarget instanceof Node && !e.currentTarget.contains(e.relatedTarget)) paneHadFocus.current = false; }}
            onPointerDown={() => paneUsed(paneIdRef.current)} onKeyDown={(e) => { if (usesPane(e)) paneUsed(paneIdRef.current); }}>
            {paneItem ? (
              <RecordingPage key={paneItem.id} item={paneItem} onBack={() => showInPane(null)} onMessage={say} onOpenProject={onOpenProject} labelLook={labelLookOf(paneItem)}
                onItemChanged={(r) => setItems((list) => list?.map((i) => (i.id === r.id ? { ...i, ...r } : i)) ?? list)}
                menu={(own) => menuFor([paneItem.id], new Set(["select", "read", "unread"]), own)} onViews={(v) => rowViews.note(paneItem, v)}
                inPane={{ onOpenFull: (at) => openFull(paneItem.id, at), handle: paneHandle, onUse: () => paneUsed(paneItem.id) }} />
            ) : shownIds.length > 0 && (
              // Nothing in the list (an empty library, no matches): the list says so, the pane says nothing.
              <EmptyState icon={Icons.LibraryIcon} title={t("Select a recording")} body={t("It opens here. Enter or a double-click opens it on its own page.")} />
            )}
          </section>
        )}
      </div>
      <Dialog open={!!erase} alert title={t("Delete forever?")}
        description={erase ? t('":title" and its transcript are erased from the server. This can\'t be undone.', { title: erase.title || t("Recording") }) : undefined}
        onClose={() => setErase(null)}
        actions={<><Button onClick={() => setErase(null)}>{t("Cancel")}</Button><Button variant="danger" onClick={() => erase && void eraseNow(erase)}>{t("Delete forever")}</Button></>} />
      {drawerPage}
      {dialogs}
      {toasts}
    </div>
  );
}

/**
 * A recording opened from the table: a modal panel on the end side (role="dialog"); focus moves in, Tab stays inside,
 * Esc or Close closes it, and focus goes back to the row.
 */
function Drawer({ label, onClose, children }: { label: string; onClose: () => void; children: ReactNode }) {
  const panel = useRef<HTMLDivElement>(null);
  const close = useRef<HTMLButtonElement>(null);
  const trap = useFocusTrap(panel, close);
  return (
    <div ref={panel} className="el-drawer" role="dialog" aria-modal="true" aria-label={label} tabIndex={-1}
      onKeyDown={(e) => {
        if (e.key === "Escape" && !e.defaultPrevented) {
          e.preventDefault();
          e.stopPropagation();
          onClose();
          return;
        }
        trap(e);
      }}>
      <Button ref={close} variant="quiet" icon={Icons.CloseIcon} className="el-drawer__close" aria-label={t("Close")} aria-keyshortcuts="Escape" onClick={onClose} />
      {children}
    </div>
  );
}
