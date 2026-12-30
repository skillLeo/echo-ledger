// The Projects sidebar of the redesign (flag projects_v2, PROJECTS_REDESIGN.md 1), as a chat app's: All projects first,
// then Pinned, Projects (with its sort) and Archived (folded). Each project row is its mark, its name and a chevron
// that shows its 5 newest recordings (its folders above them) with "View all"; which ones are open is kept on this
// computer. A row's menu is the project's (projectItems): its chevron on hover or focus, a right-click, Shift+F10 or the
// menu key. ↑ ↓ (Home, End) go through every row, → opens a project or goes into it, ← folds it or goes back to it
// (mirrored right to left). A recording dragged onto a project moves there (lib/dragMove.ts), as on today's panel.
import { useMemo, useRef, useState, type KeyboardEvent, type ReactNode } from "react";
import type { LibraryItem } from "../../lib/ipc";
import { DROP_ATTRIBUTE } from "../../lib/dragMove";
import { dateLocale } from "../../i18n/locale.ts";
import { whenParts } from "../../lib/format";
import { recordingName } from "../../lib/library";
import { placeText } from "../../lib/placeNames";
import { t, tc } from "../../i18n";
import { Icon, Icons, Loading, SearchField, Skeleton } from "../components";
import { Menu, menuPointFor } from "../components/Menu";
import { PROJECT_SORTS, projectOrder, useProjectSort } from "../shell/projectSort";
import { SourceAvatar } from "../library/SourceAvatar";
import { ProjectIcon } from "./ProjectIcon";
import type { ProjectLooks } from "./looks";

/** A project in the sidebar: the panel's (its folder, pinned, archived) with its looks. */
export type SidebarProjectV2 = ProjectLooks & { id: string; parent_id?: string | null; pinned?: boolean; archived?: boolean };

/** How many of a project's newest recordings an open row shows. */
export const NEWEST = 5;
/** The projects whose rows are open, kept on this computer. */
export const OPEN_KEY = "echoledger-v2-projects-open";

function loadOpen(): Set<string> {
  try {
    const saved = JSON.parse(localStorage.getItem(OPEN_KEY) ?? "[]");
    return new Set(Array.isArray(saved) ? saved.filter((v): v is string => typeof v === "string") : []);
  } catch {
    return new Set();
  }
}

/** A project's recordings directly in it, the newest first: the first `n`, and how many there are. */
export function newestIn(items: readonly LibraryItem[], projectId: string, n = NEWEST): { shown: LibraryItem[]; total: number } {
  const own = items.filter((i) => !i.deleted && i.client?.id === projectId).sort((a, b) => (b.started_at ?? "").localeCompare(a.started_at ?? ""));
  return { shown: own.slice(0, n), total: own.length };
}

/** A short time for a row: the time today ("5:00 PM"), the day this week ("Tue"), else the date ("20 Dec"). */
export function shortWhen(iso: string | null | undefined, now: Date = new Date()): string {
  const parts = whenParts(iso, now);
  if (!parts || !iso) return "";
  if (parts.today) return parts.time;
  const at = new Date(iso);
  const days = (new Date(now.toDateString()).getTime() - new Date(at.toDateString()).getTime()) / 86_400_000;
  if (days > 0 && days < 7) return at.toLocaleDateString(dateLocale(), { weekday: "short" });
  return at.toLocaleDateString(dateLocale(), { day: "numeric", month: "short" }).replace("Sept", "Sep");
}

const FOCUSABLE = ".el-pv2-all, .el-pv2-row__main, .el-pv2-rec__hit";

