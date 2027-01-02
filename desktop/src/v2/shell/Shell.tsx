// The v2 app shell (ui_v2.shell), laid out as PLAN_V2_PARITY 2 decides for the desktop: "● Record" at the top, then
// Library, Projects, Live and Ask; at the foot Activity (with how many need you), Settings, the account and the status
// line. Record opens the page where recording starts (today's Home and its Live Assist card). Modules not rebuilt yet
// show today's page inside the new frame; Live and Ask, without their page yet, say where to find them meanwhile. Every
// word is the window's language (D-253, D-255); keys and the app's name stay as they are.
import { newNames } from "../../i18n/names";
import { placeName } from "./NavRail";
import { useEffect, useRef, useState, type KeyboardEvent as ReactKeyboardEvent, type PointerEvent as ReactPointerEvent, type ReactNode } from "react";
import { Avatar, Badge, Button, EmptyState, Icon, Icons, NavItem, Sidebar, Status } from "../components";
import { Menu, type MenuItem } from "../components/Menu";
import { useScrollEdges } from "../components/scrollEdges";
import { initials } from "../settings/initials";
import type { MainTab } from "../../lib/mainView";
import type { ClientFolder, LibraryItem } from "../../lib/ipc";
import { isConfirmOpen } from "../../lib/confirm";
import { DROP_ATTRIBUTE } from "../../lib/dragMove";
import { placeText } from "../../lib/placeNames";
import { clampSidebar, SIDEBAR_DEFAULT, SIDEBAR_MAX, SIDEBAR_MIN } from "../../lib/shell";
import { holdSign, lineSign } from "../../lib/pull";
import { NavShell, type NavShellProps } from "./NavShell";
import { NoProjectDrop, ProjectsPanel, spokenParts, type Place } from "./NavRail";
import { ProjectsSidebar } from "../projects/ProjectsSidebar";
import { setProjectsAccount } from "./kept";
import { keyboardPoint, useProjectMenu } from "./ProjectMenu";
import { t } from "../../i18n";
import { ariaKeys } from "../actions/registry";

/** How long Record ignores presses when the status never changes (the core said no, or was slow to say). */
const PRESS_HOLD_MS = 3000;
/** Below this window height the foot packs tighter, so the sidebar's middle (the Library's sections) keeps its room. */
export const SHORT_BELOW = 820;

/** A key typed into a field, a select, editable text or an open dialog or menu is theirs, never app search's. */
const typing = (target: EventTarget | null) =>
  target instanceof HTMLElement && (target.isContentEditable || ["INPUT", "TEXTAREA", "SELECT"].includes(target.tagName)
    || !!target.closest('[role="dialog"], [role="alertdialog"], [role="menu"], [role="listbox"]'));

/** The app's name at the top of the sidebar, as it is in every language. */
const BRAND = "EchoLedger";

/** Search's keys in the sidebar tooltip: ⌘F on a Mac, Ctrl+F on Windows (⌘K / Ctrl+K open it too). */
export function searchHint(paletteKeys?: string): { title: string; keys: string } {
  const mac = paletteKeys?.startsWith("⌘") ?? false;
  const find = mac ? "⌘F" : "Ctrl+F";
  return { title: t("Search · :keys", { keys: find }), keys: [ariaKeys(find), ariaKeys(mac ? "⌘K" : "Ctrl+K")].join(" ") };
}

export type Module = "record" | "library" | "projects" | "live" | "ask" | "activity" | "settings";

/** The place in the sidebar a page of today's app belongs to. */
export function moduleOf(tab: MainTab): Module {
  switch (tab) {
    case "record": return "record";
    case "activity": return "activity";
    case "projects": return "projects";
    case "library":
    case "shared": return "library";
    case "settings": return "settings";
  }
}

const MODULE_TAB: Record<Exclude<Module, "live" | "ask">, MainTab> = {
  record: "record", library: "library", projects: "projects", activity: "activity", settings: "settings",
};

export { shellStatus, type ShellStatus } from "./status";
import type { ShellStatus } from "./status";
import { RecordedTime } from "./RecordedTime";