export function ProjectsSidebar({ projects, items, current, currentItem = null, allCurrent, onAll, onOpen, onOpenItem, onMenu, searching = false, onSearchDone,
  loading = false, error = null }: {
  projects: readonly SidebarProjectV2[];
  /** The Library's recordings on this computer (each project's newest); null while they are read. */
  items: readonly LibraryItem[] | null;
  current: string | null;
  /** The recording open in the page, marked in its project's row. */
  currentItem?: string | null;
  allCurrent: boolean;
  onAll: () => void;
  onOpen: (id: string) => void;
  onOpenItem: (id: string) => void;
  /** The project's menu at a point (a right-click's, or under the row's chevron). */
  onMenu?: (project: SidebarProjectV2, at: { x: number; y: number }) => void;
  /** The search box is shown (the panel head's search button). */
  searching?: boolean;
  onSearchDone?: () => void;
  loading?: boolean;
  error?: string | null;
}) {
  const [find, setFind] = useState("");
  const [open, setOpen] = useState<ReadonlySet<string>>(loadOpen);
  const [archivedOpen, setArchivedOpen] = useState(false);
  const [sort, setSort] = useProjectSort();
  const order = useMemo(() => projectOrder(sort), [sort, current]);
  const box = useRef<HTMLDivElement>(null);
  const list = items ?? [];
  const ids = new Set(projects.map((p) => p.id));
  // A pinned folder is under Pinned only, never in its project as well.
  const childrenOf = (id: string) => projects.filter((p) => p.parent_id === id && !p.pinned && !p.archived).sort((a, b) => a.name.localeCompare(b.name));
  const live = projects.filter((p) => !p.archived);
  const top = live.filter((p) => !p.parent_id || !ids.has(p.parent_id));
  const pinned = live.filter((p) => p.pinned).sort(order);
  const rest = top.filter((p) => !p.pinned).sort(order);
  const archived = projects.filter((p) => p.archived && (!p.parent_id || !projects.some((a) => a.archived && a.id === p.parent_id))).sort(order);
  const q = find.trim().toLowerCase();
  const matches = q ? projects.filter((p) => p.name.toLowerCase().includes(q)).sort(order) : [];
  const sortLabel = t(PROJECT_SORTS.find((s) => s.value === sort)!.label);

  const toggle = (id: string) => setOpen((now) => {
    const next = new Set(now);
    if (!next.delete(id)) next.add(id);
    try {
      localStorage.setItem(OPEN_KEY, JSON.stringify([...next]));
    } catch {
      // Not kept: it opens as it was left only this time.
    }
    return next;
  });

  const row = (p: SidebarProjectV2, depth: number, nested: boolean): ReactNode => {
    const folders = nested ? childrenOf(p.id) : [];
    const { shown, total } = newestIn(list, p.id);
    const can = folders.length > 0 || total > 0;
    const isOpen = can && open.has(p.id);
    const here = current === p.id;
    return (
      <li key={p.id} className="el-pv2-item" style={{ ["--el-tree-depth" as string]: String(depth) }}>
        <div className={`el-pv2-row${here ? " el-pv2-row--current" : ""}`} {...{ [DROP_ATTRIBUTE]: p.id }}>
          {can ? (
            <button type="button" className="el-pv2-row__fold" aria-expanded={isOpen} tabIndex={-1}
              aria-label={isOpen ? t("Hide :name's recordings", { name: p.name }) : t("Show :name's recordings", { name: p.name })} onClick={() => toggle(p.id)}>
              <Icon icon={Icons.ChevronEndIcon} directional />
            </button>
          ) : <span className="el-pv2-row__fold-room" aria-hidden="true" />}
          <button type="button" className="el-pv2-row__main" aria-current={here ? "page" : undefined} data-project={p.id}
            onClick={() => onOpen(p.id)}
            onContextMenu={(e) => {
              if (!onMenu) return;
              e.preventDefault();
              onMenu(p, { x: e.clientX, y: e.clientY });
            }}>
            <ProjectIcon project={p} />
            <span className="el-pv2-row__name" dir="auto">{p.name}</span>
          </button>
          {onMenu && (
            <button type="button" className="el-pv2-row__more" aria-label={t("More for :name", { name: p.name })} title={t("More for :name", { name: p.name })} tabIndex={-1} aria-haspopup="menu"
              onClick={(e) => onMenu(p, menuPointFor(e.currentTarget))}>
              <Icon icon={Icons.ChevronDownIcon} />
            </button>
          )}
        </div>
        {isOpen && (
          <ul className="el-pv2-sub" aria-label={t(":name's recordings", { name: p.name })}>
            {folders.map((f) => row(f, depth + 1, true))}
            {shown.map((item) => (
              <li key={item.id} className="el-pv2-rec" style={{ ["--el-tree-depth" as string]: String(depth + 1) }}>
                <button type="button" className="el-pv2-rec__hit" aria-current={currentItem === item.id ? "page" : undefined} data-recording={item.id}
                  onClick={() => onOpenItem(item.id)}>
                  <SourceAvatar item={item} size="sm" />
                  <span className="el-pv2-rec__title" dir="auto">{recordingName(item.title)}</span>
                  <span className="el-pv2-rec__when el-caption"><bdi>{shortWhen(item.started_at)}</bdi></span>
                </button>
              </li>
            ))}
            {total > shown.length && (
              <li className="el-pv2-rec el-pv2-rec--all" style={{ ["--el-tree-depth" as string]: String(depth + 1) }}>
                <button type="button" className="el-pv2-rec__hit el-pv2-rec__all" onClick={() => onOpen(p.id)}>{tc("View all :count", total)}</button>
              </li>
            )}
          </ul>
        )}
      </li>
    );
  };
  const section = (title: string, rows: readonly SidebarProjectV2[], end?: ReactNode) => (
    <section className="el-pv2-section" aria-label={title}>
      <div className="el-pv2-section__head">
        <h3 className="el-pv2-section__title el-caption">{title}</h3>
        {end}
      </div>
      <ul className="el-pv2-list" aria-label={title}>{rows.map((p) => row(p, 0, true))}</ul>
    </section>
  );

  // ↑ ↓ Home End through every row; → opens a project or goes into it, ← folds it or goes back to its project; the
  // menu from the keyboard (Shift+F10, the menu key). Mirrored right to left.
  const keys = (e: KeyboardEvent<HTMLDivElement>) => {
    const target = e.target as HTMLElement;
    if (!target.matches?.(FOCUSABLE)) return;
    const rows = [...e.currentTarget.querySelectorAll<HTMLElement>(FOCUSABLE)];
    const at = rows.indexOf(target);
    const go = (i: number) => {
      e.preventDefault();
      rows[Math.max(0, Math.min(rows.length - 1, i))]?.focus();
    };
    if (e.key === "ArrowDown") return go(at + 1);
    if (e.key === "ArrowUp") return go(at - 1);
    if (e.key === "Home") return go(0);
    if (e.key === "End") return go(rows.length - 1);
    const project = target.closest(".el-pv2-item");
    const projectId = target.dataset.project ?? project?.querySelector<HTMLElement>(".el-pv2-row__main")?.dataset.project ?? null;
    const p = projectId ? projects.find((x) => x.id === projectId) : undefined;
    if ((e.key === "F10" && e.shiftKey) || e.key === "ContextMenu") {
      if (!p || !onMenu || !target.dataset.project) return;
      e.preventDefault();
      onMenu(p, menuPointFor(target));
      return;
    }
    if (e.key !== "ArrowRight" && e.key !== "ArrowLeft") return;
    const rtl = getComputedStyle(target).direction === "rtl";
    const forward = (e.key === "ArrowRight") !== rtl;
    const fold = project?.querySelector<HTMLButtonElement>(":scope > .el-pv2-row > .el-pv2-row__fold");
    if (target.dataset.project) {
      const isOpen = fold?.getAttribute("aria-expanded") === "true";
      if (forward && fold && !isOpen) {
        e.preventDefault();
        fold.click();
      } else if (forward && isOpen) {
        go(at + 1);
      } else if (!forward && isOpen) {
        e.preventDefault();
        fold!.click();
      } else if (!forward) {
        const parent = project?.parentElement?.closest(".el-pv2-item")?.querySelector<HTMLElement>(":scope > .el-pv2-row > .el-pv2-row__main");
        if (parent) go(rows.indexOf(parent));
      }
    } else if (!forward) {
      const own = project?.querySelector<HTMLElement>(":scope > .el-pv2-row > .el-pv2-row__main");
      if (own) go(rows.indexOf(own));
    }
  };

  return (
    <div className="el-panel__group el-pv2-side" ref={box} onKeyDown={keys}>
      {searching && (
        <SearchField label={t("Find a project")} value={find} onChange={setFind} className="el-panel__search" autoFocus
          onKeyDown={(e) => {
            if (e.key === "Enter" && matches.length) {
              e.preventDefault();
              onOpen(matches[0].id);
            } else if (e.key === "ArrowDown" && matches.length) {
              e.preventDefault();
              box.current?.querySelector<HTMLElement>(FOCUSABLE)?.focus();
            } else if (e.key === "Escape") {
              e.preventDefault();
              setFind("");
              onSearchDone?.();
            }
          }} />
      )}
      {q ? (
        matches.length ? <ul className="el-pv2-list" aria-label={t("Matches")}>{matches.map((p) => row(p, 0, false))}</ul>
          : <p className="el-caption el-secondary el-panel__none">{t("No project matches")}</p>
      ) : (
        <>
          <button type="button" className="el-pv2-all" aria-current={allCurrent ? "page" : undefined} onClick={onAll}>
            <span className="el-pv2-all__mark" aria-hidden="true"><Icon icon={Icons.AllProjectsIcon} /></span>
            <span className="el-pv2-row__name">{t("All projects")}</span>
          </button>
          {pinned.length > 0 && section(t("Pinned"), pinned)}
          {loading ? (
            <Loading label={t("Loading projects")} className="el-panel__loading">
              {[0, 1, 2].map((n) => <span key={n} className="el-panel__skeleton"><Skeleton width={n === 1 ? "medium" : "long"} /></span>)}
            </Loading>
          ) : error && projects.length === 0 ? (
            <p className="el-caption el-secondary el-panel__none" role="status">{t("Couldn't load the projects.")}</p>
          ) : rest.length > 0 && section(placeText("name"), rest, (
            <Menu label={t("Sort projects")} align="start"
              items={PROJECT_SORTS.map((s) => ({ label: t(s.label), radio: true, checked: s.value === sort, onPick: () => setSort(s.value) }))}
              button={{ variant: "quiet", size: "sm", icon: Icons.SortIcon, "aria-label": t("Sort projects: :sort", { sort: sortLabel }), title: t("Sort projects: :sort", { sort: sortLabel }) }} />
          ))}
          {archived.length > 0 && (
            <section className="el-pv2-section" aria-label={t("Archived")}>
              <div className="el-pv2-section__head">
                <button type="button" className="el-pv2-section__title el-pv2-section__fold el-caption" aria-expanded={archivedOpen} onClick={() => setArchivedOpen((o) => !o)}>
                  <Icon icon={archivedOpen ? Icons.ChevronDownIcon : Icons.ChevronEndIcon} directional />{t("Archived")}{" "}
                  <span className="el-nav-item__count el-caption el-num el-nav-item__count--quiet">{archived.length}</span>
                </button>
              </div>
              {archivedOpen && <ul className="el-pv2-list" aria-label={t("Archived")}>{archived.map((p) => row(p, 0, true))}</ul>}
            </section>
          )}
        </>
      )}
    </div>
  );
}