export type ShellProps = {
  /** Today's page; its module is highlighted. */
  tab: MainTab;
  /** Grows with every opening of a page, also of `tab` itself: the shell's own pages (Live, Ask, Coach) leave for it. */
  opened?: number;
  onGo: (tab: MainTab) => void;
  status: ShellStatus;
  /** Who is signed in: the profile at the sidebar's foot, which opens Settings. */
  /** The person: the plan's line, their avatar colour (avatar_color) and photo for the avatar (DES-08). */
  me?: { name: string; email: string; plan: string | null; usage?: string | null; color?: number | null; photo?: string | null } | null;
  /** The Live module's page (ui_v2.live); without it Live says where to find its features meanwhile. */
  live?: ReactNode;
  /** The Ask module's page (ui_v2.ask); without it Ask says where to ask meanwhile. */
  ask?: ReactNode;
  /** Coach's page: Live Assist, the interview and meeting coach (live_assist with the new Live); none, no Coach. */
  coach?: ReactNode;
  /** The new shell's own notices above every page (the After a call notice). */
  notices?: ReactNode;
  /** The banners above every page (one at a time). */
  banners?: ReactNode;
  /** How many things need the person (Activity's badge); none or 0 shows no badge. */
  activity?: number;
  /** The badge's colour: red only when something failed (UX-08). */
  activityTone?: "accent" | "danger";
  /** A recording is under way: Record says so and stops it. */
  recording?: boolean;
  /** Record now (or stop); without it (a viewer) Record opens Home. Its promise ends when the core answered. */
  onRecord?: () => unknown;
  /** "Needs setup" in the status line opens Setup & health. */
  onSetup?: () => void;
  /** "Record this call?" in the status line records the call that goes on after its question. */
  onRecordOffered?: () => unknown;
  onVoiceNote?: () => void;
  /** Upload files (the Record menu), Search (the palette, with its keys) and Help & shortcuts, as classic's sidebar. */
  onUpload?: () => void;
  /** New project and Request link (classic's + menu), in Record's menu. */
  onNewProject?: () => void;
  onRequestLink?: () => void;
  /** Search everything (⌘K); the three levels' title row gives what was typed there. */
  onSearch?: (typed?: string) => void;
  searchKeys?: string;
  onHelp?: () => void;
  /** The super admin's Admin panel on the website (classic's avatar menu); none for everyone else. */
  onAdmin?: () => void;
  /**
   * The Library's places under Library (classic's sidebar): Waiting, Pinned and Failed uploads, then the smart folders
   * that hold something (the Inbox always: it takes dropped recordings), each with its count.
   */
  places?: { places: readonly SidebarPlace[]; current: string | null; open: (key: string) => void };
  /**
   * Every project as a tree under Projects (classic's column): pinned ones first, subfolders under their project, each a
   * target for dropped recordings. Without it the pinned projects are listed alone.
   */
  projectTree?: readonly SidebarProject[];
  /** The sub-lists, as classic's sidebar: pinned projects under Projects, Shared's places under Library. */
  pinnedProjects?: readonly { id: string; name: string }[];
  projectId?: string | null;
  onProject?: (id: string) => void;
  shared?: { tabs: readonly (readonly [string, string])[]; current: string | null; open: (tab: string) => void };
  /**
   * The sidebar as an icon rail (the person's choice, "[" or its Collapse button, or a narrow window) and its toggle;
   * left out, the window's width decides alone.
   */
  rail?: boolean;
  onRail?: () => void;
  /** The sidebar's width (200 to 320 px) and its change while its edge is dragged (`done` once let go). */
  width?: number;
  onWidth?: (width: number, done: boolean) => void;
  /** "Uploading 2 recordings…" while something is on its way; `uploadsWait` while the server holds them. */
  uploading?: string | null;
  uploadsWait?: boolean;
  /** The workspace this computer works in, the person's others, and where to invite or switch (classic's top bar). */
  workspace?: ShellWorkspace | null;
  /**
   * The Library's own part of the sidebar (PLAN_LIBRARY_FILTERS: LIBRARY, MY VIEWS, LABELS; LibraryNav.tsx), in place of
   * the Library item with its places and Shared's; Projects is then a section that folds. In the icon rail only the
   * Library's icon shows.
   */
  library?: ReactNode;
  /** At the top of the sidebar's foot: the Library's Trash and when it last synced (LibraryFoot). */
  footStart?: ReactNode;
  /** Beside the person's avatar at the sidebar's foot (CA-A4: the main window's Private switch). */
  meEnd?: ReactNode;
  /** Needs you's count: a dot on the Library's icon in the rail. */
  libraryAttention?: boolean;
  /**
   * The three levels' own parts (with `library`): the other places' panels and feet, the place chosen in the rail (the
   * window brings it back as it was left; `again`: start it over), the badges and dots, call recording, the avatar's menu.
   */
  nav?: {
    /** v21_panel_flyout (UX-02). */
    panelFlyout?: boolean;
    /** sidebar_custom (contract 2.0.0-cg): the person's own sidebar. */
    sidebarCustom?: boolean;
    /** Whose layout the panels keep (the server, the email and the workspace); null until known. */
    layoutFor?: string | null;
    /** The title row's status items (UX-20): Restart to update, the share badge, the zoom chip. */
    titleEnd?: ReactNode;
    /** The title row's start: Windows' menu with every command (PARITY 46). */
    titleStart?: ReactNode;
    /** Show a place from elsewhere (the title row's search: Ask about "…"); each request has a new seq. */
    placeRequest?: { place: Place; seq: number } | null;
    panels?: Partial<Record<Place, ReactNode>>;
    feet?: Partial<Record<Place, ReactNode>>;
    /** The projects are read and there are none (UX-09): Projects has no panel. */
    noProjects?: boolean;
    /**
     * PROJECTS_REDESIGN.md (flag projects_v2): the redesigned Projects sidebar, with each project's newest recordings
     * (the Library's, on this computer) and the one open.
     */
    projectsV2?: { items: readonly LibraryItem[] | null; currentItem?: string | null; onOpenItem: (id: string) => void } | null;
    /** The projects are being read (the panel shows shapes of rows), or couldn't be (offline). */
    projectsLoading?: boolean;
    projectsError?: string | null;
    onPlace?: (place: Place, again: boolean) => void;
    libraryCount?: number;
    liveDot?: boolean;
    liveDotWords?: string;
    setupAttention?: boolean;
    callRecording?: { on: boolean; toggle: () => void };
    /** Record's menu while recording (REC-01): paused or not, Pause or Resume, Capture screen now (a call or meeting
     * only), Stop and delete. */
    recordingControls?: { paused: boolean; onPause: () => void; screensOn?: boolean; onCapture?: () => void; captureKeys?: string; onDiscard: () => void };
    account?: MenuItem[];
    /** The panel's one status line (UX-05): auto-record, uploads (and why the server holds them), failed ones, Sync now, Retry and Update. */
    upkeep?: NavShellProps["upkeep"];
  };
  /** Today's page for the current tab. */
  children: ReactNode;
};

/** The sidebar's workspace menu: this computer's workspace and role, the others (said, not offered: this computer can't
 * switch), Invite people (owners and admins; with the plan's name when the plan leaves it out) and the browser. */
export type ShellWorkspace = {
  name: string;
  role: string | null;
  others: readonly { key: string; name: string; role: string | null }[];
  /** Invite people: shown to an owner or admin, or locked (it opens the upgrade sheet then). */
  invite?: { locked: string | null; onPick: () => void } | null;
  onManage: () => void;
};

function WorkspaceMenu({ workspace: w }: { workspace: ShellWorkspace }) {
  const items: MenuItem[] = [
    ...w.others.map((o) => ({ label: o.role ? `${o.name} · ${o.role}` : o.name, group: t("Your other workspaces"), disabled: true })),
    ...(w.invite ? [{ label: w.invite.locked ? t("Invite people (:locked)", { locked: w.invite.locked }) : t("Invite people"), icon: Icons.UsersIcon, group: t("This computer works in :name", { name: w.name }), onPick: w.invite.onPick }] : []),
    { label: t("Switch or manage in the browser"), icon: Icons.WebIcon, group: t("This computer works in :name", { name: w.name }), onPick: w.onManage },
  ];
  return (
    <div className="el-shell__workspace">
      <Menu label={w.role ? t("Workspace: :name, :role", { name: w.name, role: w.role }) : t("Workspace: :name", { name: w.name })} items={items}
        button={{ variant: "quiet", icon: Icons.UsersIcon, iconEnd: Icons.ChevronDownIcon, text: w.role ? `${w.name} · ${w.role}` : w.name, title: t("Workspace") }} />
    </div>
  );
}

/** The sidebar's edge: drag it (or the arrow keys, Home and End on it) for 200 to 320 px; a double press for the usual width. */
function ResizeEdge({ width, onWidth }: { width: number; onWidth: (width: number, done: boolean) => void }) {
  // Right to left the sidebar is on the right: dragging left widens it, and so does the left arrow.
  const rtl = () => document.documentElement.dir === "rtl" || getComputedStyle(document.documentElement).direction === "rtl";
  // While dragging, the width is set on the shell directly (no redraw of the app on every move); it is kept once let go.
  // The pointer is captured, so the edge hears the moves and the end even off the window; a cancelled drag puts the
  // width back.
  const start = (e: ReactPointerEvent<HTMLDivElement>) => {
    if (e.button !== 0) return;
    e.preventDefault();
    const edge = e.currentTarget;
    const shell = edge.closest<HTMLElement>(".el-shell");
    const from = e.clientX;
    const sign = rtl() ? -1 : 1;
    let last = width;
    const held = holdSign(lineSign(width, SIDEBAR_MIN, SIDEBAR_MAX, sign), { press: e.nativeEvent, take: edge });
    const show = (w: number) => {
      held.show(lineSign(w, SIDEBAR_MIN, SIDEBAR_MAX, sign));
      shell?.style.setProperty("--el-sidebar-width", `${w}px`);
      edge.setAttribute("aria-valuenow", String(w));
    };
    const move = (m: PointerEvent) => {
      last = clampSidebar(width + sign * (m.clientX - from));
      show(last);
    };
    const end = (keep: boolean) => {
      edge.removeEventListener("pointermove", move);
      edge.removeEventListener("pointerup", up);
      edge.removeEventListener("pointercancel", cancel);
      edge.removeEventListener("lostpointercapture", cancel);
      window.removeEventListener("blur", cancel);
      held.end();
      document.body.classList.remove("resizing-sidebar");
      if (keep) onWidth(last, true);
      else show(width);
    };
    const up = () => end(true);
    const cancel = () => end(false);
    document.body.classList.add("resizing-sidebar");
    edge.addEventListener("pointermove", move);
    edge.addEventListener("pointerup", up);
    edge.addEventListener("pointercancel", cancel);
    // The window left in the middle of it (⌘Tab, Alt+Tab): as a cancel, so nothing of the pull stays.
    edge.addEventListener("lostpointercapture", cancel);
    window.addEventListener("blur", cancel);
  };
  const key = (e: ReactKeyboardEvent) => {
    const step = e.shiftKey ? 40 : 16;
    const wider = rtl() ? "ArrowLeft" : "ArrowRight";
    const narrower = rtl() ? "ArrowRight" : "ArrowLeft";
    if (e.key === narrower) onWidth(clampSidebar(width - step), true);
    else if (e.key === wider) onWidth(clampSidebar(width + step), true);
    else if (e.key === "Home") onWidth(SIDEBAR_MIN, true);
    else if (e.key === "End") onWidth(SIDEBAR_MAX, true);
    else return;
    e.preventDefault();
  };
  return (
    <div className="el-shell__edge" role="separator" data-ptr={lineSign(width, SIDEBAR_MIN, SIDEBAR_MAX, rtl() ? -1 : 1)} aria-orientation="vertical" aria-label={t("Resize the sidebar")} tabIndex={0}
      aria-valuemin={SIDEBAR_MIN} aria-valuemax={SIDEBAR_MAX} aria-valuenow={width} title={t("Drag to resize. Double-click for the usual width.")}
      onPointerDown={start} onDoubleClick={() => onWidth(SIDEBAR_DEFAULT, true)} onKeyDown={key} />
  );
}

/** A project in the sidebar's tree: its folder (`parent_id`, null at the top) and whether it is pinned. */
export type SidebarProject = { id: string; name: string; parent_id?: string | null; pinned?: boolean; archived?: boolean } & Partial<Pick<ClientFolder, "avatar" | "icon" | "color_token">>;

/** Which projects' subfolders are folded in the sidebar, kept on this computer (classic's: a group stays as left). */
export const FOLDS_KEY = "echoledger-v2-sidebar-folds";
function loadFolds(): Set<string> {
  try {
    const saved = JSON.parse(localStorage.getItem(FOLDS_KEY) ?? "[]");
    return new Set(Array.isArray(saved) ? saved.filter((v): v is string => typeof v === "string") : []);
  } catch {
    return new Set();
  }
}
function saveFolds(folds: ReadonlySet<string>) {
  try {
    localStorage.setItem(FOLDS_KEY, JSON.stringify([...folds]));
  } catch {
    // Kept for this session only.
  }
}
/** Sent when a project's folders fold or show, so every tree of them (Pinned, Projects, the drag targets) follows. */
const FOLDS_EVENT = "echoledger:project-folds";
/** One store of folds for every tree: a change starts from what is saved, never from one tree's own copy. */
function useFolds(): [ReadonlySet<string>, (id: string) => void] {
  const [folds, setFolds] = useState<Set<string>>(loadFolds);
  useEffect(() => {
    const follow = (e: Event) => setFolds(new Set((e as CustomEvent<string[]>).detail));
    window.addEventListener(FOLDS_EVENT, follow);
    return () => window.removeEventListener(FOLDS_EVENT, follow);
  }, []);
  const fold = (id: string) => {
    const saved = loadFolds();
    // What is saved (another tree's change included), or this tree's own when nothing can be read.
    const next = new Set(saved.size || folds.size === 0 ? saved : folds);
    if (next.has(id)) next.delete(id);
    else next.add(id);
    saveFolds(next);
    window.dispatchEvent(new CustomEvent(FOLDS_EVENT, { detail: [...next] }));
  };
  return [folds, fold];
}

/**
 * The projects as a tree: pinned first, then by name (or the list's own order at its top level), each project's
 * subfolders under it (foldable, remembered).
 */
function ProjectTreeNav({ projects, current, onOpen, menus = true, label, order }: {
  projects: readonly SidebarProject[]; current: string | null; onOpen: (id: string) => void;
  /** Each project's menu (right-click, Shift+F10, the menu key); off where the tree only takes dropped recordings. */
  menus?: boolean;
  /** The list's name (the Projects panel has Pinned, Projects and Archived). */
  label?: string;
  /** The top level's order (the Projects panel's sort); folders are pinned first, then by name. */
  order?: (a: SidebarProject, b: SidebarProject) => number;
}) {
  const [folds, fold] = useFolds();
  const menu = useProjectMenu();
  const ids = new Set(projects.map((p) => p.id));
  const children = (parent: string | null) => projects
    .filter((p) => (p.parent_id && ids.has(p.parent_id) ? p.parent_id : null) === parent)
    .sort(parent === null && order ? order : (a, b) => Number(!!b.pinned) - Number(!!a.pinned) || a.name.localeCompare(b.name));
  const branch = (parent: string | null, depth: number): ReactNode => {
    const rows = children(parent);
    if (!rows.length) return null;
    return (
      <ul className="el-nav-sub el-nav-tree" aria-label={parent === null ? label ?? placeText("name") : undefined}>
        {rows.map((p) => {
          const kids = children(p.id).length > 0;
          const open = kids && !folds.has(p.id);
          return (
            <li key={p.id} className="el-nav-tree__item" style={{ ["--el-tree-depth" as string]: String(depth) }}>
              <div className="el-nav-tree__row" {...{ [DROP_ATTRIBUTE]: p.id }}>
                {kids ? (
                  <button type="button" className="el-nav-tree__fold" aria-expanded={open} aria-label={open ? t("Fold :name's folders", { name: p.name }) : t("Show :name's folders", { name: p.name })} onClick={() => fold(p.id)}>
                    <Icon icon={open ? Icons.ChevronDownIcon : Icons.ChevronEndIcon} directional />
                  </button>
                ) : <span className="el-nav-tree__fold" aria-hidden="true" />}
                <button type="button" className="el-nav-item el-nav-item--sub el-nav-tree__name" aria-current={current === p.id ? "page" : undefined}
                  onClick={() => onOpen(p.id)}
                  onContextMenu={menus ? (e) => { e.preventDefault(); menu.openAt(p, { x: e.clientX, y: e.clientY }); } : undefined}
                  onKeyDown={menus ? (e) => {
                    if (e.key !== "ContextMenu" && !(e.key === "F10" && e.shiftKey)) return;
                    e.preventDefault();
                    menu.openAt(p, keyboardPoint(e.currentTarget));
                  } : undefined}><bdi>{p.name}</bdi></button>
              </div>
              {open && branch(p.id, depth + 1)}
            </li>
          );
        })}
      </ul>
    );
  };
  return <>{branch(null, 0)}{menu.view}</>;
}

/** A place of the Library in the sidebar: its key, words and count; `drop` takes dropped recordings (the Inbox). */
export type SidebarPlace = { key: string; label: string; count: number; drop?: boolean };

/**
 * The shell: with the Library's sections (`library`), the three levels of PLAN_NAV_3_LEVELS (rail · panel · page,
 * NavShell); without, the sidebar of PLAN_V2_PARITY 2.
 */
export function Shell(props: ShellProps) {
  return props.library ? <ShellNav {...props} /> : <ShellSidebar {...props} />;
}

/**
 * The shell's own page (Live, Ask, Coach), which stands in front of the app's page. Anything that opens a page of the app
 * (a notice, the palette, a link, a source under an answer) leaves it, also when that page is the one behind it already.
 * Worked out while rendering, not in an effect: a page that suspends and shows again re-runs effects, which would close Live.
 */
function useOwnPage<P extends "live" | "coach" | "ask">(tab: MainTab, opened = 0) {
  const [own, setOwn] = useState<P | null>(null);
  const [last, setLast] = useState({ tab, opened });
  if (tab !== last.tab || opened !== last.opened) {
    setLast({ tab, opened });
    setOwn(null);
  }
  return [own, setOwn] as const;
}

/** The three levels: Live and Ask are the shell's own pages, as in the sidebar; the rest are MainApp's tabs. */
function ShellNav({ tab, opened, onGo, status, me, live, ask, coach, notices, banners, activity, activityTone, recording, onRecord, onSetup, onRecordOffered, onVoiceNote, onUpload, onNewProject, onSearch,
  searchKeys, onHelp, projectTree, projectId = null, onProject, library, footStart, nav, children }: ShellProps) {
  const [own, setOwn] = useOwnPage<"live" | "coach" | "ask">(tab, opened);
  // The redesigned Projects sidebar (projects_v2): its search box, opened from the panel's head, and its rows' menu.
  const [projectSearch, setProjectSearch] = useState(false);
  const projectMenu = useProjectMenu();
  const place: Place | null = own ?? (tab === "record" ? null : moduleOf(tab) as Place);
  const onPlace = (p: Place, again: boolean) => {
    if (p === "live" || p === "ask" || p === "coach") {
      setOwn(p);
      nav?.onPlace?.(p, again);
      return;
    }
    setOwn(null);
    if (nav?.onPlace) nav.onPlace(p, again);
    else onGo(MODULE_TAB[p]);
  };
  // A place asked for from elsewhere (the search's Ask): shown as if chosen in the rail.
  const placeAsked = nav?.placeRequest?.seq;
  const onPlaceRef = useRef(onPlace);
  onPlaceRef.current = onPlace;
  useEffect(() => {
    if (placeAsked === undefined || !nav?.placeRequest) return;
    onPlaceRef.current(nav.placeRequest.place, false);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [placeAsked]);
  // Coach gone while open (Live Assist turned off, a viewer now): back to Live, where it came from.
  const coachGone = own === "coach" && !coach;
  useEffect(() => {
    if (coachGone) onPlaceRef.current("live", false);
  }, [coachGone]);
  // While recordings are dragged (lib/dragMove.ts), the Library's panel lists where they can go: No project (out of
  // their project) and every project. Hidden otherwise; Move to project… is the way for the keyboard.
  const drops = (
    <div className="el-panel-drops" aria-hidden="true">
      <p className="el-caption el-secondary el-panel-drops__title">{t("Drop on a project")}</p>
      <NoProjectDrop />
      {onProject && projectTree && projectTree.length > 0 && <ProjectTreeNav projects={projectTree} current={null} onOpen={() => undefined} menus={false} />}
    </div>
  );
  // The projects' sort and Recent are this account's (kept.ts).
  useEffect(() => setProjectsAccount(nav?.layoutFor), [nav?.layoutFor]);
  // UX-09: no Projects panel while there is no project (the page has one empty state saying how to start).
  // PROJECTS_REDESIGN.md (projects_v2): the redesigned sidebar, its search and New project in the panel's head.
  const v2 = nav?.projectsV2;
  const projectsPanel = onProject && !nav?.noProjects && (v2 ? (
    <>
      <ProjectsSidebar projects={projectTree ?? []} items={v2.items} current={tab === "projects" ? projectId : null} currentItem={v2.currentItem ?? null}
        allCurrent={tab === "projects" && !projectId} onAll={() => { setOwn(null); onGo("projects"); }} onOpen={(id) => { setOwn(null); onProject(id); }}
        onOpenItem={(id) => { setOwn(null); v2.onOpenItem(id); }} onMenu={(p, at) => projectMenu.openAt(p, at)}
        searching={projectSearch} onSearchDone={() => setProjectSearch(false)} loading={!!nav?.projectsLoading} error={nav?.projectsError ?? null} />
      {projectMenu.view}
    </>
  ) : (
    <ProjectsPanel projects={projectTree ?? []} current={tab === "projects" ? projectId : null} allCurrent={tab === "projects" && !projectId}
      onAll={() => { setOwn(null); onGo("projects"); }} onOpen={(id) => { setOwn(null); onProject(id); }} onNew={onNewProject}
      loading={!!nav?.projectsLoading} error={nav?.projectsError ?? null}
      tree={(list, current, open, how) => <ProjectTreeNav projects={list} current={current} onOpen={open} label={how.label} order={how.order} />} />
  ));
  const projectsHead = v2 && projectsPanel ? (
    <>
      <Button size="sm" variant="quiet" icon={Icons.SearchIcon} aria-label={t("Find a project")} title={t("Find a project")} aria-pressed={projectSearch}
        onClick={() => setProjectSearch((s) => !s)} />
      {onNewProject && <Button size="sm" variant="quiet" icon={Icons.PlusIcon} aria-label={t("New project")} title={t("New project")} data-chooses="true" onClick={onNewProject} />}
    </>
  ) : undefined;
  return (
    <NavShell place={place} onPlace={onPlace} onHome={() => { setOwn(null); onGo("record"); }} status={status} coach={!!coach} panelFlyout={nav?.panelFlyout} sidebarCustom={nav?.sidebarCustom} layoutFor={nav?.layoutFor} titleEnd={nav?.titleEnd} titleStart={nav?.titleStart}
      panels={{ library: library && <>{library}{drops}</>, projects: projectsPanel || undefined, ...nav?.panels }} feet={{ library: footStart, ...nav?.feet }}
      panelActions={projectsHead ? { projects: projectsHead } : undefined}
      libraryCount={nav?.libraryCount} activityCount={activity} activityTone={activityTone} liveDot={nav?.liveDot ?? !!recording} liveDotWords={nav?.liveDotWords ?? (recording ? t("shell_context.live_recording") : undefined)}
      setupAttention={nav?.setupAttention ?? status.kind === "setup"} onSetupHealth={onSetup ?? (() => onGo("settings"))} onHelp={onHelp}
      recording={recording} onRecord={onRecord} onUpload={onUpload} onVoiceNote={onVoiceNote} callRecording={nav?.callRecording}
      paused={nav?.recordingControls?.paused} onPause={nav?.recordingControls?.onPause} screensOn={nav?.recordingControls?.screensOn} onCapture={nav?.recordingControls?.onCapture} captureKeys={nav?.recordingControls?.captureKeys} onDiscard={nav?.recordingControls?.onDiscard}
      onSearch={onSearch} searchKeys={searchKeys} me={me} account={nav?.account} upkeep={nav?.upkeep} onRecordOffered={onRecordOffered} notices={notices} banners={banners}>
      {own === "live" && live ? <section className="content page-live">{live}</section>
        : own === "coach" ? (coach ? <section className="content page-coach">{coach}</section> : live ? <section className="content page-live">{live}</section> : children)
        : own === "ask" && ask ? <section className="content page-ask">{ask}</section>
          : own ? <EmptyState icon={own === "live" ? Icons.RecordIcon : Icons.AskIcon} title={own === "live" ? t("Live is on its way") : t("Ask is on its way")}
            body={t("Its place is here soon.")} /> : children}
    </NavShell>
  );
}

function ShellSidebar({ tab, opened, onGo, status, me, live, ask, notices, banners, activity, recording, onRecord, onSetup, onRecordOffered, onVoiceNote, onUpload, onNewProject, onRequestLink, onSearch, searchKeys, onHelp, onAdmin, places, projectTree, pinnedProjects = [], projectId = null, onProject, shared, rail, onRail, width, onWidth, uploading, uploadsWait = false, workspace, library, footStart, meEnd, libraryAttention, children }: ShellProps) {
  // One press records or stops: while that is under way (the core answering, then the status saying so) more presses
  // and held-down keys do nothing, so a double click never starts and stops at once.
  const [pressing, setPressing] = useState<{ from: boolean } | null>(null);
  if (pressing && !!recording !== pressing.from) setPressing(null);
  useEffect(() => {
    if (!pressing) return;
    const fallback = window.setTimeout(() => setPressing(null), PRESS_HOLD_MS);
    return () => window.clearTimeout(fallback);
  }, [pressing]);
  const pressRecord = () => {
    if (!onRecord) return go("record");
    if (pressing) return;
    setPressing({ from: !!recording });
    void Promise.resolve(onRecord()).catch(() => setPressing(null));
  };
  const stops = !!onRecord && !!recording;
  // Cmd/Ctrl+F opens search, as Cmd/Ctrl+K does (MainApp). An open recording or shared transcript keeps it for Find in
  // this transcript: they listen on the document, so they have answered (and prevented it) before this, on the window.
  const searchRef = useRef(onSearch);
  searchRef.current = onSearch;
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (!(e.ctrlKey || e.metaKey) || e.altKey || e.shiftKey || e.key.toLowerCase() !== "f") return;
      if (e.defaultPrevented || !searchRef.current || typing(e.target)) return;
      e.preventDefault();
      // Nothing opens behind a question, a dialog or a sheet.
      if (isConfirmOpen() || document.querySelector('[role="alertdialog"], [aria-modal="true"]')) return;
      searchRef.current();
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, []);
  const hint = searchHint(searchKeys);
  // The sidebar's own key, "[", a value of its line (left to right in every language).
  const railTitle = rail ? t("Expand the sidebar (:keys)", { keys: "[" }) : t("Collapse the sidebar (:keys)", { keys: "[" });
  const search = onSearch && <Button size="sm" variant="quiet" icon={Icons.SearchIcon} aria-label={t("Search")} title={hint.title} aria-keyshortcuts={hint.keys} onClick={() => onSearch()} />;
  // Live and Ask live in the shell only until their modules are built.
  const [own, setOwn] = useOwnPage<"live" | "ask">(tab, opened);
  // With the Library's sections, a short window keeps more of the middle: the foot's rows pack tighter (Activity and
  // Settings beside the tools as icons; the workspace and the avatar on one row), and the middle's edges fade where
  // there is more to scroll to.
  const [short, setShort] = useState(() => typeof window !== "undefined" && window.innerHeight < SHORT_BELOW);
  useEffect(() => {
    const follow = () => setShort(window.innerHeight < SHORT_BELOW);
    window.addEventListener("resize", follow);
    return () => window.removeEventListener("resize", follow);
  }, []);
  const middle = useRef<HTMLDivElement>(null);
  const edges = useScrollEdges(middle, !!library);
  const current: Module = own ?? moduleOf(tab);
  const go = (m: Module) => {
    if (m === "live" || m === "ask") {
      setOwn(m);
      return;
    }
    setOwn(null);
    onGo(MODULE_TAB[m]);
  };
  const item = (m: Module, label: string, icon: Parameters<typeof NavItem>[0]["icon"], count?: number) => (
    <NavItem key={m} icon={icon} label={label} current={current === m} onClick={() => go(m)} count={count} />
  );
  // PROJECTS folds (kept on this computer), with the Library's sections.
  const [projectsFolded, setProjectsFolded] = useState(() => {
    try {
      return localStorage.getItem("echoledger-sidebar-projects-folded") === "1";
    } catch {
      return false;
    }
  });
  const foldProjects = () => setProjectsFolded((f) => {
    try {
      localStorage.setItem("echoledger-sidebar-projects-folded", f ? "0" : "1");
    } catch {
      // Folded for this session only.
    }
    return !f;
  });
  return (
    <div className={`el-root el-shell${library ? " el-shell--library" : ""}${library && short && !rail ? " el-shell--short" : ""}`} data-shell="v2" style={width !== undefined && !rail ? { ["--el-sidebar-width" as string]: `${width}px` } : undefined}>
      {/* The name, and Search at its end (the start in RTL); in the rail Search stays at the top, the name goes. */}
      <Sidebar label={t("Main")} nav="main" brand={<>{BRAND}</>} brandEnd={search} rail={rail}
        footer={
          <div className="el-shell__foot">
            {footStart && <div className="el-shell__foot-start">{footStart}</div>}
            {/* Activity, Settings and the tools: one row of icons in a short window (el-shell--short). */}
            <div className="el-shell__actions">
            {item("activity", t("Activity"), Icons.BellIcon, activity ? activity : undefined)}
            {item("settings", t("Settings"), Icons.SettingsIcon)}
            {library ? (
              // With the Library's sections the foot stays on screen: its least-used buttons share one row, as icons.
              <div className="el-shell__tools">
                {onHelp && <Button size="sm" variant="quiet" icon={Icons.HelpIcon} aria-label={t("Help & shortcuts")} title={t("Help & shortcuts")} onClick={onHelp} />}
                {onAdmin && <Button size="sm" variant="quiet" icon={Icons.LinkIcon} aria-label={t("Admin panel")} title={t("Admin panel")} onClick={onAdmin} />}
                {onRail && <Button size="sm" variant="quiet" icon={Icons.SidebarIcon} aria-label={rail ? t("Expand sidebar") : t("Collapse sidebar")} aria-expanded={!rail}
                  aria-keyshortcuts="[" title={railTitle} onClick={onRail} />}
              </div>
            ) : (
              <>
                {onHelp && <NavItem icon={Icons.HelpIcon} label={t("Help & shortcuts")} onClick={onHelp} />}
                {onAdmin && <NavItem icon={Icons.LinkIcon} label={t("Admin panel")} onClick={onAdmin} />}
                {onRail && (
                  <button type="button" className="el-nav-item" aria-expanded={!rail} aria-keyshortcuts="[" title={railTitle} onClick={onRail}>
                    <Icon icon={Icons.SidebarIcon} size="md" />
                    <span className="el-nav-item__label">{rail ? t("Expand sidebar") : t("Collapse sidebar")}</span>
                  </button>
                )}
              </>
            )}
            </div>
            {/* The workspace and who is signed in: one row in a short window. */}
            <div className="el-shell__who">
            {workspace && <WorkspaceMenu workspace={workspace} />}
            {me && (
              <button type="button" className="el-shell__me" onClick={() => go("settings")} title={me.email} aria-describedby="el-shell-me-hint">
                <Avatar initials={initials(me.name, me.email)} size="sm" />
                <span className="el-shell__me-text">
                  <span className="el-shell__me-name">{me.name}</span>
                  {me.plan && <Badge>{me.plan}</Badge>}
                </span>
                <span className="el-visually-hidden" id="el-shell-me-hint">{t("Opens Settings")}</span>
              </button>
            )}
            {meEnd}
            </div>
            {uploading && (
              <p className={`el-shell__uploads el-caption el-secondary${uploadsWait ? " el-shell__uploads--wait" : ""}`} aria-live="polite" data-testid="sidebar-uploads">
                {!uploadsWait && <span className="el-spinner" aria-hidden="true" />}<span dir="auto">{uploading}</span>
              </p>
            )}
            <div className="el-shell__status el-caption">
              {status.kind === "recording" ? (
                // The recording chip: what is recorded, paused or not, and for how long; a press opens Home.
                <button type="button" className="el-shell__status-fix" onClick={() => go("record")} aria-describedby="el-shell-chip-hint">
                  {/* Only Recording / Paused and what is said aloud when it changes; the time ticks outside the live region. */}
                  <Status kind={status.kind} live>{status.text}</Status>
                  {/* The " · " follows the line's direction; only the time reads left to right (Urdu: it sits on its right). */}
                  {status.time && <span className="el-shell__time">{" · "}<span className="el-num" dir="ltr"><RecordedTime given={status.time} /></span></span>}
                  <span className="el-visually-hidden" id="el-shell-chip-hint">{t("Opens Home")}</span>
                </button>
              ) : status.kind === "setup" && onSetup ? (
                <button type="button" className="el-shell__status-fix" onClick={onSetup} aria-describedby="el-shell-setup-hint">
                  <Status kind={status.kind} live>{status.text}</Status>
                  <span className="el-visually-hidden" id="el-shell-setup-hint">{t("Opens Setup & health")}</span>
                </button>
              ) : status.kind === "offered" && onRecordOffered ? (
                <button type="button" className="el-shell__status-fix" onClick={() => void onRecordOffered()}>
                  <Status kind={status.kind} live>{status.text}</Status>
                </button>
              ) : <Status kind={status.kind} live>{status.text}</Status>}
            </div>
          </div>
        }>
        {/* ● Record: one press records (or stops); its menu has a voice note and Home (calls ready, Live Assist), the
            sheet the phone opens on a long press. Its words are the window's language (D-253). */}
        <div className="el-shell__record" role="group" aria-label={t("Record")} aria-current={current === "record" ? "page" : undefined}>
          <Button variant={stops ? "danger" : "primary"} icon={stops ? Icons.StopIcon : Icons.RecordIcon} aria-disabled={pressing ? true : undefined}
            onKeyDown={(e) => { if (e.repeat) e.preventDefault(); }} onClick={pressRecord}>{stops ? t("Stop recording") : t("Record")}</Button>
          <Menu label={t("More ways to record")} button={{ variant: stops ? "danger" : "primary", icon: Icons.ChevronDownIcon }} items={[
            ...(onRecord ? [{ label: stops ? t("Stop recording") : t("Record now"), icon: stops ? Icons.StopIcon : Icons.RecordIcon, onPick: pressRecord }] : []),
            // Import: files can also be dropped anywhere on the window.
            ...(onUpload ? [{ label: t("Import audio files…"), icon: Icons.ShareIcon, onPick: onUpload }] : []),
            ...(onVoiceNote ? [{ label: t("Voice note"), icon: Icons.VoiceNoteIcon, onPick: onVoiceNote }] : []),
            ...(onNewProject ? [{ label: t("New project…"), icon: Icons.FolderIcon, group: t("Make"), onPick: onNewProject }] : []),
            ...(onRequestLink ? [{ label: t("Request link…"), icon: Icons.LinkIcon, group: t("Make"), onPick: onRequestLink }] : []),
            { label: t("Home"), icon: Icons.HomeIcon, onPick: () => go("record") },
          ]} />
        </div>
        {/* With the Library's sections (PLAN_LIBRARY_FILTERS), Live and Ask stay at the top with Record, the foot stays put, and
            only the middle scrolls: LIBRARY, MY VIEWS, LABELS and PROJECTS. */}
        {library && item("live", placeName("live"), newNames() ? Icons.ToolsIcon : Icons.WaveIcon)}
        {library && item("ask", t("Ask"), Icons.AskIcon)}
        <div ref={middle} className={library ? "el-sidebar__middle" : "el-sidebar__flow"}
          data-more-above={library && edges.above ? "" : undefined} data-more-below={library && edges.below ? "" : undefined}>
        {library ? (
          <>
            <div className="el-shell__rail-only">
              <NavItem icon={Icons.LibraryIcon} label={t("Library")} current={current === "library"} onClick={() => go("library")} count={libraryAttention ? 1 : undefined} />
            </div>
            <div className="el-shell__full-only" onClickCapture={() => setOwn(null)}>{library}</div>
          </>
        ) : item("library", t("Library"), Icons.LibraryIcon)}
        {!library && places && places.places.length > 0 && (
          <ul className="el-nav-sub" aria-label={t("Library places")}>
            {places.places.map((p) => (
              <li key={p.key} {...(p.drop ? { [DROP_ATTRIBUTE]: "" } : {})}>
                <button type="button" className="el-nav-item el-nav-item--sub el-nav-item--place" aria-label={spokenParts([p.label, String(p.count)])}
                  aria-current={current === "library" && places.current === p.key ? "page" : undefined}
                  onClick={() => { setOwn(null); places.open(p.key); }}>
                  <span className="el-nav-item__label" dir="auto">{p.label}</span>
                  {" "}<span className="el-nav-item__count el-caption el-num">{p.count}</span>
                </button>
              </li>
            ))}
          </ul>
        )}
        {!library && shared && shared.tabs.length > 0 && (
          <ul className="el-nav-sub" aria-label={t("Shared")}>
            {shared.tabs.map(([tab, label]) => (
              <li key={tab}><button type="button" className="el-nav-item el-nav-item--sub" aria-current={shared.current === tab ? "page" : undefined}
                onClick={() => { setOwn(null); shared.open(tab); }}>{label === "With me" ? t("Shared with me") : t(label)}</button></li>
            ))}
          </ul>
        )}
        {library ? (
          <>
            <div className="el-shell__rail-only">{item("projects", placeText("name"), Icons.FolderIcon)}</div>
            <div className="el-nav-section__head el-shell__full-only">
              <button type="button" className="el-nav-section__fold" aria-expanded={!projectsFolded} aria-label={projectsFolded ? t("Show projects") : t("Fold projects")}
                onClick={foldProjects}><Icon icon={projectsFolded ? Icons.ChevronEndIcon : Icons.ChevronDownIcon} directional /></button>
              <button type="button" className="el-nav-section__link el-caption" aria-current={current === "projects" && !projectId ? "page" : undefined}
                onClick={() => go("projects")}>{placeText("name")}</button>
              {onNewProject && <Button size="sm" variant="quiet" icon={Icons.PlusIcon} aria-label={t("New project")} title={t("New project")} onClick={onNewProject} />}
            </div>
          </>
        ) : item("projects", placeText("name"), Icons.FolderIcon)}
        {/* While recordings are dragged (lib/dragMove.ts): the Inbox takes them out of their project. Pinned projects
            below take them too. Hidden otherwise; Move to project… is the way for the keyboard. */}
        {!places?.places.some((p) => p.drop) && <div className="el-nav-drop" aria-hidden="true" {...{ [DROP_ATTRIBUTE]: "" }}>
          <Icon icon={Icons.InboxIcon} /><span>{t("No project")}</span>
        </div>}
        {onProject && projectTree && projectTree.length > 0 && !(library && projectsFolded) && (
          <ProjectTreeNav projects={projectTree} current={current === "projects" ? projectId : null} onOpen={(id) => { setOwn(null); onProject(id); }} />
        )}
        {onProject && !projectTree && pinnedProjects.length > 0 && (
          <ul className="el-nav-sub" aria-label={t("Pinned projects")}>
            {pinnedProjects.map((p) => (
              <li key={p.id} {...{ [DROP_ATTRIBUTE]: p.id }}><button type="button" className="el-nav-item el-nav-item--sub" dir="auto" aria-current={current === "projects" && projectId === p.id ? "page" : undefined}
                onClick={() => { setOwn(null); onProject(p.id); }}>{p.name}</button></li>
            ))}
          </ul>
        )}
        </div>
        {!library && item("live", placeName("live"), newNames() ? Icons.ToolsIcon : Icons.WaveIcon)}
        {!library && item("ask", t("Ask"), Icons.AskIcon)}
      </Sidebar>
      {width !== undefined && onWidth && !rail && <ResizeEdge width={width} onWidth={onWidth} />}
      <main className="el-shell__main" aria-label={own === "live" ? placeName("live") : own === "ask" ? t("Ask") : undefined}>
        {notices}
        {banners}
        {own === "live" && live ? (
          <section className="content page-live">{live}</section>
        ) : own === "live" ? (
          <EmptyState icon={Icons.RecordIcon} title={t("Live is on its way")}
            body={t("Live Assist, Live Translate and Dictation will have their place here. Until then, start them from Home or the tray.")}
            action={<Button onClick={() => go("record")}>{t("Open Home")}</Button>} />
        ) : own === "ask" && ask ? (
          <section className="content page-ask">{ask}</section>
        ) : own === "ask" ? (
          <EmptyState icon={Icons.AskIcon} title={t("Ask is on its way")}
            body={t("Questions across all your recordings will have their place here. Until then, ask inside a project, on its Notes tab.")}
            action={<Button onClick={() => { setOwn(null); onGo("projects"); }}>{placeText("open")}</Button>} />
        ) : children}
      </main>
    </div>
  );
}
